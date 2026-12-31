<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Models\Line;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class StationControllerHeaderFilterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_view_all_has_a_header_control_for_every_filterable_column(): void
    {
        $controller = $this->controller();

        $response = $this->actingAs($controller)->get(route('sdm-memos.index'));

        $response->assertOk();
        foreach (['SDM type', 'SDM deficiency', 'Line', 'Station', 'Submitted on', 'Submitted to', 'Status'] as $label) {
            $response->assertSee('aria-label="Open '.$label.' filter"', false);
        }
        $response->assertSee('Clear filters')->assertSee('All statuses');
    }

    public function test_type_ahead_suggests_only_values_from_the_controllers_visible_submissions(): void
    {
        $controller = $this->controller();
        $visible = $this->memo($controller, 'VISIBLE-SDM');
        $this->recipient($visible, 'Visible Manager', 'SM-VISIBLE');
        $private = $this->memo($this->controller(), 'PRIVATE-SDM');
        $this->recipient($private, 'Private Manager', 'SM-PRIVATE');

        $this->actingAs($controller)->get(route('sdm-memos.index'))
            ->assertOk()
            ->assertSee('aria-label="Search Line options"', false)
            ->assertSee('aria-label="Search Station options"', false)
            ->assertSee('list="sdm-filter-form-serial-options"', false)
            ->assertSee('value="VISIBLE-SDM"', false)
            ->assertSee('value="SM-VISIBLE" label="Visible Manager"', false)
            ->assertSee('name="submitted_date_from" type="date"', false)
            ->assertDontSee('aria-label="Suggested dates"', false)
            ->assertDontSee('PRIVATE-SDM')
            ->assertDontSee('SM-PRIVATE');
    }

    #[TestWith(['service_type'])]
    #[TestWith(['line_code'])]
    #[TestWith(['station_id'])]
    #[TestWith(['submitted_date_to'])]
    #[TestWith(['status'])]
    public function test_header_filters_select_only_matching_submissions_owned_by_the_controller(string $field): void
    {
        $controller = $this->controller();
        $matching = $this->memo($controller, 'MATCH');
        $line = Line::query()->create(['code' => 'BLUE', 'name' => 'Blue', 'is_active' => true]);
        $station = Station::query()->create(['code' => 'B1', 'name' => 'Blue Station', 'line_id' => $line->id, 'is_active' => true]);
        $this->memo($controller, 'OTHER')->update([
            'service_type' => SdmType::Ticketing, 'line_code' => 'BLUE', 'station_id' => $station->id,
            'submitted_at' => '2026-12-02 10:00:00', 'status' => MemoStatus::LineReview,
        ]);
        $this->memo($this->controller(), 'PRIVATE')->update(['station_id' => $matching->station_id]);
        $this->memo($controller, 'DRAFT')->update(['status' => MemoStatus::Draft, 'submitted_at' => null]);
        $filters = [
            'service_type' => SdmType::Cfs->value, 'line_code' => 'RED', 'station_id' => $matching->station_id,
            'submitted_date_to' => '2026-12-01', 'status' => 'pending',
        ];

        $this->actingAs($controller)->get(route('sdm-memos.index', [$field => $filters[$field]]))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->all() === [$matching->id]);
    }

    public function test_submission_dates_use_submitted_at_instead_of_incident_date_and_allow_an_inclusive_range(): void
    {
        $controller = $this->controller();
        $matching = $this->memo($controller, 'MATCH');
        $this->memo($controller, 'OLD')->update(['submitted_at' => '2026-11-30 23:59:59']);
        $this->memo($controller, 'NEW')->update(['submitted_at' => '2026-12-02 00:00:00']);

        $this->actingAs($controller)->get(route('sdm-memos.index', [
            'submitted_date_from' => '2026-12-01', 'submitted_date_to' => '2026-12-01',
        ]))->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->all() === [$matching->id]);
    }

    #[TestWith([1, 'Target Manager'])]
    #[TestWith([1, 'SM-TARGET'])]
    #[TestWith([2, 'Target Manager'])]
    #[TestWith([2, 'SM-TARGET'])]
    public function test_submitted_to_search_matches_the_displayed_recipient_for_both_workflows(int $version, string $search): void
    {
        $controller = $this->controller();
        $matching = $this->memo($controller, 'MATCH', $version);
        $this->recipient($matching, 'Target Manager', 'SM-TARGET');
        $other = $this->memo($controller, 'OTHER', $version);
        $this->recipient($other, 'Other Manager', 'SM-OTHER');
        $private = $this->memo($this->controller(), 'PRIVATE', $version);
        $this->recipient($private, 'Target Manager', 'SM-TARGET');

        $this->actingAs($controller)->get(route('sdm-memos.index', ['submitted_to' => $search]))
            ->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->all() === [$matching->id])
            ->assertSee('value="'.$search.'"', false);
    }

    public function test_status_filter_groups_all_processed_statuses_and_can_be_cleared(): void
    {
        $controller = $this->controller();
        $pending = $this->memo($controller, 'PENDING', 2);
        $pending->update(['status' => MemoStatus::AwaitingStationManager]);
        $processed = $this->memo($controller, 'PROCESSED');
        $processed->update(['status' => MemoStatus::LineReview]);
        $closed = $this->memo($controller, 'CLOSED');
        $closed->update(['status' => MemoStatus::Closed]);

        $this->actingAs($controller)->get(route('sdm-memos.index', ['status' => 'processed_by_sm']))
            ->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->all() === [$closed->id, $processed->id]);
        $this->get(route('sdm-memos.index', ['status' => 'pending']))
            ->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->all() === [$pending->id]);
        $this->get(route('sdm-memos.index'))->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->count() === 3);
    }

    public function test_recipient_filter_uses_the_latest_station_manager_assignment_that_the_table_displays(): void
    {
        $controller = $this->controller();
        $memo = $this->memo($controller, 'REASSIGNED', 2);
        $this->recipient($memo, 'Previous Manager', 'SM-PREVIOUS');
        $this->recipient($memo, 'Current Manager', 'SM-CURRENT', 2);

        $this->actingAs($controller)->get(route('sdm-memos.index', ['submitted_to' => 'Current Manager']))
            ->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->all() === [$memo->id]);
        $this->get(route('sdm-memos.index', ['submitted_to' => 'Previous Manager']))
            ->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->isEmpty());
    }

    public function test_recipient_search_is_escaped_when_redisplayed(): void
    {
        $search = '\"><script>alert(1)</script>';

        $this->actingAs($this->controller())->get(route('sdm-memos.index', ['submitted_to' => $search]))
            ->assertOk()->assertSee('value="'.e($search).'"', false)->assertDontSee($search, false);
    }

    public function test_filters_run_before_the_recent_ten_limit_and_combine_with_serial_search(): void
    {
        $controller = $this->controller();
        $matching = $this->memo($controller, 'OLDER-MATCH');
        for ($number = 0; $number < 10; $number++) {
            $this->memo($controller, 'NEW-'.$number)->update(['submitted_at' => '2026-12-02', 'service_type' => SdmType::Ticketing]);
        }

        $this->actingAs($controller)->get(route('sdm-memos.index', ['service_type' => SdmType::Cfs->value]))
            ->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->all() === [$matching->id]);
        $this->get(route('sdm-memos.index', ['service_type' => SdmType::Ticketing->value, 'serial_number' => 'OLDER-MATCH']))
            ->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->isEmpty())
            ->assertSee('No SDM found in this list');
    }

    #[TestWith([['submitted_date_from' => 'invalid'], 'submitted_date_from'])]
    #[TestWith([['submitted_date_from' => '2026-12-02', 'submitted_date_to' => '2026-12-01'], 'submitted_date_to'])]
    #[TestWith([['submitted_to' => ['invalid']], 'submitted_to'])]
    #[TestWith([['status' => 'invalid'], 'status'])]
    public function test_invalid_filter_values_are_rejected(array $filters, string $field): void
    {
        $this->actingAs($this->controller())->get(route('sdm-memos.index', $filters))->assertSessionHasErrors($field);
    }

    private function controller(): User
    {
        $user = User::factory()->create();
        $user->assignRole(UserRole::Station->value);

        return $user;
    }

    private function memo(User $controller, string $serial, int $version = 1): ServiceDeficiencyMemo
    {
        $line = Line::query()->firstOrCreate(['code' => 'RED'], ['name' => 'Red', 'is_active' => true]);
        $station = Station::query()->firstOrCreate(['code' => 'R1'], ['name' => 'Red Station', 'line_id' => $line->id, 'is_active' => true]);

        return ServiceDeficiencyMemo::query()->create([
            'created_by' => $controller->id, 'serial_number' => $serial, 'service_type' => SdmType::Cfs,
            'line_code' => 'RED', 'station_id' => $station->id, 'station_name' => $station->name,
            'status' => MemoStatus::Submitted, 'workflow_version' => $version,
            'incident_date' => '2026-01-01', 'submitted_at' => '2026-12-01 23:59:59',
        ]);
    }

    private function recipient(ServiceDeficiencyMemo $memo, string $name, string $number, int $sequence = 1): void
    {
        $attributes = ['sequence' => $sequence, 'assigned_name' => $name, 'assigned_employee_number' => $number, 'decision' => 'pending'];
        if ($memo->workflow_version === 1) {
            $memo->approvals()->create([...$attributes, 'role' => WorkflowStage::StationManager]);
        } else {
            $memo->workflowSteps()->create([...$attributes, 'round' => 1, 'role' => UserRole::StationManager->value, 'stage' => WorkflowStepType::StationManager]);
        }
    }
}
