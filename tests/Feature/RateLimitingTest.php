<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Models\Contractor;
use App\Models\ServiceContract;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RateLimitingTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('limitedEndpoints')]
    public function test_routes_enforce_the_existing_per_user_limit_and_recover_after_one_minute(string $method, string $name, int $limit): void
    {
        $this->freezeTime();
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = $this->authorizedUser();
        $other = $this->authorizedUser();
        $this->actingAs($user);
        $url = $this->endpoint($name, $user);

        for ($attempt = 0; $attempt < $limit; $attempt++) {
            $this->assertValidationFailure($method, $url);
        }

        $this->invalidRequest($method, $url)->assertTooManyRequests()
            ->assertHeader('Retry-After', '60')
            ->assertHeader('X-RateLimit-Limit', (string) $limit)
            ->assertHeader('X-RateLimit-Remaining', '0');

        $this->actingAs($other);
        $this->assertValidationFailure($method, $this->endpoint($name, $other));
        $this->actingAs($user);
        $this->invalidRequest($method, $url)->assertTooManyRequests();

        $this->travel(61)->seconds();

        $this->assertValidationFailure($method, $url);
    }

    public static function limitedEndpoints(): array
    {
        return [
            'table exports' => ['POST', 'tables.output', 30],
            'penalty downloads' => ['POST', 'penalty-letters.download', 30],
            'penalty printing' => ['POST', 'penalty-letters.print', 30],
            'sdm staff lookup' => ['POST', 'sdm-memos.staff-lookup', 60],
            'sdm edit staff lookup' => ['POST', 'sdm-memos.staff-lookup-for-edit', 60],
            'recall staff lookup' => ['POST', 'recall-letters.staff-lookup', 60],
            'operator suggestions' => ['GET', 'aft-cash-check-reports.operator-suggestions', 60],
            'staff imports' => ['POST', 'outsourced-staff.import', 5],
            'feedback' => ['POST', 'feedback.store', 10],
        ];
    }

    public function test_export_routes_share_the_same_user_allowance(): void
    {
        $this->freezeTime();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->actingAs($this->authorizedUser());

        for ($attempt = 0; $attempt < 29; $attempt++) {
            $this->invalidRequest('POST', route('tables.output'))->assertUnprocessable();
        }

        $this->invalidRequest('POST', route('penalty-letters.download'))->assertUnprocessable();
        $this->invalidRequest('POST', route('penalty-letters.print'))->assertTooManyRequests();
        $this->invalidRequest('POST', route('tables.output'))->assertTooManyRequests();
    }

    public function test_sdm_create_and_edit_lookups_share_the_same_user_allowance(): void
    {
        $this->freezeTime();
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = $this->authorizedUser();
        $this->actingAs($user);
        $editUrl = $this->endpoint('sdm-memos.staff-lookup-for-edit', $user);

        for ($attempt = 0; $attempt < 59; $attempt++) {
            $this->invalidRequest('POST', route('sdm-memos.staff-lookup'))->assertUnprocessable();
        }

        $this->invalidRequest('POST', $editUrl)->assertUnprocessable();
        $this->invalidRequest('POST', $editUrl)->assertTooManyRequests();
        $this->invalidRequest('POST', route('sdm-memos.staff-lookup'))->assertTooManyRequests();
    }

    #[DataProvider('independentAllowances')]
    public function test_exhausting_one_allowance_does_not_consume_another(string $method, string $name, int $limit, string $otherMethod, string $otherName): void
    {
        $this->freezeTime();
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = $this->authorizedUser();
        $this->actingAs($user);
        $url = $this->endpoint($name, $user);
        $otherUrl = $this->endpoint($otherName, $user);

        for ($attempt = 0; $attempt < $limit; $attempt++) {
            $this->assertValidationFailure($method, $url);
        }

        $this->invalidRequest($method, $url)->assertTooManyRequests();
        $this->assertValidationFailure($otherMethod, $otherUrl);
    }

    public static function independentAllowances(): array
    {
        return [
            'exports do not consume feedback' => ['POST', 'tables.output', 30, 'POST', 'feedback.store'],
            'exports do not consume imports' => ['POST', 'tables.output', 30, 'POST', 'outsourced-staff.import'],
            'feedback does not consume imports' => ['POST', 'feedback.store', 10, 'POST', 'outsourced-staff.import'],
            'exports do not consume operator suggestions' => ['POST', 'tables.output', 30, 'GET', 'aft-cash-check-reports.operator-suggestions'],
            'sdm lookups do not consume recall lookups' => ['POST', 'sdm-memos.staff-lookup', 60, 'POST', 'recall-letters.staff-lookup'],
            'sdm lookups do not consume operator suggestions' => ['POST', 'sdm-memos.staff-lookup', 60, 'GET', 'aft-cash-check-reports.operator-suggestions'],
            'recall lookups do not consume operator suggestions' => ['POST', 'recall-letters.staff-lookup', 60, 'GET', 'aft-cash-check-reports.operator-suggestions'],
        ];
    }

    public function test_rate_limited_feedback_is_not_saved_and_is_recorded_in_the_activity_log(): void
    {
        $this->freezeTime();
        $user = User::factory()->create();
        $this->actingAs($user);

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->postJson(route('feedback.store'), [
                'message' => 'Please clarify the instructions.',
                'page_url' => route('profile.edit'),
            ])->assertCreated();
        }

        $this->postJson(route('feedback.store'), [
            'message' => 'This submission must be rejected.',
            'page_url' => route('profile.edit'),
        ])->assertTooManyRequests();

        $this->assertDatabaseCount('feedback', 10);
        $this->assertDatabaseMissing('feedback', ['message' => 'This submission must be rejected.']);
        $this->assertDatabaseHas('audit_logs', [
            'actor_id' => $user->id,
            'event' => 'activity.request',
            'after_values->route' => 'feedback.store',
            'after_values->status' => 429,
        ]);
    }

    private function authorizedUser(): User
    {
        return User::factory()->create()->assignRole([UserRole::Administrator, UserRole::CmcStaff, UserRole::Aft]);
    }

    private function endpoint(string $name, User $user): string
    {
        $parameters = match ($name) {
            'sdm-memos.staff-lookup-for-edit' => [ServiceDeficiencyMemo::factory()->create([
                'created_by' => $user->id, 'status' => MemoStatus::Draft, 'submitted_at' => null,
            ])],
            'recall-letters.staff-lookup' => [ServiceContract::query()->create([
                'contract_group' => (string) Str::ulid(),
                'contractor_id' => Contractor::factory()->create()->id,
                'service_type' => SdmType::Ticketing,
                'contract_number' => 'RATE-LIMIT-TEST',
                'title' => 'Rate limit test contract',
                'effective_from' => '2026-01-01',
                'effective_to' => '2028-01-01',
            ])],
            default => [],
        };

        return route($name, $parameters);
    }

    private function assertValidationFailure(string $method, string $url): void
    {
        $response = $this->invalidRequest($method, $url);

        if ($url === route('outsourced-staff.import')) {
            $response->assertRedirect(route('outsourced-staff.index'))
                ->assertSessionHasErrors(['file', 'invalid_aadhaar']);

            return;
        }

        $response->assertUnprocessable();
    }

    private function invalidRequest(string $method, string $url): TestResponse
    {
        // Reach validation without generating files, importing records, or storing feedback.
        if ($url === route('outsourced-staff.import')) {
            return $this->from(route('outsourced-staff.index'))->post($url, ['tab' => 'invalid']);
        }

        return $this->json($method, $url, ['tab' => 'invalid']);
    }
}
