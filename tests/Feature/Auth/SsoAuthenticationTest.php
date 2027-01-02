<?php

namespace Tests\Feature\Auth;

use App\Enums\DeficiencyType;
use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\Contractor;
use App\Models\Line;
use App\Models\OpsStationMapping;
use App\Models\ServiceContract;
use App\Models\ServiceDeficiencyMemo;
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
        $claims = array_replace($this->claims(), [
            'iat' => now()->subSeconds(30)->getTimestamp(),
            'time' => now()->addMinutes(2)->getTimestamp(),
            'exp' => now()->addMinutes(2)->getTimestamp(),
            'password' => 'never-log-this-password',
        ]);
        $token = $this->sign($claims);

        $response = $this->browser()
            ->withHeader('User-Agent', 'OpsRegister test browser')
            ->withServerVariables(['REMOTE_ADDR' => '192.168.1.24'])
            ->get('/sso-login?'.http_build_query(['token' => $token]));

        $response->assertRedirect('/dashboard')
            ->assertSessionHas('auth.station_id', $station->id)
            ->assertSessionHas('auth.last_activity_at', now()->getTimestamp())
            ->assertSessionMissing('sso.state')
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertAuthenticatedAs($user);
        Auth::forgetGuards();
        $this->get('/dashboard')->assertOk();
        $this->assertDatabaseHas('audit_logs', ['event' => 'auth.login', 'actor_id' => $user->id]);
        $audit = AuditLog::query()->where('event', 'sso.login')->sole();
        $this->assertSame($user->id, $audit->actor_id);
        $this->assertSame($user->id, $audit->auditable_id);
        $this->assertSame(now()->getTimestamp(), $audit->created_at->getTimestamp());
        $this->assertSame('192.168.1.24', $audit->ip_address);
        $this->assertSame('OpsRegister test browser', $audit->user_agent);
        $this->assertSame([
            'ops_user_id' => 'sm02',
            'ops_station' => 'SHAHEED STHAL (NEW BUS ADDA)',
            'issuer' => 'ops-registers',
            'audience' => 'sdm',
            'token_issued_at' => now()->subSeconds(30)->utc()->toIso8601String(),
            'token_expires_at' => now()->addMinutes(2)->utc()->toIso8601String(),
            'ops_id' => 248,
            'station_id' => $station->id,
            'selection' => 'mapped',
        ], $audit->after_values);
        $this->assertStringNotContainsString($token, AuditLog::all()->toJson());
        $this->assertStringNotContainsString($claims['jti'], $audit->toJson());
        $this->assertStringNotContainsString($claims['state'], $audit->toJson());
        $this->assertStringNotContainsString($claims['password'], $audit->toJson());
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
    #[TestWith(['state', null])]
    #[TestWith(['jti', ''])]
    #[TestWith(['iat', 9999999999])]
    #[TestWith(['exp', 1])]
    #[TestWith(['exp', null])]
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

    public function test_direct_callback_with_signed_state_but_without_browser_state_is_rejected(): void
    {
        User::factory()->create(['name' => 'sm02']);
        $this->station();

        $this->get('/sso-login?'.http_build_query(['token' => $this->token()]))->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_old_browser_state_is_rejected(): void
    {
        $this->freezeTime();
        User::factory()->create(['name' => 'sm02']);
        $this->station();

        $this->withSession(['sso.state' => str_repeat('a', 64), 'sso.started_at' => now()->subMinutes(6)->getTimestamp()])
            ->get('/sso-login?'.http_build_query(['token' => $this->token()]))->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_validly_formatted_state_for_a_different_browser_is_rejected(): void
    {
        User::factory()->create(['name' => 'sm02']);
        $this->station();

        $this->browser()->get('/sso-login?'.http_build_query([
            'token' => $this->token(['state' => str_repeat('b', 64)]),
        ]))->assertUnauthorized();

        $this->assertGuest();
        $this->assertSame('invalid_browser_state', AuditLog::query()->where('event', 'sso.failed')->sole()->after_values['reason']);
    }

    public function test_direct_ops_token_without_state_or_exp_is_accepted_once_using_the_signed_time(): void
    {
        $this->freezeTime();
        $user = User::factory()->create(['name' => 'sm02']);
        $station = $this->station();
        $claims = $this->claims();
        unset($claims['state'], $claims['exp']);
        $token = $this->sign($claims);

        $this->get('/sso-login?'.http_build_query(['token' => $token]))
            ->assertRedirect('/dashboard')->assertSessionHas('auth.station_id', $station->id);
        $this->assertAuthenticatedAs($user);
        $this->post('/logout')->assertRedirect('/');
        Auth::forgetGuards();

        $this->get('/sso-login?'.http_build_query(['token' => $token]))->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_expired_direct_ops_token_without_exp_is_rejected(): void
    {
        $this->freezeTime();
        User::factory()->create(['name' => 'sm02']);
        $this->station();
        $claims = $this->claims();
        unset($claims['state'], $claims['exp']);
        $claims['iat'] = now()->subMinutes(5)->getTimestamp();
        $claims['time'] = now()->getTimestamp();

        $this->get('/sso-login?'.http_build_query(['token' => $this->sign($claims)]))->assertUnauthorized();
        $this->assertGuest();
    }

    #[TestWith(['http://ops.test/registers/daily.php', 'http://ops.test/registers/daily.php'])]
    #[TestWith(['https://untrusted.test/registers', null])]
    #[TestWith(['http://ops.test/d.php', null])]
    public function test_direct_ops_logout_uses_only_a_validated_callback_referrer(string $referrer, ?string $returnTo): void
    {
        User::factory()->create(['name' => 'sm02']);
        $this->station();
        $claims = $this->claims();
        unset($claims['state']);

        $this->withSession(['sso.pending_return_to' => 'http://ops.test/stale'])
            ->withHeader('Referer', $referrer)
            ->get('/sso-login?'.http_build_query([
                'token' => $this->sign($claims), 'return_to' => 'http://ops.test/override',
            ]))->assertRedirect('/dashboard');
        $this->post('/logout', ['return_to' => 'https://untrusted.test'])->assertRedirect($returnTo ?? '/');
        $this->assertGuest();
    }

    public function test_ops_token_without_state_preserves_the_return_url_from_a_fresh_launch(): void
    {
        User::factory()->create(['name' => 'sm02']);
        $this->station();
        $returnTo = 'http://ops.test/registers/daily.php';
        $this->get('/sso/start?'.http_build_query(['return_to' => $returnTo]))->assertRedirect();
        $claims = $this->claims();
        unset($claims['state']);

        $this->withHeader('Referer', 'http://ops.test/d.php')
            ->get('/sso-login?'.http_build_query(['token' => $this->sign($claims)]))
            ->assertRedirect('/dashboard')->assertSessionHas('sso.return_to', $returnTo);
        $this->post('/logout')->assertRedirect($returnTo);
    }

    public function test_wrong_signing_key_is_rejected(): void
    {
        $otherKey = openssl_pkey_new(['private_key_bits' => 2048]);
        $token = $this->sign(array_replace($this->claims(), ['userid' => 'unverified-identity']), $otherKey);

        $this->browser()->get('/sso-login?'.http_build_query(['token' => $token]))->assertUnauthorized();
        $this->assertGuest();
        $audit = AuditLog::query()->where('event', 'sso.failed')->sole();
        $this->assertSame(['reason' => 'invalid_signature'], $audit->after_values);
        $this->assertStringNotContainsString('unverified-identity', $audit->toJson());
    }

    public function test_unapproved_algorithm_is_rejected_even_with_a_valid_rsa_signature(): void
    {
        $token = $this->sign($this->claims(), header: ['alg' => 'HS256', 'typ' => 'JWT']);

        $this->browser()->get('/sso-login?'.http_build_query(['token' => $token]))->assertUnauthorized();
        $this->assertGuest();
    }

    #[TestWith(['unknown', 'User is not authorized. Kindly contact with system administrator.', 'user_unavailable'])]
    #[TestWith(['disabled', 'User is not authorized. Kindly contact with system administrator.', 'user_unavailable'])]
    #[TestWith(['inactive_station', 'SSO authentication failed.', 'station_unavailable'])]
    #[TestWith(['unknown_station', 'SSO authentication failed.', 'station_mapping_required'])]
    public function test_ineligible_user_or_station_does_not_create_a_session(string $case, string $message, string $reason): void
    {
        $this->freezeTime();
        if ($case !== 'unknown') {
            User::factory()->create(['name' => 'sm02', 'is_enabled' => $case !== 'disabled']);
        }
        if ($case !== 'unknown_station') {
            $this->station($case !== 'inactive_station');
        }

        $token = $this->token();
        $response = $this->browser()->get('/sso-login?'.http_build_query(['token' => $token]));

        $response->assertUnauthorized()
            ->assertSeeText($message)
            ->assertDontSee($token)
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertGuest();
        $audit = AuditLog::query()->where('event', 'sso.failed')->sole();
        $this->assertNull($audit->actor_id);
        $this->assertSame(now()->getTimestamp(), $audit->created_at->getTimestamp());
        $this->assertSame([
            'reason' => $reason,
            'ops_user_id' => 'sm02',
            'ops_station' => 'SHAHEED STHAL (NEW BUS ADDA)',
            'issuer' => 'ops-registers',
            'audience' => 'sdm',
            'token_issued_at' => now()->utc()->toIso8601String(),
            'token_expires_at' => now()->addMinutes(5)->utc()->toIso8601String(),
        ], $audit->after_values);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'auth.login']);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'sso.login']);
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

    public function test_full_ops_station_name_uses_the_local_mapping_without_extra_token_claims(): void
    {
        User::factory()->create(['name' => 'sm02']);
        $station = $this->station();
        $claims = $this->claims();
        $claims['station'] = 'shaheed  sthal (new bus adda)';
        unset($claims['state']);

        $this->get('/sso-login?'.http_build_query(['token' => $this->sign($claims)]))
            ->assertRedirect('/dashboard')->assertSessionHas('auth.station_id', $station->id);

        $this->assertAuthenticated();
        $this->assertDatabaseHas('audit_logs', ['event' => 'sso.login']);
    }

    public function test_an_ambiguous_full_station_name_is_rejected_and_audited(): void
    {
        User::factory()->create(['name' => 'sm02']);
        $station = $this->station();
        OpsStationMapping::query()->create([
            'ops_id' => 262, 'ops_name' => 'Test Station', 'normalized_name' => 'TEST STATION',
            'ops_line' => 'L-1/2', 'station_id' => $station->id, 'status' => 'review',
            'reason' => 'Choose an operational line.',
        ]);

        $this->browser()->get('/sso-login?'.http_build_query(['token' => $this->token(['station' => 'Test Station'])]))
            ->assertUnauthorized()->assertSessionMissing('auth.station_id');

        $this->assertGuest();
        $audit = AuditLog::query()->where('event', 'sso.failed')->sole();
        $this->assertSame('station_mapping_review_required', $audit->after_values['reason']);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'sso.login']);
    }

    public function test_kashmere_gate_sso_requires_a_fresh_line_choice_for_each_new_memo(): void
    {
        [$red, $yellow, $violet] = $this->signInAtInterchange();

        $form = $this->get(route('sdm-memos.create'))->assertOk()
            ->assertSeeText('KASHMERE GATE')->assertSeeText('Select line');
        $document = new \DOMDocument;
        @$document->loadHTML($form->getContent());
        $options = (new \DOMXPath($document))->query('//select[@name="station_id" and @required]/option');
        $this->assertSame(['', (string) $red->id, (string) $yellow->id],
            array_map(fn ($option) => $option->getAttribute('value'), iterator_to_array($options)));
        $this->assertStringContainsString('Line 1', $options->item(1)->textContent);
        $this->assertStringContainsString('Line 2', $options->item(2)->textContent);

        $data = ['service_type' => 'customer_facilitation'];
        $this->post(route('sdm-memos.store'), $data)->assertSessionHasErrors('station_id');
        $this->post(route('sdm-memos.store'), $data + ['station_id' => $violet->id])->assertSessionHasErrors('station_id');
        $this->post(route('sdm-memos.store-and-submit'), $data + ['station_id' => $violet->id])->assertSessionHasErrors('station_id');
        $this->assertDatabaseCount('service_deficiency_memos', 0);

        foreach ([$yellow, $red] as $station) {
            $this->post(route('sdm-memos.store'), $data + ['station_id' => $station->id])
                ->assertSessionHasNoErrors()->assertRedirect();
            $memo = ServiceDeficiencyMemo::query()->latest('id')->firstOrFail();
            $this->assertSame($station->id, $memo->station_id);
            $this->assertSame($station->metroLine->code, $memo->line_code);
            $this->assertSame($station->id, AuditLog::query()->where('event', 'memo.created')->latest('id')->firstOrFail()->after_values['station_id']);
            $this->get(route('sdm-memos.edit', $memo))->assertOk()->assertDontSee('Select line</option>', false);
        }
    }

    public function test_interchange_choice_is_rechecked_if_the_mapping_is_revoked_after_login(): void
    {
        [$red] = $this->signInAtInterchange();
        OpsStationMapping::query()->where('ops_id', 262)->update(['status' => 'review']);

        $this->post(route('sdm-memos.store'), ['station_id' => $red->id, 'service_type' => 'customer_facilitation'])
            ->assertForbidden();

        $this->assertDatabaseCount('service_deficiency_memos', 0);
    }

    public function test_interchange_contract_options_are_limited_to_the_approved_stations(): void
    {
        [$red, , $violet] = $this->signInAtInterchange();
        $contractor = Contractor::query()->create(['name' => 'Metro Services', 'is_active' => true]);
        foreach ([$red, $violet] as $station) {
            ServiceContract::query()->create([
                'contract_group' => 'group-'.$station->code, 'version' => 1, 'contract_number' => 'KG-'.$station->code,
                'contractor_id' => $contractor->id, 'line_id' => $station->line_id, 'station_id' => $station->id,
                'service_type' => 'customer_facilitation', 'title' => 'Kashmere Gate contract',
                'effective_from' => '2026-01-01', 'effective_to' => '2026-12-31', 'status' => 'published',
            ]);
        }

        $form = $this->get(route('sdm-memos.create'))->assertOk();

        $this->assertSame([[$red->id]], $form->viewData('contractorContracts')->pluck('station_ids')->all());
    }

    public function test_kashmere_gate_submission_uses_the_chosen_line_for_the_serial_number(): void
    {
        config(['sdm.require_contract_workflow' => false]);
        [, $yellow] = $this->signInAtInterchange();
        $manager = User::factory()->create(['employee_number' => 'SM-KG']);
        $manager->assignRole(UserRole::StationManager->value);
        User::factory()->create()->assignRole(UserRole::ManagerOperations->value);
        User::factory()->create()->assignRole(UserRole::DeputyGeneralManager->value);
        $contractor = Contractor::query()->create(['name' => 'Metro Services', 'is_active' => true]);

        $this->post(route('sdm-memos.store-and-submit'), [
            'station_id' => $yellow->id, 'service_type' => 'customer_facilitation',
            'contractor_id' => $contractor->id, 'incident_date' => '2026-08-18', 'incident_time' => '14:25',
            'staff_name' => 'Test Staff', 'employee_number' => 'EMP-10',
            'station_manager_employee_number' => $manager->employee_number,
            'outsourced_staff_acknowledged' => '1', 'deficiencies' => [DeficiencyType::Other->value],
            'station_record_brief_remarks' => 'Other service deficiency.',
        ])->assertSessionHasNoErrors()->assertRedirect(route('sdm-memos.index'));

        $memo = ServiceDeficiencyMemo::query()->sole();
        $this->assertSame($yellow->id, $memo->station_id);
        $this->assertStringStartsWith('L-2/KGM/CFA/', $memo->serial_number);
    }

    public function test_north_pitampura_offers_two_named_stations_on_line_eight(): void
    {
        $this->signInAtInterchange();
        $line = Line::query()->create(['code' => '8', 'name' => 'Magenta Line', 'is_active' => true]);
        $targets = [];
        foreach (['NPPR' => 'Haiderpur Village', 'PHVR' => 'Uttari Pitampura-Prashant Vihar'] as $code => $name) {
            $targets[] = Station::factory()->create(['code' => $code, 'name' => $name, 'line_id' => $line->id, 'line_code' => '8']);
        }
        $this->artisan('sso:stations-import')->assertSuccessful();
        $this->browser()->get('/sso-login?'.http_build_query(['token' => $this->token(['station' => 'North Pitampura'])]))
            ->assertRedirect('/sdm-memos/create');

        $form = $this->get(route('sdm-memos.create'))->assertOk()
            ->assertSeeText('Line and station of incident')
            ->assertSeeText('Haiderpur Village')->assertSeeText('Uttari Pitampura-Prashant Vihar');
        $this->assertSame(array_map(fn ($target) => $target->id, $targets), $form->viewData('issuanceStations')->modelKeys());
        foreach ($targets as $target) {
            $this->post(route('sdm-memos.store'), ['station_id' => $target->id, 'service_type' => 'customer_facilitation'])
                ->assertSessionHasNoErrors()->assertRedirect();
            $this->assertSame($target->id, ServiceDeficiencyMemo::latest('id')->first()->station_id);
        }
    }

    private function signInAtInterchange(): array
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $stations = [];
        foreach (['1' => 'KG', '2' => 'KGM', '6' => 'KG-6'] as $number => $code) {
            $line = Line::query()->create(['code' => (string) $number, 'name' => 'Metro '.$number, 'is_active' => true]);
            $stations[] = Station::factory()->create([
                'name' => 'KASHMERE GATE ', 'code' => $code, 'line_id' => $line->id, 'line_code' => (string) $number,
            ]);
        }
        $user = User::factory()->create(['name' => 'sm02', 'station_id' => $stations[2]->id]);
        $user->assignRole(UserRole::Station->value);
        $this->artisan('sso:stations-import')->assertSuccessful();
        $token = $this->token(['station' => '  Kashmere   Gate ']);
        $this->browser()->get('/sso-login?'.http_build_query(['token' => $token]))
            ->assertRedirect('/sdm-memos/create')->assertSessionMissing('auth.station_id');
        $this->assertAuthenticatedAs($user);
        $this->assertSame(262, AuditLog::query()->where('event', 'sso.login')->sole()->after_values['ops_id']);

        return $stations;
    }

    private function station(bool $active = true): Station
    {
        $station = Station::query()->create(['code' => 'NBAA', 'name' => 'Test Station', 'is_active' => $active]);
        OpsStationMapping::query()->create([
            'ops_id' => 248, 'ops_name' => 'SHAHEED STHAL (NEW BUS ADDA)',
            'normalized_name' => 'SHAHEED STHAL (NEW BUS ADDA)', 'ops_line' => 'L-1',
            'station_id' => $station->id, 'status' => 'mapped', 'reason' => 'Explicit local full-name mapping.',
        ]);

        return $station;
    }

    private function browser(): static
    {
        return $this->withSession(['sso.state' => str_repeat('a', 64), 'sso.started_at' => now()->getTimestamp()]);
    }

    private function claims(): array
    {
        return [
            'userid' => 'sm02', 'station' => 'SHAHEED STHAL (NEW BUS ADDA)',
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
