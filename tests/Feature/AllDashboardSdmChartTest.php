<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Enums\WorkflowStepType;
use App\Models\Line;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AllDashboardSdmChartTest extends TestCase
{
    use RefreshDatabase;

    public static function roles(): array
    {
        return array_map(fn (UserRole $role): array => [$role], UserRole::cases());
    }

    #[DataProvider('roles')]
    public function test_dashboard_chart_visibility_and_counts_follow_the_users_role(UserRole $role): void
    {
        Carbon::setTestNow('2026-12-10 12:00:00');
        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create();
        $user->assignRole($role);
        if ($role === UserRole::Station) {
            $this->actingAs($user)->get(route('dashboard'))->assertForbidden();

            return;
        }
        if (in_array($role, [UserRole::Aft, UserRole::DgmAft], true)) {
            $this->actingAs($user)->get(route('dashboard'))->assertOk()
                ->assertDontSee('data-assigned-sdm-chart', false)
                ->assertDontSee('aria-label="SDM chart filters"', false);

            return;
        }
        $other = User::factory()->create();
        $line = Line::query()->create(['code' => '1', 'name' => 'Line 1', 'is_active' => true]);
        $station = Station::query()->create(['code' => 'ONE', 'name' => 'First station', 'line_id' => $line->id, 'is_active' => true, 'sequence_no' => 1]);
        $stage = match ($role) {
            UserRole::StationManager => WorkflowStepType::StationManager,
            UserRole::AssistantManager => WorkflowStepType::LineReview,
            UserRole::ManagerOperations => WorkflowStepType::AmCmcToScrutiny,
            UserRole::CmcStaff => WorkflowStepType::CmcAssessment,
            UserRole::DeputyGeneralManager => WorkflowStepType::DgmApproval,
            UserRole::DgmAft => WorkflowStepType::DgmAftReview,
            default => WorkflowStepType::CmcAssignment,
        };
        foreach ([[$user, 'OWN', SdmType::Cfs], [$other, 'OTHER', SdmType::Ticketing]] as [$actor, $serial, $type]) {
            $memo = ServiceDeficiencyMemo::query()->create([
                'serial_number' => $serial, 'service_type' => $type->value,
                'station_id' => $station->id, 'station_name' => $station->name,
                'created_by' => $actor->id, 'status' => MemoStatus::AwaitingStationManager,
                'workflow_version' => 2, 'submitted_at' => now(),
            ]);
            $step = $memo->workflowSteps()->create([
                'round' => 1, 'sequence' => 1, 'stage' => $stage,
                'role' => $stage->role(), 'assigned_to' => $actor->id, 'assigned_name' => $actor->name, 'decision' => 'pending',
            ]);
            $memo->update(['current_workflow_step_id' => $step->id]);
        }
        ServiceDeficiencyMemo::query()->create([
            'serial_number' => 'PRIVATE-DRAFT', 'service_type' => SdmType::Cfs,
            'station_id' => $station->id, 'created_by' => $other->id,
            'status' => MemoStatus::Draft, 'submitted_at' => now(),
        ]);

        $response = $this->actingAs($user)->get(route('dashboard'))->assertOk()
            ->assertSee('data-assigned-sdm-chart', false);
        $chart = $response->viewData('sdmChart');
        $this->assertSame('L-1', $chart['lines'][0]['label']);
        $this->assertSame('ONE', $chart['lines'][0]['stations'][0]['label']);
        $this->assertSame('First station', $chart['lines'][0]['stations'][0]['name']);
        $expected = match ($role) {
            UserRole::Administrator => [1, 1, 0, 0, 0],
            default => [1, 0, 0, 0, 0],
        };
        $this->assertSame($expected, $chart['lines'][0]['counts']);
        $this->assertSame($expected, $chart['lines'][0]['stations'][0]['counts']);

        foreach ([
            [['service_type' => SdmType::Cfs->value], $expected[0]],
            [['serial_number' => 'OWN'], $expected[0]],
            [['status' => $role === UserRole::StationManager ? 'pending_at_current_user' : MemoStatus::AwaitingStationManager->value], array_sum($expected)],
        ] as [$filter, $total]) {
            $response = $this->get(route('dashboard', $filter))->assertOk();
            $this->assertSame($total, array_sum($response->viewData('sdmChart')['lines'][0]['counts']));
        }
        $response = $this->get(route('dashboard', ['date_from' => '2026-11-01', 'date_to' => '2026-11-30']))->assertOk();
        $this->assertSame(0, array_sum($response->viewData('sdmChart')['lines'][0]['counts']));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }
}
