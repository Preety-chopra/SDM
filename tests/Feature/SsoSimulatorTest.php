<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class SsoSimulatorTest extends TestCase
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

    public function test_simulator_starts_the_browser_flow_then_signs_the_agreed_payload(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        openssl_pkey_export($key, $pem);
        $keyPath = $this->temporaryFile($pem);
        $url = $this->startServer(['SSO_TEST_PRIVATE_KEY' => $keyPath]);

        $initial = Http::withoutRedirecting()->get($url.'/d.php');

        $this->assertSame(302, $initial->status());
        $this->assertSame('http://sdm.test:5252/sso/start', $initial->header('Location'));
        $this->assertSame('no-referrer', $initial->header('Referrer-Policy'));
        $this->assertStringContainsString('no-store', $initial->header('Cache-Control'));

        $state = str_repeat('a', 64);
        $signed = Http::withoutRedirecting()->get($url.'/d.php', ['state' => $state]);

        $this->assertSame(302, $signed->status());
        $location = $signed->header('Location');
        $this->assertStringStartsWith('http://sdm.test:5252/sso-login?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        [$header, $payload, $signature] = explode('.', $query['token']);
        $decode = fn (string $segment): string => base64_decode(strtr($segment, '-_', '+/'));
        $this->assertSame(['typ' => 'JWT', 'alg' => 'RS256'], json_decode($decode($header), true));
        $claims = json_decode($decode($payload), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('sm02', $claims['userid']);
        $this->assertSame('NBAA', $claims['station']);
        $this->assertSame('ops-registers', $claims['iss']);
        $this->assertSame('sdm', $claims['aud']);
        $this->assertSame($state, $claims['state']);
        $this->assertSame(300, $claims['time'] - $claims['iat']);
        $this->assertSame($claims['time'], $claims['exp']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $claims['jti']);
        $this->assertSame(1, openssl_verify($header.'.'.$payload, $decode($signature), openssl_pkey_get_details($key)['key'], OPENSSL_ALGO_SHA256));
        $this->assertStringNotContainsString($pem, $signed->body());
    }

    public function test_simulator_rejects_malformed_state_before_signing(): void
    {
        $url = $this->startServer();

        $response = Http::withoutRedirecting()->get($url.'/d.php', ['state' => ['bad']]);

        $this->assertSame(400, $response->status());
        $this->assertStringContainsString('Invalid SSO state.', $response->body());
    }

    public function test_simulator_refuses_to_read_a_private_key_inside_the_served_directory(): void
    {
        // An existing public script is sufficient: the path check must run before key parsing.
        $url = $this->startServer(['SSO_TEST_PRIVATE_KEY' => base_path('tools/sso-test/public/d.php')]);

        $response = Http::withoutRedirecting()->get($url.'/d.php', ['state' => str_repeat('a', 64)]);

        $this->assertSame(500, $response->status());
        $this->assertStringContainsString('Move the private key outside the web root', $response->body());
    }

    private function temporaryFile(string $contents): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sdm-simulator-');
        file_put_contents($path, $contents);
        $this->temporaryFiles[] = $path;

        return $path;
    }

    private function startServer(array $environment = []): string
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $this->server = new Process(
            [PHP_BINARY, '-S', $address, '-t', base_path('tools/sso-test/public')],
            base_path(),
            array_replace([
                'SSO_TEST_SDM_URL' => 'http://sdm.test:5252',
                'SSO_TEST_USERID' => 'sm02', 'SSO_TEST_STATION' => 'NBAA',
                'SSO_TEST_ISSUER' => 'ops-registers', 'SSO_TEST_AUDIENCE' => 'sdm',
                'SSO_TEST_PRIVATE_KEY' => '/not-a-real-key.pem',
                'SSO_TEST_KEY_PASSPHRASE' => '',
            ], $environment),
        );
        $this->server->start();
        $this->assertTrue($this->server->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'Development Server')));

        return 'http://'.$address;
    }
}
