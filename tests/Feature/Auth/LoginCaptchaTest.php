<?php

namespace Tests\Feature\Auth;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\LoginCaptchaService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Events\Attempting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class LoginCaptchaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['captcha.enabled' => true]);
    }

    #[TestWith(['/login'])]
    #[TestWith(['/'])]
    public function test_login_pages_offer_image_refresh_and_numeric_input(string $path): void
    {
        $this->get($path)->assertOk()
            ->assertSee('src="'.route('captcha.image').'"', false)
            ->assertSee('Refresh CAPTCHA')->assertSee('name="captcha"', false)
            ->assertSee('Enter the six digits shown.')
            ->assertSee('inputmode="numeric"', false)
            ->assertSee('pattern="[0-9]{6}"', false);
    }

    public function test_png_image_stores_only_an_encrypted_expiring_code_in_the_session(): void
    {
        $this->freezeTime();
        Http::preventStrayRequests();
        Http::fake();

        $response = $this->get(route('captcha.image'))->assertOk()->assertHeader('Content-Type', 'image/png');

        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $response->headers->get('Cache-Control'));
        $this->assertSame("\x89PNG\r\n\x1a\n", substr($response->getContent(), 0, 8));
        $image = getimagesizefromstring($response->getContent());
        $this->assertSame([240, 80], [$image[0], $image[1]]);
        $encrypted = session(LoginCaptchaService::SESSION_KEY);
        $payload = json_decode(Crypt::decryptString($encrypted), true, flags: JSON_THROW_ON_ERROR);
        $this->assertMatchesRegularExpression('/\A[0-9]{6}\z/', $payload['code']);
        $this->assertSame(now()->getTimestamp() + 300, $payload['expires_at']);
        $this->assertStringNotContainsString($payload['code'], $encrypted);
        $this->assertStringNotContainsString($payload['code'], $response->getContent());
        $this->get('/login')->assertOk()->assertDontSee($payload['code']);
        foreach ($response->headers->getCookies() as $cookie) {
            $this->assertStringNotContainsString($payload['code'], $cookie->getValue());
        }
        Http::assertNothingSent();
    }

    public function test_refresh_replaces_the_previous_challenge(): void
    {
        $this->get(route('captcha.image'))->assertOk();
        $previous = session(LoginCaptchaService::SESSION_KEY);

        $this->get(route('captcha.image', ['t' => 123456]))->assertOk();

        $this->assertNotSame($previous, session(LoginCaptchaService::SESSION_KEY));
    }

    public function test_valid_decrypted_code_allows_login_and_is_consumed(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create();
        $user->assignRole(UserRole::Administrator->value);
        $this->get(route('captcha.image'))->assertOk();
        $payload = json_decode(Crypt::decryptString(session(LoginCaptchaService::SESSION_KEY)), true, flags: JSON_THROW_ON_ERROR);

        $this->post('/login', ['username' => $user->name, 'password' => 'password', 'captcha' => $payload['code']])
            ->assertSessionHasNoErrors()->assertRedirect(route('dashboard', absolute: false))
            ->assertSessionMissing(LoginCaptchaService::SESSION_KEY);

        $this->assertAuthenticatedAs($user);
        $this->assertDatabaseHas('audit_logs', ['event' => 'auth.login', 'actor_id' => $user->id]);
    }

    #[TestWith([null])]
    #[TestWith([''])]
    #[TestWith(['01234a'])]
    #[TestWith(['654321'])]
    #[TestWith([['012345']])]
    #[TestWith([123456])]
    public function test_invalid_answers_consume_the_challenge_without_checking_credentials(mixed $answer): void
    {
        $user = User::factory()->create();
        Event::fake([Attempting::class]);
        $this->withSession([LoginCaptchaService::SESSION_KEY => $this->payload()]);

        $this->from('/login')->post('/login', ['username' => $user->name, 'password' => 'password', ...($answer === null ? [] : ['captcha' => $answer])])
            ->assertRedirect('/login')->assertSessionHasErrors('captcha')
            ->assertSessionHasInput('username', $user->name)
            ->assertSessionMissing('_old_input.password')->assertSessionMissing('_old_input.captcha')
            ->assertSessionMissing(LoginCaptchaService::SESSION_KEY);

        $this->assertGuest();
        Event::assertNotDispatched(Attempting::class);
        $this->assertDatabaseHas('audit_logs', ['event' => 'auth.captcha_failed', 'actor_id' => null]);
    }

    public function test_leading_zeroes_are_preserved_when_verifying_a_numeric_code(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create();
        $user->assignRole(UserRole::Administrator->value);
        $this->withSession([LoginCaptchaService::SESSION_KEY => $this->payload()]);

        $this->post('/login', ['username' => $user->name, 'password' => 'password', 'captcha' => '012345'])
            ->assertSessionHasNoErrors()->assertRedirect(route('dashboard', absolute: false))
            ->assertSessionMissing(LoginCaptchaService::SESSION_KEY);

        $this->assertAuthenticatedAs($user);
    }

    public function test_an_alphanumeric_challenge_is_rejected_even_when_the_answer_matches(): void
    {
        $encrypted = Crypt::encryptString(json_encode(['code' => 'Ab2CdE', 'expires_at' => now()->getTimestamp() + 300], JSON_THROW_ON_ERROR));
        $this->withSession([LoginCaptchaService::SESSION_KEY => $encrypted]);
        Event::fake([Attempting::class]);

        $this->post('/login', ['username' => 'unknown', 'password' => 'password', 'captcha' => 'Ab2CdE'])
            ->assertSessionHasErrors('captcha')->assertSessionMissing(LoginCaptchaService::SESSION_KEY);

        $this->assertGuest();
        Event::assertNotDispatched(Attempting::class);
    }

    public function test_verified_challenge_cannot_be_reused_after_a_wrong_password(): void
    {
        $user = User::factory()->create();
        $this->withSession([LoginCaptchaService::SESSION_KEY => $this->payload()]);
        $this->post('/login', ['username' => $user->name, 'password' => 'wrong-password', 'captcha' => '012345'])
            ->assertSessionHasErrors('username')->assertSessionMissing(LoginCaptchaService::SESSION_KEY);

        $this->post('/login', ['username' => $user->name, 'password' => 'password', 'captcha' => '012345'])
            ->assertSessionHasErrors('captcha');

        $this->assertGuest();
    }

    public function test_wrong_answer_cannot_be_followed_by_the_correct_answer_for_the_same_challenge(): void
    {
        $this->withSession([LoginCaptchaService::SESSION_KEY => $this->payload()]);
        $this->post('/login', ['username' => 'unknown', 'password' => 'password', 'captcha' => '654321'])
            ->assertSessionHasErrors('captcha');

        $this->post('/login', ['username' => 'unknown', 'password' => 'password', 'captcha' => '012345'])
            ->assertSessionHasErrors('captcha')->assertSessionMissing(LoginCaptchaService::SESSION_KEY);

        $this->assertGuest();
    }

    public function test_code_expires_at_the_five_minute_boundary(): void
    {
        $this->freezeTime();
        $this->withSession([LoginCaptchaService::SESSION_KEY => $this->payload()]);
        $this->travel(5)->minutes();

        $this->post('/login', ['username' => 'unknown', 'password' => 'password', 'captcha' => '012345'])
            ->assertSessionHasErrors('captcha')->assertSessionMissing(LoginCaptchaService::SESSION_KEY);

        $this->assertGuest();
    }

    public function test_a_code_without_its_original_session_challenge_is_rejected(): void
    {
        $this->post('/login', ['username' => 'unknown', 'password' => 'password', 'captcha' => '012345'])
            ->assertSessionHasErrors('captcha');

        $this->assertGuest();
    }

    public function test_other_validation_errors_still_consume_a_verified_challenge(): void
    {
        $this->withSession([LoginCaptchaService::SESSION_KEY => $this->payload()]);

        $this->post('/login', ['username' => '', 'password' => 'password', 'captcha' => '012345'])
            ->assertSessionHasErrors('username')->assertSessionMissing(LoginCaptchaService::SESSION_KEY);

        $this->assertGuest();
    }

    public function test_captcha_failures_are_limited_by_the_existing_login_attempt_limit(): void
    {
        $this->freezeTime();

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->post('/login', ['username' => 'unknown', 'password' => 'password', 'captcha' => '654321'])
                ->assertSessionHasErrors('captcha');
        }
        $this->post('/login', ['username' => 'unknown', 'password' => 'password', 'captcha' => '654321'])
            ->assertSessionHasErrors(['username' => trans('auth.throttle', ['seconds' => 60, 'minutes' => 1])]);

        $this->assertGuest();
    }

    #[TestWith(['tampered'])]
    #[TestWith(['invalid-json'])]
    #[TestWith(['invalid-fields'])]
    public function test_corrupt_session_payloads_are_rejected_safely(string $payload): void
    {
        $encrypted = match ($payload) {
            'tampered' => 'not-a-valid-encrypted-payload',
            'invalid-json' => Crypt::encryptString('invalid json'),
            'invalid-fields' => Crypt::encryptString('{"code":["012345"],"expires_at":"later"}'),
        };
        $this->withSession([LoginCaptchaService::SESSION_KEY => $encrypted]);

        $this->post('/login', ['username' => 'unknown', 'password' => 'password', 'captcha' => '012345'])
            ->assertSessionHasErrors('captcha')->assertSessionMissing(LoginCaptchaService::SESSION_KEY);

        $this->assertGuest();
    }

    public function test_failure_audits_context_without_the_answer_payload_or_credentials(): void
    {
        $encrypted = $this->payload();
        $this->withSession([LoginCaptchaService::SESSION_KEY => $encrypted]);

        $this->withServerVariables(['REMOTE_ADDR' => '192.168.1.24'])
            ->withHeaders(['User-Agent' => 'Captcha test browser', 'X-Request-ID' => 'captcha-request'])
            ->post('/login', ['username' => 'private-user', 'password' => 'private-password', 'captcha' => '01234a'])
            ->assertSessionHasErrors('captcha');

        $this->assertDatabaseHas('audit_logs', [
            'event' => 'auth.captcha_failed', 'actor_id' => null, 'auditable_type' => null, 'auditable_id' => null,
            'ip_address' => '192.168.1.24', 'user_agent' => 'Captcha test browser', 'request_id' => 'captcha-request',
        ]);
        $logs = AuditLog::all()->toJson();
        foreach (['012345', '01234a', $encrypted, 'private-password', 'private-user'] as $secret) {
            $this->assertStringNotContainsString($secret, $logs);
        }
    }

    public function test_captcha_can_be_disabled_for_existing_feature_tests(): void
    {
        config(['captcha.enabled' => false]);
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create();
        $user->assignRole(UserRole::Administrator->value);
        $this->get('/login')->assertOk()->assertDontSee('name="captcha"', false);
        $this->get(route('captcha.image'))->assertNotFound();

        $this->post('/login', ['username' => $user->name, 'password' => 'password'])
            ->assertSessionHasNoErrors()->assertRedirect(route('dashboard', absolute: false));

        $this->assertAuthenticatedAs($user);
    }

    public function test_administrator_can_review_subjectless_captcha_failures(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $admin = User::factory()->create();
        $admin->assignRole(UserRole::Administrator->value);
        $this->post('/login', ['username' => 'unknown', 'password' => 'password', 'captcha' => '654321'])
            ->assertSessionHasErrors('captcha');

        $this->actingAs($admin)->get(route('user-activity.index'))
            ->assertOk()->assertSee('auth.captcha_failed')->assertSee('Sign-in verification');
    }

    private function payload(): string
    {
        return Crypt::encryptString(json_encode(['code' => '012345', 'expires_at' => now()->getTimestamp() + 300], JSON_THROW_ON_ERROR));
    }
}
