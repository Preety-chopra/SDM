<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Station;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use OpenSSLAsymmetricKey;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class SsoAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    private static ?OpenSSLAsymmetricKey $privateKey = null;

    private string $publicKeyPath;

    protected function setUp(): void
    {
        parent::setUp();
        self::$privateKey ??= openssl_pkey_new(['private_key_bits' => 2048]);
        $this->publicKeyPath = tempnam(sys_get_temp_dir(), 'sdm-sso-');
        file_put_contents($this->publicKeyPath, openssl_pkey_get_details(self::$privateKey)['key']);
        config([
            'sso.public_key_path' => $this->publicKeyPath,
            'sso.launch_url' => 'http://ops.test/d.php',
            'sso.issuer' => 'ops-registers',
            'sso.audience' => 'sdm',
            'sso.max_lifetime' => 300,
            'sso.clock_skew' => 30,
            'services.ip_location.enabled' => false,
        ]);
    }

    protected function tearDown(): void
    {
        unlink($this->publicKeyPath);
        parent::tearDown();
    }

    public function test_start_redirects_to_the_configured_issuer_with_a_fresh_browser_state(): void
    {
        $response = $this->get('/sso/start');

        $response->assertRedirect()->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $location = $response->headers->get('Location');
        $this->assertStringStartsWith('http://ops.test/d.php?', $location);
        parse_str(parse_url($location, PHP_URL_QUERY), $query);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $query['state']);
        $response->assertSessionHas('sso.state', $query['state']);
        $response->assertSessionHas('sso.started_at');
    }

    public function test_unconfigured_or_unsafe_launch_url_fails_closed(): void
    {
        config(['sso.launch_url' => 'javascript:alert(1)']);

        $this->get('/sso/start')->assertServiceUnavailable();
        $this->assertGuest();
    }

    #[TestWith(['http://ops.test/registers/daily.php?station=NBAA&date=2026-12-29', null])]
    #[TestWith([null, 'http://ops.test/registers/shift.php?station=NBAA'])]
    #[TestWith(['http://OPS.test:80/registers/daily.php', 'http://ops.test/other-page'])]
    public function test_logout_returns_to_the_ops_page_used_to_start_sso(?string $returnTo, ?string $referrer): void
    {
        User::factory()->create(['name' => 'sm02']);
        $this->station();
        if ($referrer !== null) {
            $this->withHeader('Referer', $referrer);
        }
        $start = $this->get('/sso/start?'.http_build_query(['return_to' => $returnTo]));
        $state = session('sso.state');
        $start->assertRedirect();

        $this->withHeader('Referer', 'http://ops.test/d.php')->get('/sso-login?'.http_build_query([
            'token' => $this->token(['state' => $state]),
            'return_to' => 'https://untrusted.test',
        ]))->assertRedirect('/dashboard');
        $this->withHeader('Referer', 'http://localhost/dashboard')->get('/profile')->assertOk();
        $response = $this->post('/logout', ['return_to' => 'https://untrusted.test']);

        $response->assertRedirect($returnTo ?? $referrer)->assertSessionMissing('sso.return_to');
        $this->assertGuest();
        $this->assertDatabaseHas('audit_logs', ['event' => 'auth.logout']);
    }

    #[TestWith(['https://untrusted.test/registers'])]
    #[TestWith(['http://ops.test.untrusted.test/registers'])]
    #[TestWith(['http://ops.test:8080/registers'])]
    #[TestWith(['https://ops.test/registers'])]
    #[TestWith(['//ops.test/registers'])]
    #[TestWith(['javascript:alert(1)'])]
    #[TestWith(['http://user:password@ops.test/registers'])]
    #[TestWith(['http://ops.test/d.php'])]
    #[TestWith(['http://ops.test/registers'."\r\n".'Location: https://untrusted.test'])]
    #[TestWith(['http://ops.test\\@untrusted.test/registers'])]
    #[TestWith([['http://ops.test/registers']])]
    public function test_untrusted_or_launch_page_return_urls_are_not_remembered(mixed $returnTo): void
    {
        $this->withSession(['sso.pending_return_to' => 'http://ops.test/stale'])
            ->get('/sso/start?'.http_build_query(['return_to' => $returnTo]))
            ->assertRedirect()->assertSessionMissing('sso.pending_return_to');
    }

    public function test_an_untrusted_referrer_is_not_remembered(): void
    {
        $this->withHeader('Referer', 'https://untrusted.test/registers')->get('/sso/start')
            ->assertRedirect()->assertSessionMissing('sso.pending_return_to');
    }

    #[TestWith(['name'])]
    #[TestWith(['employee_number'])]
    public function test_valid_sso_creates_a_persistent_session_with_the_selected_station(string $identifier): void
    {
        $this->freezeTime();
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create([$identifier => 'sm02']);
        $user->assignRole(UserRole::Administrator->value);
        $station = $this->station();
        $token = $this->token();

        $response = $this->browser()->get('/sso-login?'.http_build_query(['token' => $token]));

        $response->assertRedirect('/dashboard')
            ->assertSessionHas('auth.station_id', $station->id)
            ->assertSessionHas('auth.last_activity_at', now()->getTimestamp())
            ->assertSessionMissing('sso.state')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertAuthenticatedAs($user);
        Auth::forgetGuards();
        $this->get('/dashboard')->assertOk();
        $this->assertDatabaseHas('audit_logs', ['event' => 'auth.login', 'actor_id' => $user->id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'sso.login', 'actor_id' => $user->id]);
        $this->assertStringNotContainsString($token, AuditLog::all()->toJson());
    }

    public function test_station_controller_lands_on_memo_creation_and_can_reenter_sso(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create(['name' => 'sm02']);
        $user->assignRole(UserRole::Station->value);
        $this->station();

        $this->browser()->get('/sso-login?'.http_build_query(['token' => $this->token()]))
            ->assertRedirect('/sdm-memos/create');
        Auth::forgetGuards();
        $this->get('/sdm-memos/create')->assertOk();
        $this->get('/sso/start')->assertRedirect();
    }

    #[TestWith([null])]
    #[TestWith([['bad']])]
    #[TestWith(['not-a-jwt'])]
    #[TestWith([''])]
    public function test_bad_request_is_rejected_and_audited_without_disclosing_input(mixed $token): void
    {
        $query = $token === null ? [] : ['token' => $token];

        $response = $this->browser()->get('/sso-login?'.http_build_query($query));

        $response->assertUnauthorized()->assertSeeText('SSO authentication failed.')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertGuest();
        $this->assertDatabaseHas('audit_logs', ['event' => 'sso.failed', 'actor_id' => null]);
    }

    #[TestWith(['time', 0])]
    #[TestWith(['time', '9999999999'])]
    #[TestWith(['time', 9999999999])]
    #[TestWith(['userid', ['sm02']])]
    #[TestWith(['station', 123])]
    #[TestWith(['iss', 'another-issuer'])]
    #[TestWith(['aud', 'another-app'])]
    #[TestWith(['state', 'another-browser'])]
    #[TestWith(['jti', ''])]
    #[TestWith(['iat', 9999999999])]
    #[TestWith(['exp', 1])]
    public function test_invalid_signed_claims_are_rejected(string $claim, mixed $value): void
    {
        User::factory()->create(['name' => 'sm02']);
        $this->station();

        $this->browser()->get('/sso-login?'.http_build_query(['token' => $this->token([$claim => $value])]))
            ->assertUnauthorized();

        $this->assertGuest();
        $this->assertDatabaseMissing('audit_logs', ['event' => 'sso.login']);
    }

    public function test_time_is_expiry_even_when_exp_is_omitted(): void
    {
        $this->freezeTime();
        User::factory()->create(['name' => 'sm02']);
        $this->station();
        $claims = $this->claims();
        unset($claims['exp']);

        $this->browser()->get('/sso-login?'.http_build_query(['token' => $this->sign($claims)]))
            ->assertRedirect('/dashboard');
        $this->assertAuthenticated();
    }

    public function test_sso_login_does_not_grant_a_missing_sdm_action_permission(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create(['name' => 'sm02']);
        $this->station();
        $this->assertFalse($user->can('sdm_memos.create'));

        $this->browser()->get('/sso-login?'.http_build_query(['token' => $this->token()]))
            ->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($user);
        Auth::forgetGuards();
        $this->get('/sdm-memos/create')->assertForbidden();
    }

    public function test_token_expiring_at_the_current_second_is_rejected(): void
    {
        $this->freezeTime();

        $this->browser()->get('/sso-login?'.http_build_query(['token' => $this->token([
            'time' => now()->getTimestamp(), 'exp' => now()->getTimestamp(),
        ])]))->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_direct_callback_without_browser_state_is_rejected(): void
    {
        User::factory()->create(['name' => 'sm02']);
        $this->station();

        $this->get('/sso-login?'.http_build_query(['token' => $this->token()]))->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_old_browser_state_is_rejected(): void
    {
        $this->freezeTime();

        $this->withSession(['sso.state' => str_repeat('a', 64), 'sso.started_at' => now()->subMinutes(6)->getTimestamp()])
            ->get('/sso-login?'.http_build_query(['token' => $this->token()]))->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_wrong_signing_key_is_rejected(): void
    {
        $otherKey = openssl_pkey_new(['private_key_bits' => 2048]);
        $token = $this->sign($this->claims(), $otherKey);

        $this->browser()->get('/sso-login?'.http_build_query(['token' => $token]))->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_unapproved_algorithm_is_rejected_even_with_a_valid_rsa_signature(): void
    {
        $token = $this->sign($this->claims(), header: ['alg' => 'HS256', 'typ' => 'JWT']);

        $this->browser()->get('/sso-login?'.http_build_query(['token' => $token]))->assertUnauthorized();
        $this->assertGuest();
    }

    #[TestWith(['unknown'])]
    #[TestWith(['disabled'])]
    #[TestWith(['inactive_station'])]
    #[TestWith(['unknown_station'])]
    public function test_ineligible_user_or_station_does_not_create_a_session(string $case): void
    {
        if ($case !== 'unknown') {
            User::factory()->create(['name' => 'sm02', 'is_enabled' => $case !== 'disabled']);
        }
        if ($case !== 'unknown_station') {
            $this->station($case !== 'inactive_station');
        }

        $this->browser()->get('/sso-login?'.http_build_query(['token' => $this->token()]))->assertUnauthorized();

        $this->assertGuest();
        $this->assertDatabaseHas('audit_logs', ['event' => 'sso.failed']);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.login']);
    }

    public function test_a_consumed_token_cannot_be_used_again_even_with_the_original_state(): void
    {
        User::factory()->create(['name' => 'sm02']);
        $this->station();
        $token = $this->token();
        $this->browser()->get('/sso-login?'.http_build_query(['token' => $token]))->assertRedirect();
        $this->post('/logout')->assertRedirect('/');
        Auth::forgetGuards();

        $this->browser()->get('/sso-login?'.http_build_query(['token' => $token]))->assertUnauthorized();

        $this->assertGuest();
        $this->assertDatabaseCount('users', 1);
        $this->assertSame(1, AuditLog::query()->where('event', 'sso.login')->count());
    }

    public function test_account_switch_clears_previous_session_context(): void
    {
        $previous = User::factory()->create();
        $next = User::factory()->create(['name' => 'sm02']);
        $station = $this->station();
        $this->actingAs($previous)->withSession([
            'auth.last_activity_at' => now()->getTimestamp(),
            'auth.station_id' => 999,
            'station' => 'OLD',
            'UN' => $previous->id,
            'private_old_context' => 'old-user',
            'sso.return_to' => 'http://ops.test/previous-user-register',
        ]);

        $this->browser()->get('/sso-login?'.http_build_query(['token' => $this->token()]))
            ->assertRedirect('/dashboard')
            ->assertSessionHas('auth.station_id', $station->id)
            ->assertSessionMissing('private_old_context')
            ->assertSessionMissing('station')
            ->assertSessionMissing('UN');

        $this->assertAuthenticatedAs($next);
        $this->post('/logout')->assertRedirect('/');
    }

    public function test_missing_public_key_is_a_service_error_without_logging_in(): void
    {
        config(['sso.public_key_path' => $this->publicKeyPath.'.missing']);

        $this->browser()->get('/sso-login?'.http_build_query(['token' => $this->token()]))
            ->assertServiceUnavailable()->assertDontSee($this->publicKeyPath);
        $this->assertGuest();
    }

    public function test_failure_to_persist_the_success_audit_does_not_leave_an_authenticated_session(): void
    {
        config(['app.debug' => false]);
        User::factory()->create(['name' => 'sm02']);
        $this->station();
        AuditLog::creating(function (AuditLog $audit): void {
            if ($audit->event === 'sso.login') {
                throw new RuntimeException('Audit storage is unavailable.');
            }
        });

        $this->browser()->get('/sso-login?'.http_build_query(['token' => $this->token()]))
            ->assertStatus(500);

        $this->assertGuest();
        $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.login']);
        Auth::forgetGuards();
        $this->get('/dashboard')->assertRedirect('/login');
    }

    public function test_oversized_token_is_rejected_without_being_recorded(): void
    {
        $token = str_repeat('x', 10001);

        $this->get('/sso-login?'.http_build_query(['token' => $token]))->assertUnauthorized();

        $this->assertGuest();
        $this->assertStringNotContainsString($token, AuditLog::all()->toJson());
    }

    public function test_an_issue_time_inside_clock_tolerance_is_accepted(): void
    {
        $this->freezeTime();
        User::factory()->create(['name' => 'sm02']);
        $this->station();

        $this->browser()->get('/sso-login?'.http_build_query(['token' => $this->token([
            'iat' => now()->addSeconds(20)->getTimestamp(),
        ])]))->assertRedirect('/dashboard');

        $this->assertAuthenticated();
    }

    public function test_http_is_rejected_outside_local_and_testing_environments(): void
    {
        $this->app->instance('env', 'production');
        config(['sso.launch_url' => 'https://ops.test/launch']);

        $this->get('http://localhost/sso/start')->assertStatus(400);
        $this->assertGuest();
    }

    public function test_sso_callback_is_rate_limited(): void
    {
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $this->get('/sso-login')->assertUnauthorized();
        }

        $this->get('/sso-login')->assertTooManyRequests();
    }

    public function test_sso_attempts_do_not_consume_another_endpoints_throttle_budget(): void
    {
        Route::get('/separate-throttled-endpoint', fn (): string => 'ok')
            ->middleware(['web', 'throttle:1,1']);
        $this->get('/sso/start')->assertRedirect();

        $this->get('/separate-throttled-endpoint')->assertOk();
    }

    public function test_session_diagnostic_route_is_removed(): void
    {
        $this->get('/sso-session-check')->assertNotFound();
    }

    private function station(bool $active = true): Station
    {
        return Station::query()->create(['code' => 'NBAA', 'name' => 'Test Station', 'is_active' => $active]);
    }

    private function browser(): static
    {
        return $this->withSession(['sso.state' => str_repeat('a', 64), 'sso.started_at' => now()->getTimestamp()]);
    }

    private function claims(): array
    {
        return [
            'userid' => 'sm02', 'station' => 'NBAA',
            'time' => now()->addMinutes(5)->getTimestamp(),
            'iat' => now()->getTimestamp(), 'exp' => now()->addMinutes(5)->getTimestamp(),
            'jti' => bin2hex(random_bytes(16)), 'iss' => 'ops-registers', 'aud' => 'sdm',
            'state' => str_repeat('a', 64),
        ];
    }

    private function token(array $overrides = []): string
    {
        return $this->sign(array_replace($this->claims(), $overrides));
    }

    private function sign(array $claims, ?OpenSSLAsymmetricKey $key = null, array $header = ['alg' => 'RS256', 'typ' => 'JWT']): string
    {
        $encode = fn (string $value): string => rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
        $input = $encode(json_encode($header, JSON_THROW_ON_ERROR)).'.'.$encode(json_encode($claims, JSON_THROW_ON_ERROR));
        openssl_sign($input, $signature, $key ?? self::$privateKey, OPENSSL_ALGO_SHA256);

        return $input.'.'.$encode($signature);
    }
}
