<?php

namespace App\Services;

use App\Contracts\Repositories\StationRepositoryInterface;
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
        private StationRepositoryInterface $stations,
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

    // public function login(#[\SensitiveParameter] string $token): string
    // {
    //     $this->requireSecureTransport();

    //     try {
    //         $claims = $this->tokens->verify($token);
    //         $state = $this->request->session()->get('sso.state');
    //         $startedAt = $this->request->session()->get('sso.started_at');
    //         $now = now()->getTimestamp();

    //         if (! is_string($state) || ! hash_equals($state, $claims['state']) || ! is_int($startedAt)
    //             || $startedAt > $now || $now - $startedAt >= config('sso.max_lifetime')) {
    //             throw new SsoAuthenticationException('invalid_browser_state');
    //         }

    //         $user = $this->users->findByLoginIdentifier($claims['userid']);
    //         if ($user === null || ! $user->is_enabled) {
    //             throw new SsoAuthenticationException('user_unavailable');
    //         }

    //         // The signed OPS station is the selection, just as on the normal login form.
    //         $station = $this->stations->findActiveByCode($claims['station']);
    //         if ($station === null) {
    //             throw new SsoAuthenticationException('station_unavailable');
    //         }

    //         // Redis's add operation is atomic; never replace this with get followed by put.
    //         $replayKey = 'sso:used:'.hash('sha256', $claims['iss']."\0".$claims['jti']);
    //         if (! Cache::add($replayKey, true, $claims['time'] - $now + config('sso.clock_skew'))) {
    //             throw new SsoAuthenticationException('token_already_used');
    //         }
    //     } catch (SsoAuthenticationException $exception) {
    //         $this->reject($exception->reason, $exception->status);
    //     }

    //     $returnTo = $this->returnUrls->validated($this->request->session()->get('sso.pending_return_to'));

    //     try {
    //         return DB::transaction(function () use ($user, $station, $returnTo): string {
    //             if ($previous = Auth::guard('web')->user()) {
    //                 $this->audit->record($previous, $previous, 'auth.logout', after: ['reason' => 'sso_sign_in']);
    //             }

    //             $this->request->session()->invalidate();
    //             $this->request->session()->regenerateToken();
    //             Auth::guard('web')->login($user);
    //             $destination = $this->loginSessions->initialize($this->request, $station->id);
    //             if ($returnTo !== null) {
    //                 $this->request->session()->put('sso.return_to', $returnTo);
    //             }
    //             $this->audit->record($user, $user, 'sso.login', after: ['station_id' => $station->id]);

    //             return $destination;
    //         });
    //     } catch (Throwable $exception) {
    //         // A database rollback cannot undo a guard or session change.
    //         Auth::guard('web')->forgetUser();
    //         $this->request->session()->invalidate();
    //         $this->request->session()->regenerateToken();

    //         throw $exception;
    //     }
    // }

    
    public function login(#[\SensitiveParameter] string $token): string
    {
        $this->requireSecureTransport();

        try {
            // Verify RS256 signature and JWT claims.
            $claims = $this->tokens->verify($token);
            logger()->info('OPS SSO TOKEN RECEIVED', [
    'userid' => $claims['userid'],
    'station' => $claims['station'],
]);

            // Find OPS employee.
            $user = $this->users->findByLoginIdentifier(
                $claims['userid']
            );

            if ($user === null || !$user->is_enabled) {
                throw new SsoAuthenticationException('user_unavailable');
            }

            // Find authorized active station.
            $station = $this->stations->findActiveByName(
    $claims['station']
);

            if ($station === null) {
                throw new SsoAuthenticationException('station_unavailable');
            }

            // Prevent JWT replay.
            $now = now()->getTimestamp();

            $replayKey = 'sso:used:' .
                hash('sha256', $claims['iss'] . "\0" . $claims['jti']);

            $ttl = $claims['time'] - $now +
                config('sso.clock_skew');

            if (
                $ttl <= 0 ||
                !Cache::add($replayKey, true, $ttl)
            ) {
                throw new SsoAuthenticationException('token_already_used');
            }

        } catch (SsoAuthenticationException $exception) {

            $this->reject(
                $exception->reason,
                $exception->status
            );
        }

        try {

            return DB::transaction(function () use ($user, $station): string {

                if ($previous = Auth::guard('web')->user()) {
                    $this->audit->record(
                        $previous,
                        $previous,
                        'auth.logout',
                        after: ['reason' => 'sso_sign_in']
                    );
                }

                // Regenerate authenticated session.
                $this->request->session()->invalidate();

                $this->request->session()->regenerateToken();

                Auth::guard('web')->login($user);

                // Initialize employee station session.
                $destination = $this->loginSessions->initialize(
                    $this->request,
                    $station->id
                );

                $this->audit->record(
                    $user,
                    $user,
                    'sso.login',
                    after: ['station_id' => $station->id]
                );

                return $destination;
            });

        } catch (Throwable $exception) {

            Auth::guard('web')->forgetUser();

            $this->request->session()->invalidate();

            $this->request->session()->regenerateToken();

            throw $exception;
        }
    }

    private function requireSecureTransport(): void
    {
        if (! app()->environment('local', 'testing') && ! $this->request->isSecure()) {
            $this->reject('insecure_transport', 400);
        }
    }

    private function reject(string $reason, int $status = 401): never
    {
        $this->audit->record(null, null, 'sso.failed', after: ['reason' => $reason]);

        throw new SsoAuthenticationException($reason, $status);
    }
}
<?php

namespace App\Services;

use App\Contracts\Repositories\StationRepositoryInterface;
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
        private StationRepositoryInterface $stations,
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

    // public function login(#[\SensitiveParameter] string $token): string
    // {
    //     $this->requireSecureTransport();

    //     try {
    //         $claims = $this->tokens->verify($token);
    //         $state = $this->request->session()->get('sso.state');
    //         $startedAt = $this->request->session()->get('sso.started_at');
    //         $now = now()->getTimestamp();

    //         if (! is_string($state) || ! hash_equals($state, $claims['state']) || ! is_int($startedAt)
    //             || $startedAt > $now || $now - $startedAt >= config('sso.max_lifetime')) {
    //             throw new SsoAuthenticationException('invalid_browser_state');
    //         }

    //         $user = $this->users->findByLoginIdentifier($claims['userid']);
    //         if ($user === null || ! $user->is_enabled) {
    //             throw new SsoAuthenticationException('user_unavailable');
    //         }

    //         // The signed OPS station is the selection, just as on the normal login form.
    //         $station = $this->stations->findActiveByCode($claims['station']);
    //         if ($station === null) {
    //             throw new SsoAuthenticationException('station_unavailable');
    //         }

    //         // Redis's add operation is atomic; never replace this with get followed by put.
    //         $replayKey = 'sso:used:'.hash('sha256', $claims['iss']."\0".$claims['jti']);
    //         if (! Cache::add($replayKey, true, $claims['time'] - $now + config('sso.clock_skew'))) {
    //             throw new SsoAuthenticationException('token_already_used');
    //         }
    //     } catch (SsoAuthenticationException $exception) {
    //         $this->reject($exception->reason, $exception->status);
    //     }

    //     $returnTo = $this->returnUrls->validated($this->request->session()->get('sso.pending_return_to'));

    //     try {
    //         return DB::transaction(function () use ($user, $station, $returnTo): string {
    //             if ($previous = Auth::guard('web')->user()) {
    //                 $this->audit->record($previous, $previous, 'auth.logout', after: ['reason' => 'sso_sign_in']);
    //             }

    //             $this->request->session()->invalidate();
    //             $this->request->session()->regenerateToken();
    //             Auth::guard('web')->login($user);
    //             $destination = $this->loginSessions->initialize($this->request, $station->id);
    //             if ($returnTo !== null) {
    //                 $this->request->session()->put('sso.return_to', $returnTo);
    //             }
    //             $this->audit->record($user, $user, 'sso.login', after: ['station_id' => $station->id]);

    //             return $destination;
    //         });
    //     } catch (Throwable $exception) {
    //         // A database rollback cannot undo a guard or session change.
    //         Auth::guard('web')->forgetUser();
    //         $this->request->session()->invalidate();
    //         $this->request->session()->regenerateToken();

    //         throw $exception;
    //     }
    // }

    
    public function login(#[\SensitiveParameter] string $token): string
    {
        $this->requireSecureTransport();

        try {
            // Verify RS256 signature and JWT claims.
            $claims = $this->tokens->verify($token);
            logger()->info('OPS SSO TOKEN RECEIVED', [
    'userid' => $claims['userid'],
    'station' => $claims['station'],
]);

            // Find OPS employee.
            $user = $this->users->findByLoginIdentifier(
                $claims['userid']
            );

            if ($user === null || !$user->is_enabled) {
                throw new SsoAuthenticationException('user_unavailable');
            }

            // Find authorized active station.
            $station = $this->stations->findActiveByName(
    $claims['station']
);

            if ($station === null) {
                throw new SsoAuthenticationException('station_unavailable');
            }

            // Prevent JWT replay.
            $now = now()->getTimestamp();

            $replayKey = 'sso:used:' .
                hash('sha256', $claims['iss'] . "\0" . $claims['jti']);

            $ttl = $claims['time'] - $now +
                config('sso.clock_skew');

            if (
                $ttl <= 0 ||
                !Cache::add($replayKey, true, $ttl)
            ) {
                throw new SsoAuthenticationException('token_already_used');
            }

        } catch (SsoAuthenticationException $exception) {

            $this->reject(
                $exception->reason,
                $exception->status
            );
        }

        try {

            return DB::transaction(function () use ($user, $station): string {

                if ($previous = Auth::guard('web')->user()) {
                    $this->audit->record(
                        $previous,
                        $previous,
                        'auth.logout',
                        after: ['reason' => 'sso_sign_in']
                    );
                }

                // Regenerate authenticated session.
                $this->request->session()->invalidate();

                $this->request->session()->regenerateToken();

                Auth::guard('web')->login($user);

                // Initialize employee station session.
                $destination = $this->loginSessions->initialize(
                    $this->request,
                    $station->id
                );

                $this->audit->record(
                    $user,
                    $user,
                    'sso.login',
                    after: ['station_id' => $station->id]
                );

                return $destination;
            });

        } catch (Throwable $exception) {

            Auth::guard('web')->forgetUser();

            $this->request->session()->invalidate();

            $this->request->session()->regenerateToken();

            throw $exception;
        }
    }

    private function requireSecureTransport(): void
    {
        if (! app()->environment('local', 'testing') && ! $this->request->isSecure()) {
            $this->reject('insecure_transport', 400);
        }
    }

    private function reject(string $reason, int $status = 401): never
    {
        $this->audit->record(null, null, 'sso.failed', after: ['reason' => $reason]);

        throw new SsoAuthenticationException($reason, $status);
    }
}
<?php

namespace App\Services;

use App\Contracts\Repositories\StationRepositoryInterface;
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
        private StationRepositoryInterface $stations,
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

    // public function login(#[\SensitiveParameter] string $token): string
    // {
    //     $this->requireSecureTransport();

    //     try {
    //         $claims = $this->tokens->verify($token);
    //         $state = $this->request->session()->get('sso.state');
    //         $startedAt = $this->request->session()->get('sso.started_at');
    //         $now = now()->getTimestamp();

    //         if (! is_string($state) || ! hash_equals($state, $claims['state']) || ! is_int($startedAt)
    //             || $startedAt > $now || $now - $startedAt >= config('sso.max_lifetime')) {
    //             throw new SsoAuthenticationException('invalid_browser_state');
    //         }

    //         $user = $this->users->findByLoginIdentifier($claims['userid']);
    //         if ($user === null || ! $user->is_enabled) {
    //             throw new SsoAuthenticationException('user_unavailable');
    //         }

    //         // The signed OPS station is the selection, just as on the normal login form.
    //         $station = $this->stations->findActiveByCode($claims['station']);
    //         if ($station === null) {
    //             throw new SsoAuthenticationException('station_unavailable');
    //         }

    //         // Redis's add operation is atomic; never replace this with get followed by put.
    //         $replayKey = 'sso:used:'.hash('sha256', $claims['iss']."\0".$claims['jti']);
    //         if (! Cache::add($replayKey, true, $claims['time'] - $now + config('sso.clock_skew'))) {
    //             throw new SsoAuthenticationException('token_already_used');
    //         }
    //     } catch (SsoAuthenticationException $exception) {
    //         $this->reject($exception->reason, $exception->status);
    //     }

    //     $returnTo = $this->returnUrls->validated($this->request->session()->get('sso.pending_return_to'));

    //     try {
    //         return DB::transaction(function () use ($user, $station, $returnTo): string {
    //             if ($previous = Auth::guard('web')->user()) {
    //                 $this->audit->record($previous, $previous, 'auth.logout', after: ['reason' => 'sso_sign_in']);
    //             }

    //             $this->request->session()->invalidate();
    //             $this->request->session()->regenerateToken();
    //             Auth::guard('web')->login($user);
    //             $destination = $this->loginSessions->initialize($this->request, $station->id);
    //             if ($returnTo !== null) {
    //                 $this->request->session()->put('sso.return_to', $returnTo);
    //             }
    //             $this->audit->record($user, $user, 'sso.login', after: ['station_id' => $station->id]);

    //             return $destination;
    //         });
    //     } catch (Throwable $exception) {
    //         // A database rollback cannot undo a guard or session change.
    //         Auth::guard('web')->forgetUser();
    //         $this->request->session()->invalidate();
    //         $this->request->session()->regenerateToken();

    //         throw $exception;
    //     }
    // }

    
    public function login(#[\SensitiveParameter] string $token): string
    {
        $this->requireSecureTransport();

        try {
            // Verify RS256 signature and JWT claims.
            $claims = $this->tokens->verify($token);
            logger()->info('OPS SSO TOKEN RECEIVED', [
    'userid' => $claims['userid'],
    'station' => $claims['station'],
]);

            // Find OPS employee.
            $user = $this->users->findByLoginIdentifier(
                $claims['userid']
            );

            if ($user === null || !$user->is_enabled) {
                throw new SsoAuthenticationException('user_unavailable');
            }

            // Find authorized active station.
            $station = $this->stations->findActiveByName(
    $claims['station']
);

            if ($station === null) {
                throw new SsoAuthenticationException('station_unavailable');
            }

            // Prevent JWT replay.
            $now = now()->getTimestamp();

            $replayKey = 'sso:used:' .
                hash('sha256', $claims['iss'] . "\0" . $claims['jti']);

            $ttl = $claims['time'] - $now +
                config('sso.clock_skew');

            if (
                $ttl <= 0 ||
                !Cache::add($replayKey, true, $ttl)
            ) {
                throw new SsoAuthenticationException('token_already_used');
            }

        } catch (SsoAuthenticationException $exception) {

            $this->reject(
                $exception->reason,
                $exception->status
            );
        }

        try {

            return DB::transaction(function () use ($user, $station): string {

                if ($previous = Auth::guard('web')->user()) {
                    $this->audit->record(
                        $previous,
                        $previous,
                        'auth.logout',
                        after: ['reason' => 'sso_sign_in']
                    );
                }

                // Regenerate authenticated session.
                $this->request->session()->invalidate();

                $this->request->session()->regenerateToken();

                Auth::guard('web')->login($user);

                // Initialize employee station session.
                $destination = $this->loginSessions->initialize(
                    $this->request,
                    $station->id
                );

                $this->audit->record(
                    $user,
                    $user,
                    'sso.login',
                    after: ['station_id' => $station->id]
                );

                return $destination;
            });

        } catch (Throwable $exception) {

            Auth::guard('web')->forgetUser();

            $this->request->session()->invalidate();

            $this->request->session()->regenerateToken();

            throw $exception;
        }
    }

    private function requireSecureTransport(): void
    {
        if (! app()->environment('local', 'testing') && ! $this->request->isSecure()) {
            $this->reject('insecure_transport', 400);
        }
    }

    private function reject(string $reason, int $status = 401): never
    {
        $this->audit->record(null, null, 'sso.failed', after: ['reason' => $reason]);

        throw new SsoAuthenticationException($reason, $status);
    }
}
