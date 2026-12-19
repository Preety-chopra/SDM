<?php

namespace Tests\Feature\Auth;

use App\Enums\MemoStatus;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class StationManagerLoginSummaryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_sm_login_shows_scoped_pending_transferred_and_reverted_counts_once(int $version): void
    {
        $this->freezeTime();
        $manager = User::factory()->create()->assignRole(UserRole::StationManager);
        $other = User::factory()->create()->assignRole(UserRole::StationManager);
        $station = Station::query()->create(['code' => 'LOGIN-SUMMARY', 'name' => 'Login Summary', 'is_active' => true]);

        $this->memo($manager, $station, $version);
        $urgent = $this->memo($manager, $station, $version);
        $urgent->update(['is_urgent' => true]);
        $this->memo($manager, $station, $version, reverted: true);
        $this->memo($other, $station, $version, reverted: true);
        $transferred = $this->memo($other, $station, $version);
        // Multiple handovers of the same SDM must still count as one SDM.
        for ($index = 0; $index < 2; $index++) {
            $transferred->auditLogs()->create(['actor_id' => $manager->id, 'event' => 'memo.station_manager.handed_over']);
        }
        $urgent->auditLogs()->create(['actor_id' => $other->id, 'event' => 'memo.station_manager.handed_over']);
        $processed = $this->memo($manager, $station, $version, reverted: true);
        $processed->update(['status' => MemoStatus::Closed, 'current_workflow_step_id' => null]);

        $this->post(route('login'), [
            'username' => $manager->name, 'password' => 'password', 'station_id' => $station->id,
        ])->assertRedirect(route('dashboard', absolute: false))
            ->assertSessionHas('pending_sdm_summary.total', 3)
            ->assertSessionHas('pending_sdm_summary.transferred', 1)
            ->assertSessionHas('pending_sdm_summary.reverted', 1);

        $dashboard = $this->get(route('dashboard'))->assertOk()->assertSee('Your SDM summary');
        preg_match('/<section[^>]*aria-labelledby="pending-sdm-title".*?<\/section>/s', $dashboard->getContent(), $modal);
        $this->assertNotEmpty($modal);
        foreach (['Pending SDMs' => 3, 'Transferred SDMs' => 1, 'Reverted SDMs' => 1] as $label => $count) {
            $this->assertMatchesRegularExpression('/'.$label.'<\/dt>\s*<dd[^>]*>'.$count.'<\/dd>/', $modal[0]);
        }
        $this->assertStringNotContainsString('Urgent SDMs', $modal[0]);

        $this->get(route('dashboard'))->assertOk()->assertDontSee('Your SDM summary');
        foreach (['pending_action' => 3, 'transferred' => 1, 'reverted' => 1] as $category => $count) {
            $url = route('sdm-memos.index', ['category' => $category]);
            $this->assertStringContainsString('href="'.$url.'"', $modal[0]);
            $this->get($url)->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->total() === $count);
        }
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $manager->id, 'event' => 'auth.login']);
    }

    public function test_sm_login_shows_all_three_zero_counts(): void
    {
        $manager = User::factory()->create()->assignRole(UserRole::StationManager);
        $station = Station::query()->create(['code' => 'EMPTY-SUMMARY', 'name' => 'Empty Summary', 'is_active' => true]);
        $this->post(route('login'), [
            'username' => $manager->name, 'password' => 'password', 'station_id' => $station->id,
        ])->assertRedirect();

        $dashboard = $this->get(route('dashboard'))->assertOk();
        foreach (['Pending SDMs', 'Transferred SDMs', 'Reverted SDMs'] as $label) {
            $this->assertMatchesRegularExpression('/'.$label.'<\/dt>\s*<dd[^>]*>0<\/dd>/', $dashboard->getContent());
        }
    }

    private function memo(User $manager, Station $station, int $version, bool $reverted = false): ServiceDeficiencyMemo
    {
        $memo = ServiceDeficiencyMemo::factory()->create([
            'station_id' => $station->id, 'station_name' => $station->name,
            'created_by' => $manager->id, 'serial_number' => fake()->unique()->bothify('POPUP-#####'),
            'workflow_version' => $version, 'status' => MemoStatus::UnderReview,
            'current_stage' => WorkflowStage::StationManager, 'submitted_at' => now()->subYear(),
        ]);
        $assignment = ['assigned_to' => $manager->id, 'assigned_name' => $manager->name, 'decision' => 'pending'];
        if ($version === 1) {
            $memo->approvals()->create($assignment + ['role' => WorkflowStage::StationManager->value, 'sequence' => 1]);
            if ($reverted) {
                $memo->auditLogs()->create(['event' => 'memo.workflow.return', 'after_values' => ['stage' => WorkflowStage::LineManager->value]]);
            }
        } else {
            if ($reverted) {
                $memo->workflowSteps()->create([
                    'round' => 1, 'sequence' => 1, 'stage' => WorkflowStepType::LineReview,
                    'role' => UserRole::AssistantManager->value, 'assigned_name' => 'AM Line',
                    'decision' => 'returned', 'acted_at' => now(),
                ]);
            }
            $step = $memo->workflowSteps()->create($assignment + [
                'round' => $reverted ? 2 : 1, 'sequence' => $reverted ? 2 : 1,
                'stage' => WorkflowStepType::StationManager, 'role' => UserRole::StationManager->value,
            ]);
            $memo->update(['current_workflow_step_id' => $step->id]);
        }

        return $memo;
    }
}
