<?php

namespace App\Services;

use App\Contracts\Repositories\UserRepositoryInterface;
use App\Exceptions\SsoAuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Throwable;

final class SsoService
{
    public function __construct(
        private SsoTokenService $tokens,
        private UserRepositoryInterface $users,
        private OpsStationMappingService $stationMappings,
        private LoginSessionService $loginSessions,
        private AuditService $audit,
        private Request $request,
        private SsoReturnUrlService $returnUrls,
    ) {}

    public function start(): string
    {
        $launchUrl = config('sso.launch_url');
        if (! is_string($launchUrl) || ! filter_var($launchUrl, FILTER_VALIDATE_URL)
            || ! in_array(parse_url($launchUrl, PHP_URL_SCHEME), ['http', 'https'], true)
            || parse_url($launchUrl, PHP_URL_USER) !== null || parse_url($launchUrl, PHP_URL_FRAGMENT) !== null
            || (! app()->environment('local', 'testing') && parse_url($launchUrl, PHP_URL_SCHEME) !== 'https')) {
            $this->reject('invalid_launch_configuration', 503);
        }

        $this->requireSecureTransport();
        $state = bin2hex(random_bytes(32));
        $this->request->session()->forget('sso.pending_return_to');
        $returnTo = $this->returnUrls->validated($this->request->query('return_to'))
            ?? $this->returnUrls->validated($this->request->headers->get('referer'));
        if ($returnTo !== null) {
            $this->request->session()->put('sso.pending_return_to', $returnTo);
        }
        $this->request->session()->put(['sso.state' => $state, 'sso.started_at' => now()->getTimestamp()]);

        return URL::query($launchUrl, ['state' => $state]);
    }

    public function login(#[\SensitiveParameter] string $token): string
    {
        $this->requireSecureTransport();

        $auditContext = [];
        try {
            $claims = $this->tokens->verify($token);
            $auditContext = $this->auditContext($claims);
            $returnTo = $this->verifiedReturnUrl($claims);

            $user = $this->users->findByLoginIdentifier($claims['userid']);
            if ($user === null || ! $user->is_enabled) {
                throw new SsoAuthenticationException('user_unavailable');
            }

            $mapping = $this->stationMappings->forLogin($claims['station']);

            $replayKey = 'sso:used:'.hash('sha256', $claims['iss']."\0".$claims['jti']);
            $ttl = $claims['time'] - now()->getTimestamp() + config('sso.clock_skew');
            if ($ttl <= 0 || ! Cache::add($replayKey, true, $ttl)) {
                throw new SsoAuthenticationException('token_already_used');
            }
        } catch (SsoAuthenticationException $exception) {
            $this->reject($exception->reason, $exception->status, $auditContext);
        }

        try {
            return DB::transaction(function () use ($user, $mapping, $returnTo, $auditContext): string {
                if ($previous = Auth::guard('web')->user()) {
                    $this->audit->record($previous, $previous, 'auth.logout', after: ['reason' => 'sso_sign_in']);
                }

                $this->request->session()->invalidate();
                $this->request->session()->regenerateToken();
                Auth::guard('web')->login($user);

                $destination = $this->loginSessions->initialize($this->request, $mapping->station_id);
                if ($mapping->status === 'choose_line') {
                    $this->request->session()->put('sso.line_choice_name', $mapping->normalized_name);
                }
                if ($returnTo !== null) {
                    $this->request->session()->put('sso.return_to', $returnTo);
                }

                $this->audit->record($user, $user, 'sso.login', after: [
                    ...$auditContext,
                    'ops_id' => $mapping->ops_id,
                    'station_id' => $mapping->station_id,
                    'selection' => $mapping->status,
                ]);

                return $destination;
            });
        } catch (Throwable $exception) {
            Auth::guard('web')->forgetUser();
            $this->request->session()->invalidate();
            $this->request->session()->regenerateToken();

            throw $exception;
        }
    }

    private function auditContext(array $claims): array
    {
        // Retain only the verified identity and timing fields needed for the audit.
        return [
            'ops_user_id' => $claims['userid'],
            'ops_station' => $claims['station'],
            'issuer' => $claims['iss'],
            'audience' => $claims['aud'],
            'token_issued_at' => gmdate(DATE_ATOM, $claims['iat']),
            'token_expires_at' => gmdate(DATE_ATOM, $claims['time']),
        ];
    }

    private function verifiedReturnUrl(array $claims): ?string
    {
        $session = $this->request->session();
        $state = $session->get('sso.state');
        $startedAt = $session->get('sso.started_at');
        $now = now()->getTimestamp();
        $freshLaunch = is_string($state) && is_int($startedAt)
            && $startedAt <= $now && $now - $startedAt < config('sso.max_lifetime');

        if (array_key_exists('state', $claims)
            && (! $freshLaunch || ! is_string($claims['state'])
                || ! preg_match('/^[a-f0-9]{64}$/D', $claims['state'])
                || ! hash_equals($state, $claims['state']))) {
            throw new SsoAuthenticationException('invalid_browser_state');
        }

        $savedReturn = $freshLaunch
            ? $this->returnUrls->validated($session->get('sso.pending_return_to'))
            : null;

        return $savedReturn ?? $this->returnUrls->validated($this->request->headers->get('referer'));
    }

    private function requireSecureTransport(): void
    {
        if (! app()->environment('local', 'testing') && ! $this->request->isSecure()) {
            $this->reject('insecure_transport', 400);
        }
    }

    private function reject(string $reason, int $status = 401, array $auditContext = []): never
    {
        $this->audit->record(null, null, 'sso.failed', after: ['reason' => $reason, ...$auditContext]);

        throw new SsoAuthenticationException($reason, $status);
    }
}
