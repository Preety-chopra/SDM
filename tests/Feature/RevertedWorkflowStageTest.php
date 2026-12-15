<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Models\AuditLog;
use App\Models\Contractor;
use App\Models\ServiceContract;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class RevertedWorkflowStageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    #[TestWith([WorkflowStepType::StationManager, 'Station Manager (Line) – Review (Reverted)'])]
    #[TestWith([WorkflowStepType::LineReview, 'AM/Manager (Line) – Review (Reverted)'])]
    #[TestWith([WorkflowStepType::AmCmcToScrutiny, 'AM/Manager CMC – Initial Review (Reverted)'])]
    #[TestWith([WorkflowStepType::CmcAssignment, 'SM CMC – Review (Reverted)'])]
    #[TestWith([WorkflowStepType::CmcAssessment, 'CMC Staff – Review and Assessment (Reverted)'])]
    #[TestWith([WorkflowStepType::CmcVerification, 'SM CMC – Assessment Verification (Reverted)'])]
    #[TestWith([WorkflowStepType::AmCmcToDgm, 'AM/Manager CMC – Final Review (Reverted)'])]
    public function test_pending_reverted_sdms_show_the_receiving_stage_in_details_and_lists(WorkflowStepType $stage, string $label): void
    {
        [$memo, $viewer] = $this->revertedMemo($stage);

        $this->actingAs($viewer)->get(route('sdm-memos.show', $memo))
            ->assertOk()->assertSee($label)
            ->assertSee('Reverted by:')->assertSee('Reviewer <CMC>')
            ->assertSee('Reason for reversion:')->assertSee('Check <incident evidence>.')
            ->assertDontSee('Reviewer <CMC>', false)->assertDontSee('Check <incident evidence>.', false);
        $this->get(route('sdm-memos.index'))
            ->assertOk()->assertSee($label)->assertSee('Reverted by:')
            ->assertSee('Reviewer <CMC>')->assertSee('Reason for reversion:');
    }

    public function test_forwarding_a_corrected_sdm_clears_the_reverted_label_and_active_return_details(): void
    {
        [$memo, $viewer] = $this->revertedMemo(WorkflowStepType::CmcAssessment);
        $memo->currentWorkflowStep->update(['decision' => 'forwarded', 'acted_at' => now()]);
        $next = $memo->workflowSteps()->create([
            'round' => 2, 'sequence' => 3, 'stage' => WorkflowStepType::CmcVerification,
            'role' => UserRole::CmcTeamLead->value, 'decision' => 'pending',
            'assigned_to' => $viewer->id, 'assigned_name' => $viewer->name,
        ]);
        $memo->update(['current_workflow_step_id' => $next->id]);

        $this->actingAs($viewer)->get(route('sdm-memos.show', $memo))
            ->assertOk()->assertDontSee('(Reverted)')
            ->assertDontSee('Reverted by:')->assertDontSee('Reason for reversion:');
        $this->get(route('sdm-memos.index'))->assertOk()->assertDontSee('(Reverted)')
            ->assertDontSee('Reverted by:')->assertDontSee('Reason for reversion:');
    }

    #[TestWith([MemoStatus::Closed])]
    #[TestWith([MemoStatus::Cancelled])]
    public function test_finalized_sdms_do_not_show_an_active_reverted_stage(MemoStatus $status): void
    {
        [$memo, $viewer] = $this->revertedMemo(WorkflowStepType::CmcAssessment);
        $memo->update(['status' => $status, 'current_workflow_step_id' => null]);

        $this->actingAs($viewer)->get(route('sdm-memos.index'))
            ->assertOk()->assertDontSee('(Reverted)')
            ->assertDontSee('Reverted by:')->assertDontSee('Reason for reversion:');
    }

    #[TestWith([WorkflowStage::StationManager, WorkflowStage::LineManager, 'Station Manager (Line) – Review (Reverted)'])]
    #[TestWith([WorkflowStage::LineManager, WorkflowStage::OperationsManager, 'AM/Manager (Line) – Review (Reverted)'])]
    public function test_legacy_returns_show_the_receiving_stage_and_return_details(WorkflowStage $stage, WorkflowStage $senderStage, string $label): void
    {
        $viewer = User::factory()->create();
        $viewer->assignRole(UserRole::Administrator->value);
        $memo = ServiceDeficiencyMemo::factory()->create([
            'workflow_version' => 1, 'current_stage' => $stage,
            'status' => MemoStatus::Submitted, 'serial_number' => 'LEGACY-REVERT',
            'created_by' => $viewer->id,
        ]);
        $memo->approvals()->create([
            'role' => $stage, 'sequence' => 1, 'decision' => 'pending',
            'assigned_to' => $viewer->id, 'assigned_name' => $viewer->name,
        ]);
        AuditLog::query()->create([
            'auditable_type' => $memo->getMorphClass(), 'auditable_id' => $memo->id,
            'event' => 'memo.workflow.return', 'actor_id' => $viewer->id,
            'after_values' => ['stage' => $senderStage->value, 'remarks' => 'Correct the incident details.'],
        ]);

        $this->actingAs($viewer)->get(route('sdm-memos.show', $memo))
            ->assertOk()->assertSee($label)->assertSee('Reverted by:')
            ->assertSee('Reason for reversion:')->assertSee('Correct the incident details.');
        $this->get(route('sdm-memos.index'))->assertOk()->assertSee($label);
    }

    /** @return array{ServiceDeficiencyMemo, User} */
    private function revertedMemo(WorkflowStepType $stage): array
    {
        $viewer = User::factory()->create();
        $viewer->assignRole(UserRole::Administrator->value);
        $memo = ServiceDeficiencyMemo::factory()->create([
            'status' => MemoStatus::UnderReview, 'serial_number' => 'REVERTED-STAGE',
            'created_by' => $viewer->id,
        ]);
        $contract = ServiceContract::query()->create([
            'contract_group' => str()->ulid()->toString(),
            'contractor_id' => Contractor::factory()->create()->id,
            'service_type' => $memo->service_type,
            'contract_number' => 'REVERTED-STAGE-CONTRACT', 'title' => 'Reverted stage contract',
            'effective_from' => '2026-01-01', 'effective_to' => '2026-12-31',
        ]);
        $memo->update(['service_contract_id' => $contract->id]);
        $memo->workflowSteps()->create([
            'round' => 1, 'sequence' => 1, 'stage' => WorkflowStepType::AmCmcToDgm,
            'role' => UserRole::ManagerOperations->value, 'decision' => 'returned',
            'assigned_to' => $viewer->id, 'assigned_name' => 'Reviewer <CMC>',
            'actor_name' => 'Reviewer <CMC>', 'acted_by' => $viewer->id,
            'remarks' => 'Check <incident evidence>.', 'acted_at' => now(),
        ]);
        $current = $memo->workflowSteps()->create([
            'round' => 2, 'sequence' => 2, 'stage' => $stage,
            'role' => $stage->role()->value, 'decision' => 'pending',
            'assigned_to' => $viewer->id, 'assigned_name' => $viewer->name,
        ]);
        $memo->update(['current_workflow_step_id' => $current->id]);

        return [$memo, $viewer];
    }
}
