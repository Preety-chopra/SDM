<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Enums\UserRole;
use App\Models\AftCashCheckReport;
use App\Models\AuditLog;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class TableDateSortingTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['incident_date', 'asc'])]
    #[TestWith(['incident_date', 'desc'])]
    #[TestWith(['submitted_at', 'asc'])]
    #[TestWith(['updated_at', 'desc'])]
    public function test_date_sorting_runs_before_pagination_and_keeps_filters(string $column, string $direction): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create()->assignRole(UserRole::Administrator);
        $memos = collect();
        foreach (range(12, 1) as $day) {
            $memos->push(ServiceDeficiencyMemo::factory()->create([
                'incident_date' => sprintf('2026-11-%02d', $day),
                'submitted_at' => sprintf('2026-11-%02d 10:00:00', $day),
                'updated_at' => sprintf('2026-11-%02d 10:00:00', $day),
            ]));
        }
        ServiceDeficiencyMemo::factory()->create(['incident_date' => '2026-10-01']);
        $expected = $direction === 'asc' ? $memos->reverse()->values() : $memos;
        $response = $this->actingAs($user)->get(route('sdm-memos.index', [
            'sort' => $column, 'direction' => $direction, 'incident_date_from' => '2026-11-01',
        ]));

        $response->assertOk();
        $this->assertSame($expected->take(10)->pluck('id')->all(), $response->viewData('memos')->pluck('id')->all());
        $this->assertStringContainsString('sort='.$column, $response->viewData('memos')->nextPageUrl());
        $this->assertStringContainsString('incident_date_from=2026-11-01', $response->viewData('memos')->nextPageUrl());
        $response->assertSee('data-date-sort="incident_date"', false);
    }

    public function test_toolbar_sort_urls_keep_filters_and_reset_all_page_numbers(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create()->assignRole(UserRole::Administrator);
        $response = $this->actingAs($user)->get(route('sdm-memos.index', [
            'sort' => 'incident_date', 'direction' => 'asc', 'per_page' => 25,
            'incident_date_from' => '2026-11-01', 'page' => 2, 'memos_page' => 3,
        ]));
        $response->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $source = $xpath->query('//table//span[@data-date-sort="incident_date" and @hidden]')->item(0);
        $this->assertNotNull($source);
        parse_str(parse_url($source->getAttribute('data-sort-desc-url'), PHP_URL_QUERY), $query);
        $this->assertSame('desc', $query['direction']);
        $this->assertSame('25', $query['per_page'] ?? null);
        $this->assertSame('2026-11-01', $query['incident_date_from']);
        $this->assertArrayNotHasKey('page', $query);
        $this->assertArrayNotHasKey('memos_page', $query);
        $this->assertSame(0, $xpath->query('//table/thead//a[@data-date-sort] | //table/thead//button[@data-date-sort]')->length);
        $this->assertSame(1, $xpath->query('//template[@data-table-output-template]//*[@data-table-sort-slot]')->length);
        $this->assertSame(1, $xpath->query('//template[@data-table-date-sort-template]//select[@aria-label="Sort By"]')->length);
        $this->assertSame(1, $xpath->query('//template[@data-table-date-sort-template]//button[@data-sort-direction="asc"]')->length);
        $this->assertSame(1, $xpath->query('//template[@data-table-date-sort-template]//button[@data-sort-direction="desc"]')->length);
    }

    #[TestWith([['sort' => 'station_name', 'direction' => 'asc']])]
    #[TestWith([['sort' => 'incident_date desc; DROP TABLE users', 'direction' => 'asc']])]
    #[TestWith([['sort' => ['incident_date'], 'direction' => ['desc']]])]
    #[TestWith([['sort' => 'incident_date', 'direction' => 'invalid']])]
    public function test_invalid_sorting_falls_back_to_the_existing_order(array $query): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create()->assignRole(UserRole::Administrator);
        $older = ServiceDeficiencyMemo::factory()->create(['incident_date' => '2026-12-01', 'created_at' => '2026-11-01']);
        $newer = ServiceDeficiencyMemo::factory()->create(['incident_date' => '2026-01-01', 'created_at' => '2026-11-02']);

        $this->actingAs($user)->get(route('sdm-memos.index', $query))->assertOk()
            ->assertViewHas('memos', fn ($memos) => $memos->pluck('id')->all() === [$newer->id, $older->id]);
    }

    public function test_station_controller_sorting_cannot_expose_another_users_submissions(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create()->assignRole(UserRole::Station);
        $later = ServiceDeficiencyMemo::factory()->create(['created_by' => $user->id, 'submitted_at' => '2026-11-12']);
        $earlier = ServiceDeficiencyMemo::factory()->create(['created_by' => $user->id, 'submitted_at' => '2026-11-01']);
        ServiceDeficiencyMemo::factory()->create(['created_by' => User::factory(), 'submitted_at' => '2026-01-01']);

        $this->actingAs($user)->get(route('sdm-memos.index', ['sort' => 'submitted_at', 'direction' => 'asc']))
            ->assertOk()->assertViewHas('memos', fn ($memos) => $memos->pluck('id')->all() === [$earlier->id, $later->id]);
    }

    public function test_drafts_sort_by_last_saved_with_deterministic_ties(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create()->assignRole(UserRole::Station);
        $first = ServiceDeficiencyMemo::factory()->create(['created_by' => $user->id, 'status' => MemoStatus::Draft, 'updated_at' => '2026-11-01']);
        $second = ServiceDeficiencyMemo::factory()->create(['created_by' => $user->id, 'status' => MemoStatus::Draft, 'updated_at' => '2026-11-01']);
        ServiceDeficiencyMemo::factory()->create(['created_by' => $user->id, 'status' => MemoStatus::Draft, 'updated_at' => '2026-11-02']);

        $this->actingAs($user)->get(route('sdm-memos.drafts', ['sort' => 'updated_at', 'direction' => 'asc']))
            ->assertOk()->assertViewHas('memos', fn ($memos) => $memos->take(2)->pluck('id')->all() === [$first->id, $second->id]);
    }

    #[TestWith(['asc'])]
    #[TestWith(['desc'])]
    public function test_blank_submission_dates_stay_last_in_both_directions(string $direction): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create()->assignRole(UserRole::Administrator);
        $blank = ServiceDeficiencyMemo::factory()->create(['submitted_at' => null]);
        $early = ServiceDeficiencyMemo::factory()->create(['submitted_at' => '2026-11-01']);
        $late = ServiceDeficiencyMemo::factory()->create(['submitted_at' => '2026-12-01']);

        $expected = $direction === 'asc' ? [$early->id, $late->id, $blank->id] : [$late->id, $early->id, $blank->id];
        $this->actingAs($user)->get(route('sdm-memos.index', ['sort' => 'submitted_at', 'direction' => $direction]))
            ->assertOk()->assertViewHas('memos', fn ($memos) => $memos->pluck('id')->all() === $expected);
    }

    #[TestWith(['administrator'])]
    #[TestWith(['station'])]
    #[TestWith(['station_manager'])]
    #[TestWith(['assistant_manager'])]
    #[TestWith(['manager_operations'])]
    #[TestWith(['cmc_team_lead'])]
    #[TestWith(['cmc_staff'])]
    #[TestWith(['deputy_general_manager'])]
    #[TestWith(['aft'])]
    #[TestWith(['dgm_aft'])]
    public function test_every_user_role_has_date_sorting_controls(string $role): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create()->assignRole($role);

        $route = $role === UserRole::DgmAft->value ? 'aft-cash-check-reports.index' : 'sdm-memos.index';
        $this->actingAs($user)->get(route($route))->assertOk()
            ->assertSee('data-sort-label="Submitted on"', false)->assertSee('aria-label="Sort By"', false);
    }

    #[TestWith(['period_from'])]
    #[TestWith(['period_to'])]
    #[TestWith(['submitted_at'])]
    public function test_aft_reports_sort_by_dates_without_exposing_other_reports(string $column): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create()->assignRole(UserRole::Aft);
        $attributes = ['created_by' => $user->id, 'creator_name' => $user->name];
        $late = AftCashCheckReport::query()->create([...$attributes, $column => '2026-12-01']);
        $early = AftCashCheckReport::query()->create([...$attributes, $column => '2026-01-01']);
        AftCashCheckReport::query()->create(['created_by' => User::factory()->create()->id, 'creator_name' => 'Other', $column => '2025-01-01']);

        $this->actingAs($user)->get(route('aft-cash-check-reports.index', ['sort' => $column, 'direction' => 'asc']))
            ->assertOk()->assertViewHas('reports', fn ($reports) => $reports->pluck('id')->all() === [$early->id, $late->id]);
    }

    public function test_activity_log_sorts_by_the_actual_timestamp(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create()->assignRole(UserRole::Administrator);
        $late = new AuditLog(['event' => 'memo.updated', 'auditable_type' => User::class, 'auditable_id' => $user->id]);
        $late->created_at = '2026-11-01 18:00:00';
        $late->save();
        $early = new AuditLog(['event' => 'memo.updated', 'auditable_type' => User::class, 'auditable_id' => $user->id]);
        $early->created_at = '2026-11-01 09:00:00';
        $early->save();

        $this->actingAs($user)->get(route('user-activity.index', ['event' => 'memo.updated', 'sort' => 'created_at', 'direction' => 'asc']))
            ->assertOk()->assertViewHas('activities', fn ($logs) => $logs->pluck('id')->all() === [$early->id, $late->id]);
    }
}
