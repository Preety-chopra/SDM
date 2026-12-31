<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Enums\UserRole;
use App\Enums\WorkflowStepType;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class SdmLastUpdatedTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith([UserRole::Administrator])]
    #[TestWith([UserRole::Station])]
    #[TestWith([UserRole::StationManager])]
    #[TestWith([UserRole::AssistantManager])]
    #[TestWith([UserRole::ManagerOperations])]
    #[TestWith([UserRole::CmcTeamLead])]
    #[TestWith([UserRole::CmcStaff])]
    #[TestWith([UserRole::DeputyGeneralManager])]
    #[TestWith([UserRole::Aft])]
    public function test_every_role_with_sdm_access_sees_the_sdms_last_update_date_and_time(UserRole $role): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create()->assignRole($role);
        $memo = ServiceDeficiencyMemo::factory()->create([
            'created_by' => $user->id,
            'serial_number' => 'LAST-UPDATED-SDM',
            'submitted_at' => '2026-12-01 09:00:00',
            'updated_at' => '2026-12-14 16:45:00',
        ]);
        $memo->workflowSteps()->create([
            'sequence' => 1, 'stage' => WorkflowStepType::StationManager,
            'role' => UserRole::StationManager->value, 'assigned_to' => $user->id, 'assigned_name' => $user->name,
        ]);

        $response = $this->actingAs($user)->get(route('sdm-memos.index'));

        $response->assertOk();
        $response->assertSee('aria-label="Open Last Updated On filter"', false)
            ->assertSee('name="updated_date"', false)
            ->assertDontSee('aria-label="Suggested dates"', false);
        $document = new DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $heading = $xpath->query('//table/thead/tr/th[contains(., "Last Updated On")]')->item(0);
        $this->assertNotNull($heading);
        $this->assertSame(1, $xpath->query('.//*[@data-date-sort="updated_at" and @data-sort-label="Last Updated On"]', $heading)->length);
        $column = $xpath->query('preceding-sibling::th', $heading)->length + 1;
        $this->assertSame('14-12-2026 16:45', $xpath->evaluate('normalize-space(//table/tbody/tr[contains(., "LAST-UPDATED-SDM")]/td['.$column.'])'));
    }

    #[TestWith(['asc'])]
    #[TestWith(['desc'])]
    public function test_station_users_sort_last_updates_by_date_and_time_within_their_own_submissions(string $direction): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create()->assignRole(UserRole::Station);
        $earlier = ServiceDeficiencyMemo::factory()->create([
            'created_by' => $user->id, 'submitted_at' => '2026-12-01 09:00:00', 'updated_at' => '2026-12-14 09:00:00',
        ]);
        $later = ServiceDeficiencyMemo::factory()->create([
            'created_by' => $user->id, 'submitted_at' => '2026-12-01 08:00:00', 'updated_at' => '2026-12-14 16:45:00',
        ]);
        ServiceDeficiencyMemo::factory()->create(['created_by' => User::factory(), 'updated_at' => '2026-12-14 12:00:00']);

        $response = $this->actingAs($user)->get(route('sdm-memos.index', ['sort' => 'updated_at', 'direction' => $direction]));

        $response->assertOk();
        $this->assertSame(
            $direction === 'asc' ? [$earlier->id, $later->id] : [$later->id, $earlier->id],
            $response->viewData('memos')->pluck('id')->all(),
        );
    }

    public function test_station_drafts_show_last_updated_on(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create()->assignRole(UserRole::Station);
        ServiceDeficiencyMemo::factory()->create([
            'created_by' => $user->id, 'status' => MemoStatus::Draft,
            'submitted_at' => null, 'updated_at' => '2026-12-14 16:45:00',
        ]);

        $this->actingAs($user)->get(route('sdm-memos.drafts'))
            ->assertOk()->assertSee('Last Updated On')->assertSee('14-12-2026 16:45')
            ->assertSee('data-date-sort="updated_at"', false);
    }

    #[TestWith([UserRole::Administrator, 'sdm-memos.index'])]
    #[TestWith([UserRole::Station, 'sdm-memos.index'])]
    #[TestWith([UserRole::Station, 'sdm-memos.drafts'])]
    public function test_last_update_calendar_filters_the_whole_day_before_pagination_and_preserves_sorting(UserRole $role, string $route): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create()->assignRole($role);
        $attributes = [
            'created_by' => $user->id,
            'status' => $route === 'sdm-memos.drafts' ? MemoStatus::Draft : MemoStatus::AwaitingStationManager,
            'incident_date' => '2026-11-01',
            'submitted_at' => $route === 'sdm-memos.drafts' ? null : '2026-12-01 09:00:00',
        ];
        $first = ServiceDeficiencyMemo::factory()->create([...$attributes, 'updated_at' => '2026-12-14 00:00:00']);
        $last = ServiceDeficiencyMemo::factory()->create([...$attributes, 'updated_at' => '2026-12-14 23:59:59']);
        ServiceDeficiencyMemo::factory()->create([...$attributes, 'updated_at' => '2026-12-13 23:59:59']);
        ServiceDeficiencyMemo::factory()->count(11)->create([...$attributes, 'updated_at' => '2026-12-15 00:00:00']);
        ServiceDeficiencyMemo::factory()->create([
            'created_by' => User::factory(), 'status' => MemoStatus::Draft,
            'submitted_at' => null, 'updated_at' => '2026-12-14 12:00:00',
        ]);

        $response = $this->actingAs($user)->get(route($route, [
            'updated_date' => '2026-12-14', 'sort' => 'updated_at', 'direction' => 'asc',
        ]))->assertOk();

        $this->assertSame([$first->id, $last->id], $response->viewData('memos')->pluck('id')->all());
        $this->assertSame('2026-12-14', $response->viewData('filters')['updated_date']);
        $response->assertSee('value="2026-12-14"', false)->assertDontSee('aria-label="Suggested dates"', false);

        $cleared = $this->get(route($route, ['updated_date' => '']))->assertOk();
        $this->assertSame(14, $cleared->viewData('memos')->total());
    }

    #[TestWith(['sdm-memos.index', 'invalid'])]
    #[TestWith(['sdm-memos.index', '2026-02-30'])]
    #[TestWith(['sdm-memos.drafts', 'invalid'])]
    public function test_last_update_calendar_rejects_invalid_dates(string $route, string $date): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create()->assignRole(UserRole::Station);

        $this->actingAs($user)->get(route($route, ['updated_date' => $date]))
            ->assertSessionHasErrors('updated_date');
    }
}
