<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Enums\WorkflowStepType;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CmcWorkflowRedirectTest extends TestCase
{
    use RefreshDatabase;

    #[DataProvider('completedActions')]
    public function test_completed_cmc_actions_return_to_the_relevant_table(
        WorkflowStepType $stage,
        string $action,
        string $category,
    ): void {
        $this->seed(RolesAndPermissionsSeeder::class);
        $users = [];
        foreach (WorkflowStepType::generalRoute() as $stepType) {
            $role = $stepType->role();
            $users[$role->value] ??= User::factory()->create()->assignRole($role->value);
        }
        $creator = User::factory()->create()->assignRole(UserRole::Station->value);
        $memo = ServiceDeficiencyMemo::factory()->create([
            'created_by' => $creator->id,
            'serial_number' => 'CMC-REDIRECT',
            'service_type' => SdmType::Cfs,
            'status' => MemoStatus::UnderReview,
            'cmc_staff_id' => $users[UserRole::CmcStaff->value]->id,
        ]);
        $current = null;
        foreach (WorkflowStepType::generalRoute() as $sequence => $stepType) {
            $assignee = $users[$stepType->role()->value];
            $step = $memo->workflowSteps()->create([
                'round' => 1, 'sequence' => $sequence + 1, 'stage' => $stepType,
                'role' => $stepType->role()->value, 'assigned_to' => $assignee->id,
                'assigned_name' => $assignee->name,
                'assigned_employee_number' => $assignee->employee_number,
                'decision' => $current === null && $stepType !== $stage ? 'forwarded' : 'pending',
                'acted_by' => $current === null && $stepType !== $stage ? $assignee->id : null,
            ]);
            if ($stepType === $stage) {
                $current = $step;
            }
        }
        $memo->update(['current_workflow_step_id' => $current->id]);
        $memo->assessments()->create([
            'round' => 1, 'version' => 1, 'source_stage' => WorkflowStepType::CmcAssessment,
            'proposed_by' => $users[UserRole::CmcStaff->value]->id,
            'proposed_total' => 100, 'status' => 'proposed',
        ]);
        $actor = $users[$stage->role()->value];

        $response = $this->actingAs($actor)->from(route('sdm-memos.show', $memo))
            ->post(route('sdm-memos.workflow.store', $memo), [
                'action' => $action, 'remarks' => 'Review completed.',
            ]);

        $response->assertSessionHasNoErrors()
            ->assertRedirectToRoute('sdm-memos.index', ['category' => $category])
            ->assertSessionHas('status');
        $this->assertNotSame('pending', $current->fresh()->decision);
        $this->assertDatabaseHas('audit_logs', [
            'auditable_id' => $memo->id, 'actor_id' => $actor->id,
            'event' => 'memo.workflow.'.(str_starts_with($action, 'return') ? 'return' : $action),
        ]);
        $this->get($response->headers->get('Location'))->assertOk()
            ->assertViewHas('category', $category)
            ->assertSee('SDM action successful');
    }

    public static function completedActions(): array
    {
        return [
            'AM initial forward' => [WorkflowStepType::AmCmcToScrutiny, 'forward', 'received_from_lines'],
            'AM initial revert' => [WorkflowStepType::AmCmcToScrutiny, 'return_to_line', 'received_from_lines'],
            'AM final forward' => [WorkflowStepType::AmCmcToDgm, 'forward', 'processed_by_cmc'],
            'AM final revert to SM' => [WorkflowStepType::AmCmcToDgm, 'return', 'processed_by_cmc'],
            'AM final revert to line' => [WorkflowStepType::AmCmcToDgm, 'return_to_line', 'processed_by_cmc'],
            'SM verification forward' => [WorkflowStepType::CmcVerification, 'forward', 'processed_by_cmc_staff'],
            'SM verification revert to staff' => [WorkflowStepType::CmcVerification, 'return', 'processed_by_cmc_staff'],
            'SM verification revert to AM' => [WorkflowStepType::CmcVerification, 'return_to_cmc_manager', 'processed_by_cmc_staff'],
            'SM assignment revert to AM' => [WorkflowStepType::CmcAssignment, 'return_to_cmc_manager', 'pending_cmc_staff_assignment'],
            'DGM approval' => [WorkflowStepType::DgmApproval, 'approve', 'pending'],
            'DGM revert' => [WorkflowStepType::DgmApproval, 'return', 'pending'],
            'DGM cancellation' => [WorkflowStepType::DgmApproval, 'cancel', 'pending'],
        ];
    }
}
