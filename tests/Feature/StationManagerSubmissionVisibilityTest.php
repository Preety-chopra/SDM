<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class StationManagerSubmissionVisibilityTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith([1, 1])]
    #[TestWith([1, 2])]
    #[TestWith([2, 1])]
    #[TestWith([2, 2])]
    public function test_station_manager_list_shows_every_assigned_submission_without_a_page_limit(int $workflowVersion, int $page): void
    {
        [$manager, $memos] = $this->submissions($workflowVersion);

        $response = $this->actingAs($manager)
            ->get(route('sdm-memos.index', ['page' => $page]));

        $response->assertOk()
            ->assertDontSeeText('OTHER-MANAGER-SDM')
            ->assertDontSee('name="per_page"', false)
            ->assertSee('data-table-pagination-ignore', false);
        $this->assertCount(20, $response->viewData('memos'));
        $this->assertSame(20, $response->viewData('memos')->total());
        $this->assertFalse($response->viewData('memos')->hasPages());
        foreach ($memos as $memo) {
            $response->assertSeeText($memo->serial_number);
        }
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_station_manager_dashboard_includes_every_assigned_submission(int $workflowVersion): void
    {
        [$manager] = $this->submissions($workflowVersion);

        $response = $this->actingAs($manager)->get(route('dashboard'));

        $response->assertOk();
        $dashboard = $response->viewData('stationManagerDashboard');
        $this->assertSame(20, $dashboard['total_submitted']);
        $this->assertCount(20, $dashboard['recent_sdms']);
        $this->assertFalse($dashboard['recent_sdms']->contains('serial_number', 'OTHER-MANAGER-SDM'));
    }

    #[TestWith([SdmType::Ticketing, 20])]
    #[TestWith([SdmType::Cfs, 0])]
    public function test_station_manager_list_keeps_service_filters_without_a_page_limit(SdmType $serviceType, int $expectedCount): void
    {
        [$manager] = $this->submissions(2);

        $response = $this->actingAs($manager)
            ->get(route('sdm-memos.index', ['service_type' => $serviceType->value, 'page' => 2, 'per_page' => 10]));

        $response->assertOk()->assertDontSeeText('OTHER-MANAGER-SDM');
        $this->assertCount($expectedCount, $response->viewData('memos'));
        $this->assertFalse($response->viewData('memos')->hasPages());
    }

    /** @return array{User, Collection<int, ServiceDeficiencyMemo>} */
    private function submissions(int $workflowVersion): array
    {
        $this->freezeTime();
        $this->seed(RolesAndPermissionsSeeder::class);
        $station = Station::query()->create(['code' => 'SM-ALL', 'name' => 'SM submissions station', 'is_active' => true]);
        $manager = User::factory()->create(['station_id' => $station->id]);
        $manager->assignRole(UserRole::StationManager->value);
        $otherManager = User::factory()->create(['station_id' => $station->id]);
        $otherManager->assignRole(UserRole::StationManager->value);
        $creator = User::factory()->create(['station_id' => $station->id]);
        $creator->assignRole(UserRole::Station->value);
        $memos = ServiceDeficiencyMemo::factory()->count(21)
            ->sequence(fn ($sequence): array => ['serial_number' => $sequence->index === 20 ? 'OTHER-MANAGER-SDM' : 'ASSIGNED-SDM-'.($sequence->index + 1)])
            ->create([
                'station_id' => $station->id,
                'station_name' => $station->name,
                'created_by' => $creator->id,
                'workflow_version' => $workflowVersion,
                'status' => $workflowVersion === 1 ? MemoStatus::Submitted : MemoStatus::AwaitingStationManager,
                'current_stage' => WorkflowStage::StationManager,
            ]);

        foreach ($memos as $index => $memo) {
            $assignee = $index === 20 ? $otherManager : $manager;
            $assignment = [
                'sequence' => 1,
                'assigned_to' => $assignee->id,
                'assigned_name' => $assignee->name,
                'assigned_employee_number' => $assignee->employee_number,
                'decision' => 'pending',
            ];
            if ($workflowVersion === 1) {
                $memo->approvals()->create([...$assignment, 'role' => WorkflowStage::StationManager->value]);
            } else {
                $step = $memo->workflowSteps()->create([
                    ...$assignment, 'round' => 1,
                    'role' => UserRole::StationManager->value, 'stage' => WorkflowStepType::StationManager->value,
                ]);
                $memo->update(['current_workflow_step_id' => $step->id]);
            }
        }

        return [$manager, $memos->take(20)];
    }
}
