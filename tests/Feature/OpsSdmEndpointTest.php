<?php

namespace Tests\Feature;

use App\Services\SsoTokenService;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class OpsSdmEndpointTest extends TestCase
{
    private ?Process $server = null;

    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        $this->server?->stop();
        foreach ($this->temporaryFiles as $file) {
            unlink($file);
        }
        parent::tearDown();
    }

    #[TestWith([null])]
    #[TestWith([false])]
    public function test_authenticated_enabled_ops_user_receives_a_token_without_a_separate_access_flag(?bool $legacyAccessFlag): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $pem);
        $keyPath = $this->temporaryFile($pem);
        $publicKeyPath = $this->temporaryFile(openssl_pkey_get_details($key)['key']);
        config(['sso.public_key_path' => $publicKeyPath]);
        $url = $this->startServer($legacyAccessFlag === null ? [] : ['can_access_sdm' => $legacyAccessFlag], keyPath: $keyPath);
        $state = str_repeat('a', 64);

        $response = Http::withoutRedirecting()->get($url.'/sdm-sso.php', [
            'state' => $state, 'userid' => 'attacker', 'station' => 'OTHER',
        ]);

        $this->assertSame(302, $response->status());
        $this->assertSame('no-referrer', $response->header('Referrer-Policy'));
        $this->assertStringContainsString('no-store', $response->header('Cache-Control'));
        $location = $response->header('Location');
        $this->assertStringStartsWith('https://192.168.0.108:5252/sso-login?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $claims = $this->app->make(SsoTokenService::class)->verify($query['token']);
        $this->assertSame('sm02', $claims['userid']);
        $this->assertSame('NBAA', $claims['station']);
        $this->assertSame($state, $claims['state']);
        $this->assertSame(300, $claims['time'] - $claims['iat']);
        $this->assertSame($claims['time'], $claims['exp']);
        $this->assertStringNotContainsString($pem, $response->body());

        $again = Http::withoutRedirecting()->get($url.'/sdm-sso.php', ['state' => $state]);
        parse_str(parse_url($again->header('Location'), PHP_URL_QUERY), $nextQuery);
        $nextClaims = $this->app->make(SsoTokenService::class)->verify($nextQuery['token']);
        $this->assertNotSame($claims['jti'], $nextClaims['jti']);
    }

    public function test_visit_without_state_starts_a_new_sdm_flow(): void
    {
        $url = $this->startServer();

        $response = Http::withoutRedirecting()->get($url.'/sdm-sso.php');

        $this->assertSame(302, $response->status());
        $this->assertSame('https://192.168.0.108:5252/sso/start', $response->header('Location'));
    }

    #[TestWith(['logged_in', false, 401])]
    #[TestWith(['is_enabled', false, 403])]
    #[TestWith(['user_id', null, 403])]
    #[TestWith(['station_code', null, 403])]
    #[TestWith(['user_id', ['wrong'], 403])]
    #[TestWith(['user_id', '   ', 403])]
    public function test_ineligible_ops_session_is_refused(string $field, mixed $value, int $status): void
    {
        $url = $this->startServer([$field => $value]);

        $response = Http::withoutRedirecting()->get($url.'/sdm-sso.php', ['state' => str_repeat('a', 64)]);

        $this->assertSame($status, $response->status());
        $this->assertFalse($response->toPsrResponse()->hasHeader('Location'));
    }

    #[TestWith(['bad'])]
    #[TestWith([['bad']])]
    public function test_invalid_state_does_not_produce_a_token(mixed $state): void
    {
        $url = $this->startServer();

        $response = Http::withoutRedirecting()->get($url.'/sdm-sso.php', ['state' => $state]);

        $this->assertSame(400, $response->status());
        $this->assertFalse($response->toPsrResponse()->hasHeader('Location'));
    }

    public function test_missing_key_returns_an_unavailable_response_without_revealing_its_path(): void
    {
        $url = $this->startServer();

        $response = Http::withoutRedirecting()->get($url.'/sdm-sso.php', ['state' => str_repeat('a', 64)]);

        $this->assertSame(503, $response->status());
        $this->assertStringNotContainsString('/missing-private-key.pem', $response->body());
    }

    public function test_key_inside_web_root_is_refused(): void
    {
        $url = $this->startServer(keyPath: base_path('tools/ops-registers/public/sdm-sso.php'));

        $response = Http::withoutRedirecting()->get($url.'/sdm-sso.php', ['state' => str_repeat('a', 64)]);

        $this->assertSame(503, $response->status());
    }

    public function test_http_sdm_destination_is_refused(): void
    {
        $url = $this->startServer(sdmUrl: 'http://sdm.test');

        $response = Http::withoutRedirecting()->get($url.'/sdm-sso.php');

        $this->assertSame(503, $response->status());
    }

    public function test_missing_ops_bootstrap_fails_closed(): void
    {
        $url = $this->startServer(bootstrapMissing: true);

        $response = Http::withoutRedirecting()->get($url.'/sdm-sso.php', ['state' => str_repeat('a', 64)]);

        $this->assertSame(503, $response->status());
        $this->assertFalse($response->toPsrResponse()->hasHeader('Location'));
    }

    public function test_post_requests_are_not_allowed_to_issue_tokens(): void
    {
        $url = $this->startServer();

        $response = Http::withoutRedirecting()->post($url.'/sdm-sso.php', ['state' => str_repeat('a', 64)]);

        $this->assertSame(405, $response->status());
        $this->assertSame('GET', $response->header('Allow'));
        $this->assertFalse($response->toPsrResponse()->hasHeader('Location'));
    }

    private function temporaryFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ops-sdm-');
        file_put_contents($path, $contents);
        $this->temporaryFiles[] = $path;

        return $path;
    }

    private function startServer(array $sessionOverrides = [], ?string $keyPath = null, string $sdmUrl = 'https://192.168.0.108:5252', bool $bootstrapMissing = false): string
    {
        $session = array_replace([
            'logged_in' => true, 'is_enabled' => true,
            'user_id' => 'sm02', 'station_code' => 'NBAA',
        ], $sessionOverrides);
        $bootstrap = $this->temporaryFile('<?php session_start(); $_SESSION = '.var_export($session, true).';');
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $this->server = new Process([
            PHP_BINARY, '-S', $address, '-t', base_path('tools/ops-registers/public'),
        ], base_path(), [
            'OPS_SSO_BOOTSTRAP_PATH' => $bootstrapMissing ? '/missing-bootstrap.php' : $bootstrap,
            'SDM_SSO_PRIVATE_KEY_PATH' => $keyPath ?? '/missing-private-key.pem',
            'SDM_SSO_KEY_PASSPHRASE' => '',
            'SDM_BASE_URL' => $sdmUrl,
        ]);
        $this->server->setTimeout(20);
        $this->server->start();
        $this->assertTrue($this->server->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'Development Server')));

        return 'http://'.$address;
    }
}
