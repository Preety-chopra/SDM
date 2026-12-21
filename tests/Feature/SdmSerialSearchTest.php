<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Enums\WorkflowStepType;
use App\Models\Contractor;
use App\Models\HistoricalSdm;
use App\Models\HistoricalSdmImport;
use App\Models\Line;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class SdmSerialSearchTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public static function searchableRoles(): array
    {
        return array_combine(
            array_map(fn (UserRole $role) => $role->value, array_filter(UserRole::cases(), fn (UserRole $role) => ! in_array($role, [UserRole::Station, UserRole::DgmAft], true))),
            array_map(fn (UserRole $role) => [$role], array_filter(UserRole::cases(), fn (UserRole $role) => ! in_array($role, [UserRole::Station, UserRole::DgmAft], true))),
        );
    }

    #[DataProvider('searchableRoles')]
    public function test_each_role_can_search_the_serial_number_within_its_list(UserRole $role): void
    {
        $user = $this->user($role);
        $match = $this->memo('SDM/CFA/2026/00001', $user);
        $this->memo('SDM/CFA/2026/00002', $user);

        $response = $this->actingAs($user)->get(route('sdm-memos.index', ['serial_number' => $match->serial_number]))
            ->assertOk()
            ->assertSee('Search SDM serial number')
            ->assertSeeInOrder(['<thead', 'SDM serial number', 'data-sdm-serial-search', '</thead>'], false)
            ->assertViewHas('memos', fn ($memos) => $memos->pluck('id')->all() === [$match->id]);

        $this->assertSearchesAreInColumnHeaders($response->getContent());
    }

    public function test_dgm_aft_cannot_search_assigned_memos_by_serial_number(): void
    {
        $user = $this->user(UserRole::DgmAft);
        $memo = $this->memo('DGM-AFT-PRIVATE-SDM', $user);

        $this->actingAs($user)->get(route('sdm-memos.index', ['serial_number' => $memo->serial_number]))
            ->assertForbidden();
    }

    #[DataProvider('searchableRoles')]
    public function test_each_role_can_search_a_substring_anywhere_in_the_serial_number(UserRole $role): void
    {
        $user = $this->user($role);
        $match = $this->memo('SDM/CFA/2026/00001', $user);
        $this->memo('SDM/TKT/2026/00002', $user);

        $this->actingAs($user)->get(route('sdm-memos.index', ['serial_number' => 'CFA/2026']))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos) => $memos->modelKeys() === [$match->id]);
    }

    #[TestWith(['SDM/'])]
    #[TestWith(['CFA/2026'])]
    #[TestWith(['00001'])]
    #[TestWith(['cfa/2026'])]
    public function test_partial_search_returns_every_matching_serial_number(string $term): void
    {
        $user = $this->user(UserRole::Administrator);
        $first = $this->memo('SDM/CFA/2026/00001', $user);
        $second = $this->memo('SDM/CFA/2026/00001-SECOND', $user);
        $this->memo('OTHER-SERIAL', $user);

        $this->actingAs($user)->get(route('sdm-memos.index', ['serial_number' => $term]))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos) => $memos->pluck('id')->sort()->values()->all() === [$first->id, $second->id]);
    }

    public function test_partial_search_does_not_treat_sql_as_a_query(): void
    {
        $user = $this->user(UserRole::Administrator);
        $this->memo('SDM/CFA/2026/00001', $user);

        $this->actingAs($user)->get(route('sdm-memos.index', ['serial_number' => "' OR 1=1 --"]))
            ->assertOk()->assertViewHas('memos', fn ($memos) => $memos->isEmpty());
    }

    public function test_search_respects_station_manager_assignment_and_does_not_reveal_another_list(): void
    {
        $viewer = $this->user(UserRole::StationManager);
        $other = $this->user(UserRole::StationManager);
        $memo = $this->memo('PRIVATE-SDM', $other);

        $this->actingAs($viewer)->get(route('sdm-memos.index', ['serial_number' => 'PRIVATE']))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos) => $memos->isEmpty())
            ->assertSee('No SDM found in this list');
    }

    public function test_search_keeps_category_and_other_active_filters(): void
    {
        $user = $this->user(UserRole::Administrator);
        $memo = $this->memo('WRONG-TYPE', $user);

        $this->actingAs($user)->get(route('sdm-memos.index', [
            'serial_number' => 'WRONG', 'service_type' => SdmType::Ticketing->value,
        ]))->assertOk()->assertViewHas('memos', fn ($memos) => $memos->isEmpty())
            ->assertSee('No SDM found in this list');
    }

    public function test_a_matching_memo_from_another_category_is_not_included(): void
    {
        $user = $this->user(UserRole::StationManager);
        $memo = $this->memo('WRONG-CATEGORY', $user);

        $this->actingAs($user)->get(route('sdm-memos.index', [
            'category' => 'transferred', 'serial_number' => 'CATEGORY',
        ]))->assertOk()->assertViewHas('memos', fn ($memos) => $memos->isEmpty())
            ->assertSee('No SDM found in this list');
    }

    public function test_search_finds_a_memo_beyond_the_first_page_and_dashboard_limit(): void
    {
        $user = $this->user(UserRole::StationManager);
        $oldest = $this->memo('OLDEST-SDM', $user);
        $oldest->update(['created_at' => now()->subDay(), 'submitted_at' => now()->subHour()]);
        foreach (range(1, 16) as $number) {
            $this->memo('NEWER-SDM-'.$number, $user);
        }

        $this->actingAs($user)->get(route('sdm-memos.index', ['serial_number' => $oldest->serial_number]))
            ->assertOk()->assertViewHas('memos', fn ($memos) => $memos->pluck('id')->all() === [$oldest->id]);
        $this->get(route('dashboard', ['serial_number' => $oldest->serial_number]))
            ->assertOk()->assertViewHas('stationManagerDashboard', fn ($dashboard) => $dashboard['recent_sdms']->pluck('id')->all() === [$oldest->id]);
    }

    public function test_serial_search_validates_input(): void
    {
        $this->actingAs($this->user(UserRole::Administrator))
            ->get(route('sdm-memos.index', ['serial_number' => ['invalid']]))
            ->assertSessionHasErrors('serial_number');
    }

    public function test_zero_is_a_search_term_instead_of_clearing_the_filter(): void
    {
        $user = $this->user(UserRole::Administrator);
        $this->memo('NOT-ZERO', $user);

        $this->actingAs($user)->get(route('sdm-memos.index', ['serial_number' => '0']))
            ->assertOk()->assertViewHas('memos', fn ($memos) => $memos->isEmpty())
            ->assertSee('No SDM found in this list');
    }

    public function test_station_controller_can_search_its_own_submitted_serial_numbers(): void
    {
        $user = $this->user(UserRole::Station);
        $match = $this->memo('STATION-MATCH', $user);
        $this->memo('STATION-OTHER', $user);
        $foreign = $this->memo('STATION-PRIVATE', $this->user(UserRole::Station));

        $response = $this->actingAs($user)->get(route('sdm-memos.index', ['serial_number' => 'MATCH']))
            ->assertOk()->assertSee('data-sdm-serial-search', false)
            ->assertViewHas('memos', fn ($memos) => $memos->modelKeys() === [$match->id]);

        $this->assertSearchesAreInColumnHeaders($response->getContent());
        $this->get(route('sdm-memos.index', ['serial_number' => $foreign->serial_number]))
            ->assertOk()->assertViewHas('memos', fn ($memos) => $memos->isEmpty());
    }

    #[TestWith([UserRole::Aft])]
    #[TestWith([UserRole::DgmAft])]
    public function test_dashboard_without_an_sdm_list_does_not_show_an_inactive_search(UserRole $role): void
    {
        $this->actingAs($this->user($role))->get(route('dashboard'))
            ->assertOk()->assertDontSee('data-sdm-serial-search', false);
    }

    public static function dashboards(): array
    {
        return [
            'station manager' => [UserRole::StationManager, WorkflowStepType::StationManager, 'stationManagerDashboard'],
            'line manager' => [UserRole::AssistantManager, WorkflowStepType::LineReview, 'lineManagerDashboard'],
            'AM/Manager CMC' => [UserRole::ManagerOperations, WorkflowStepType::AmCmcToScrutiny, 'workflowRoleDashboard'],
            'CMC SM' => [UserRole::CmcTeamLead, WorkflowStepType::CmcAssignment, 'workflowRoleDashboard'],
            'CMC staff' => [UserRole::CmcStaff, WorkflowStepType::CmcAssessment, 'workflowRoleDashboard'],
            'Dy. HOD/CMC' => [UserRole::DeputyGeneralManager, WorkflowStepType::DgmApproval, 'workflowRoleDashboard'],
        ];
    }

    #[DataProvider('dashboards')]
    public function test_dashboard_search_filters_the_role_scoped_list(UserRole $role, WorkflowStepType $stage, string $viewKey): void
    {
        $user = $this->user($role);
        $match = $this->memo('DASHBOARD-MATCH', $user);
        $other = $this->memo('DASHBOARD-OTHER', $user);
        foreach ([$match, $other] as $memo) {
            $memo->currentWorkflowStep->update(['stage' => $stage->value, 'role' => $role->value]);
        }

        $response = $this->actingAs($user)->get(route('dashboard', ['serial_number' => 'BOARD-MAT']))
            ->assertOk()
            ->assertViewHas($viewKey, fn ($dashboard) => $dashboard['recent_sdms']->pluck('id')->all() === [$match->id]);

        if ($role === UserRole::StationManager) {
            $response->assertDontSee('data-sdm-serial-search', false);

            return;
        }

        $response->assertSee('data-sdm-serial-search', false);
        $this->assertSearchesAreInColumnHeaders($response->getContent());
    }

    public function test_chart_search_keeps_role_and_selected_bar_constraints(): void
    {
        $user = $this->user(UserRole::CmcStaff);
        $match = $this->memo('CHART-MATCH', $user);
        $match->currentWorkflowStep->update(['stage' => WorkflowStepType::CmcAssessment->value, 'role' => UserRole::CmcStaff->value]);
        $this->memo('CHART-OTHER', $user)->update(['cmc_staff_id' => $user->id]);
        $foreign = $this->memo('CHART-FOREIGN', $this->user(UserRole::CmcStaff));

        $this->actingAs($user)->getJson(route('dashboard.chart-sdms', ['serial_number' => 'MATCH']))
            ->assertOk()->assertJsonCount(1, 'memos')->assertJsonPath('memos.0.id', $match->id);
        $this->getJson(route('dashboard.chart-sdms', ['serial_number' => 'MATCH', 'service_type' => SdmType::Ticketing->value]))
            ->assertOk()->assertJsonCount(0, 'memos');
        $this->getJson(route('dashboard.chart-sdms', ['serial_number' => 'FOREIGN']))
            ->assertOk()->assertJsonCount(0, 'memos');
    }

    public function test_line_popup_search_stays_within_the_selected_line(): void
    {
        $user = $this->user(UserRole::AssistantManager);
        $match = $this->memo('LINE-MATCH', $user);
        $other = $this->memo('LINE-OTHER', $user);
        foreach ([$match, $other] as $memo) {
            $memo->currentWorkflowStep->update(['stage' => WorkflowStepType::LineReview->value, 'role' => UserRole::AssistantManager->value]);
        }

        $this->actingAs($user)->getJson(route('dashboard.line-sdms', ['line_code' => 'SEARCH', 'serial_number' => 'MATCH']))
            ->assertOk()->assertJsonCount(1, 'memos')->assertJsonPath('memos.0.id', $match->id);
        $this->getJson(route('dashboard.line-sdms', ['line_code' => 'OTHER', 'serial_number' => 'MATCH']))
            ->assertOk()->assertJsonCount(0, 'memos');
    }

    public function test_history_search_filters_both_history_views_without_changing_employee_scope(): void
    {
        $user = $this->user(UserRole::CmcStaff);
        $contractor = Contractor::factory()->create();
        $match = $this->memo('HISTORY-MATCH', $user);
        $other = $this->memo('HISTORY-OTHER', $user);
        foreach ([$match, $other] as $memo) {
            $memo->update(['contractor_id' => $contractor->id, 'employee_number' => '0001']);
        }
        $parameters = ['contractor_id' => $contractor->id, 'employee_number' => '0001', 'serial_number' => 'MATCH'];

        $response = $this->actingAs($user)->get(route('employee-history.index', $parameters))
            ->assertOk()->assertViewHas('records', fn ($records) => $records->pluck('memo')->all() === [$match->serial_number]);
        $this->assertSearchesAreInColumnHeaders($response->getContent());
        $response = $this->get(route('employee-history.assessments', $parameters))
            ->assertOk()->assertViewHas('memos', fn ($memos) => $memos->pluck('id')->all() === [$match->id]);
        $this->assertSearchesAreInColumnHeaders($response->getContent());
        $response = $this->get(route('employee-history.index', [...$parameters, 'employee_number' => '9999']))
            ->assertOk()->assertSee('No SDM found in this list');
        $this->assertSearchesAreInColumnHeaders($response->getContent());
    }

    #[TestWith(['00047'])]
    #[TestWith(['004'])]
    public function test_imported_serial_search_preserves_leading_zeros_and_cumulative_history(string $term): void
    {
        $user = $this->user(UserRole::CmcStaff);
        $contractor = Contractor::factory()->create();
        $import = HistoricalSdmImport::query()->create([
            'contractor_id' => $contractor->id, 'source_file' => 'search.xlsx',
            'source_sha256' => hash('sha256', 'serial-search'), 'source_sheet' => 'SDMs', 'row_count' => 2, 'summary' => [],
        ]);
        foreach (['47', '00047'] as $index => $serial) {
            HistoricalSdm::query()->create([
                'import_id' => $import->id, 'contractor_id' => $contractor->id, 'source_row' => $index + 1,
                'employee_number' => '0001', 'memo_number' => $serial, 'employee_name' => 'Search employee',
                'incident_date' => '2026-09-0'.($index + 1), 'negative_points' => 5, 'import_issues' => [],
            ]);
        }
        $parameters = ['contractor_id' => $contractor->id, 'employee_number' => '0001', 'serial_number' => $term];

        $this->actingAs($user)->get(route('employee-history.index', $parameters))
            ->assertOk()->assertViewHas('records', fn ($records) => $records->pluck('memo')->all() === ['00047']
                && $records->first()['cumulative'] === 10.0);
        $this->get(route('employee-history.assessments', $parameters))
            ->assertOk()->assertViewHas('historicalRecords', fn ($records) => $records->pluck('memo_number')->all() === ['00047']);
    }

    private function assertSearchesAreInColumnHeaders(string $html): void
    {
        $document = new \DOMDocument;
        @$document->loadHTML($html);
        $xpath = new \DOMXPath($document);

        $this->assertGreaterThan(0, $xpath->query('//th//*[@data-sdm-serial-search]')->length);
        $this->assertSame(0, $xpath->query('//*[@data-sdm-serial-search and not(ancestor::th)]')->length);
        $this->assertSame(0, $xpath->query('//form[.//button[normalize-space()="Back"]]//input[@type="search"]')->length);
        foreach ($xpath->query('//th[contains(translate(text(), "ABCDEFGHIJKLMNOPQRSTUVWXYZ", "abcdefghijklmnopqrstuvwxyz"), "sdm serial number")]') as $header) {
            $this->assertSame(1, $xpath->query('.//*[@data-sdm-serial-search]', $header)->length);
        }
        foreach ($xpath->query('//th//input[@name="serial_number" and @type="search"]') as $input) {
            $formId = $input->getAttribute('form');
            $forms = $xpath->query('//form[@id="'.$formId.'"]');
            $this->assertSame(1, $forms->length, 'Serial search must submit a valid form.');
            $this->assertSame('GET', $forms->item(0)->getAttribute('method'));
            $this->assertSame(0, $xpath->query('.//input[@type="hidden" and @name="serial_number"]', $forms->item(0))->length);
            $this->assertSame(0, $xpath->query('.//input[@name="page" or @name="memos_page" or @name="historical_page"]', $forms->item(0))->length);
        }
    }

    private function user(UserRole $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }

    private function memo(string $serial, User $user): ServiceDeficiencyMemo
    {
        $line = Line::query()->firstOrCreate(['code' => 'SEARCH'], ['name' => 'Search line', 'is_active' => true]);
        $station = Station::query()->firstOrCreate(['code' => 'SEARCH-1'], ['name' => 'Search station', 'line_id' => $line->id, 'is_active' => true]);
        $memo = ServiceDeficiencyMemo::query()->create([
            'service_type' => SdmType::Cfs->value, 'serial_number' => $serial,
            'station_id' => $station->id, 'station_name' => $station->name, 'line_code' => $line->code,
            'line_name' => $line->name, 'incident_date' => now()->toDateString(),
            'status' => MemoStatus::AmCmcReview->value, 'workflow_version' => 2,
            'created_by' => $user->id, 'submitted_at' => now(),
        ]);
        $step = $memo->workflowSteps()->create([
            'round' => 1, 'sequence' => 1, 'stage' => WorkflowStepType::StationManager->value,
            'role' => UserRole::StationManager->value, 'assigned_to' => $user->id,
            'assigned_name' => $user->name, 'assigned_employee_number' => $user->employee_number,
            'decision' => 'pending',
        ]);
        $memo->update(['current_workflow_step_id' => $step->id]);

        return $memo;
    }
}
