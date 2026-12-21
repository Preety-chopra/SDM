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

class LineManagerLoginSummaryTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_login_shows_only_reverted_sdms_awaiting_the_line_managers_action(int $version): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->freezeTime();
        $manager = User::factory()->create()->assignRole(UserRole::AssistantManager);
        $otherManager = User::factory()->create()->assignRole(UserRole::AssistantManager);
        $station = Station::query()->create(['code' => 'LM-SUMMARY', 'name' => 'Line Summary', 'is_active' => true]);
        $this->memo($manager, $station, $version);
        $reverted = $this->memo($manager, $station, $version, reverted: true);
        $reverted->update(['is_urgent' => true]);
        $this->memo($otherManager, $station, $version, reverted: true);
        $processed = $this->memo($manager, $station, $version, reverted: true);
        $processed->update(['status' => MemoStatus::Closed, 'current_workflow_step_id' => null]);

        $this->post(route('login'), ['username' => $manager->name, 'password' => 'password'])
            ->assertRedirect(route('dashboard', absolute: false))
            ->assertSessionHas('pending_sdm_summary', ['total' => 2, 'urgent' => 1, 'reverted' => 1]);

        $dashboard = $this->get(route('dashboard'))->assertOk();
        preg_match('/<section[^>]*aria-labelledby="pending-sdm-title".*?<\/section>/s', $dashboard->getContent(), $modal);
        $this->assertNotEmpty($modal);
        foreach (['Pending SDMs' => 2, 'Urgent SDMs' => 1, 'Reverted SDMs' => 1] as $label => $count) {
            $this->assertMatchesRegularExpression('/'.$label.'<\/dt>\s*<dd[^>]*>'.$count.'<\/dd>/', $modal[0]);
        }
        $url = route('sdm-memos.index', ['category' => 'reverted']);
        $this->assertStringContainsString('href="'.$url.'"', $modal[0]);
        $this->get($url)->assertOk()->assertSee($reverted->serial_number);
        $this->get(route('dashboard'))->assertOk()->assertDontSee('Pending SDMs awaiting your action');
    }

    public function test_login_shows_a_zero_reverted_count_when_no_sdms_are_pending(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $manager = User::factory()->create()->assignRole(UserRole::AssistantManager);

        $this->post(route('login'), ['username' => $manager->name, 'password' => 'password'])
            ->assertRedirect()
            ->assertSessionHas('pending_sdm_summary.reverted', 0);

        $dashboard = $this->get(route('dashboard'))->assertOk();
        $this->assertMatchesRegularExpression('/Reverted SDMs<\/dt>\s*<dd[^>]*>0<\/dd>/', $dashboard->getContent());
    }

    private function memo(User $manager, Station $station, int $version, bool $reverted = false): ServiceDeficiencyMemo
    {
        $memo = ServiceDeficiencyMemo::factory()->create([
            'station_id' => $station->id, 'station_name' => $station->name,
            'created_by' => $manager->id, 'serial_number' => fake()->unique()->bothify('LM-POPUP-#####'),
            'workflow_version' => $version, 'status' => MemoStatus::UnderReview,
            'current_stage' => WorkflowStage::LineManager, 'submitted_at' => now()->subYear(),
        ]);
        $assignment = ['assigned_to' => $manager->id, 'assigned_name' => $manager->name, 'decision' => 'pending'];
        if ($version === 1) {
            $memo->approvals()->create($assignment + ['role' => WorkflowStage::LineManager->value, 'sequence' => 1]);
            if ($reverted) {
                $memo->auditLogs()->create([
                    'event' => 'memo.workflow.return',
                    'after_values' => ['stage' => WorkflowStage::OperationsManager->value, 'returned_to' => $manager->id],
                ]);
            }
        } else {
            if ($reverted) {
                $memo->workflowSteps()->create([
                    'round' => 1, 'sequence' => 1, 'stage' => WorkflowStepType::AmCmcToScrutiny,
                    'role' => UserRole::ManagerOperations->value, 'assigned_name' => 'AM CMC',
                    'decision' => 'returned', 'acted_at' => now(),
                ]);
            }
            $step = $memo->workflowSteps()->create($assignment + [
                'round' => $reverted ? 2 : 1, 'sequence' => $reverted ? 2 : 1,
                'stage' => WorkflowStepType::LineReview, 'role' => UserRole::AssistantManager->value,
            ]);
            $memo->update(['current_workflow_step_id' => $step->id]);
        }

        return $memo;
    }
}
