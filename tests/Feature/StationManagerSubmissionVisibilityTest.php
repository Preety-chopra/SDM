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

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_station_manager_can_reach_every_assigned_submission_across_pages(int $workflowVersion): void
    {
        [$manager, $memos] = $this->submissions($workflowVersion);

        $seen = collect();
        foreach ([1, 2] as $page) {
            $response = $this->actingAs($manager)
                ->get(route('sdm-memos.index', ['page' => $page, 'per_page' => 10]));

            $response->assertOk()
                ->assertDontSeeText('OTHER-MANAGER-SDM')
                ->assertSee('name="per_page"', false)
                ->assertSee('data-server-paginated', false);
            $rows = $response->viewData('memos');
            $this->assertCount(10, $rows);
            $this->assertSame(20, $rows->total());
            $this->assertSame($page, $rows->currentPage());
            $this->assertTrue($rows->hasPages());
            $seen = $seen->merge($rows->pluck('id'));
        }
        $this->assertSame($memos->pluck('id')->sort()->values()->all(), $seen->sort()->values()->all());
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

    #[TestWith([SdmType::Ticketing, 10, 20, true])]
    #[TestWith([SdmType::Cfs, 0, 0, false, 1])]
    public function test_station_manager_list_keeps_service_filters_while_paginating(SdmType $serviceType, int $expectedCount, int $expectedTotal, bool $hasPages, int $page = 2): void
    {
        [$manager] = $this->submissions(2);

        $response = $this->actingAs($manager)
            ->get(route('sdm-memos.index', ['service_type' => $serviceType->value, 'page' => $page, 'per_page' => 10]));

        $response->assertOk()->assertDontSeeText('OTHER-MANAGER-SDM');
        $this->assertCount($expectedCount, $response->viewData('memos'));
        $this->assertSame($expectedTotal, $response->viewData('memos')->total());
        $this->assertSame($hasPages, $response->viewData('memos')->hasPages());
        $this->assertStringContainsString('service_type='.$serviceType->value, $response->viewData('memos')->url(1));
        $this->assertStringContainsString('per_page=10', $response->viewData('memos')->url(1));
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
