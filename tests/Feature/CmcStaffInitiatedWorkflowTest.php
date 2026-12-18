<?php

namespace Tests\Feature;

use App\Enums\CmcTeamLeadMemoCategory;
use App\Enums\DeficiencyType;
use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Enums\WorkflowStepType;
use App\Models\Contractor;
use App\Models\Line;
use App\Models\ServiceContract;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CmcStaffInitiatedWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_cmc_submission_has_no_station_forwarding_field_and_goes_directly_to_sm_cmc(): void
    {
        $context = $this->context();
        $context['sm']->update(['employee_number' => '000321']);
        $this->actingAs($context['staff'])->get(route('sdm-memos.create'))->assertOk()
            ->assertSee(json_encode(['label' => 'Forward to', 'value' => $context['sm']->name.' · 000321']))
            ->assertDontSee('Forwarding on submission')->assertDontSee('name="station_manager_employee_number"', false);

        $memo = $this->submit($context);

        $this->assertSame(2, $memo->workflow_version);
        $this->assertSame(MemoStatus::CmcScrutiny, $memo->status);
        $this->assertSame($context['staff']->id, $memo->cmc_staff_id);
        $this->assertSame(WorkflowStepType::CmcVerification, $memo->currentWorkflowStep->stage);
        $this->assertSame($context['sm']->id, $memo->currentWorkflowStep->assigned_to);
        $this->assertSame(['cmc_assessment', 'cmc_verification', 'am_cmc_to_dgm', 'dgm_cmc_approval'],
            $memo->workflowSteps->pluck('stage')->map->value->all());
        $this->assertDatabaseHas('audit_logs', ['event' => 'memo.submitted', 'actor_id' => $context['staff']->id, 'auditable_id' => $memo->id]);
        $this->actingAs($context['sm'])->get(route('sdm-memos.index', ['category' => CmcTeamLeadMemoCategory::ProcessedByStaff->value]))
            ->assertOk()->assertSee($memo->serial_number)->assertDontSee('Revert to AM/Manager CMC');
    }

    public function test_sm_cmc_can_return_to_the_creator_for_correction_and_re_submission(): void
    {
        $context = $this->context();
        $memo = $this->submit($context);
        $this->actingAs($context['sm'])->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertSee('Revert to CMC Staff')->assertSee('Forward to AM/Manager CMC')
            ->assertSee('name="proposed_total"', false)->assertSee('name="negative_points"', false)
            ->assertSee('name="staff_action"', false)
            ->assertDontSee('Revert to AM/Manager CMC');
        $this->post(route('sdm-memos.workflow.store', $memo), ['action' => 'return'])
            ->assertSessionHasErrors('remarks');
        $this->post(route('sdm-memos.workflow.store', $memo), ['action' => 'return', 'remarks' => 'Correct the staff details.'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $memo->refresh();
        $this->assertSame(WorkflowStepType::CmcAssessment, $memo->currentWorkflowStep->stage);
        $this->assertSame($context['staff']->id, $memo->currentWorkflowStep->assigned_to);
        $this->actingAs($context['staff'])->get(route('sdm-memos.edit', $memo))->assertOk();
        $this->post(route('sdm-memos.workflow.store', $memo), ['action' => 'return_to_cmc_sm', 'remarks' => 'Skip correction.'])->assertForbidden();
        $this->post(route('sdm-memos.update', $memo), [...$this->data($context), 'staff_name' => 'Corrected Staff'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->post(route('sdm-memos.workflow.store', $memo), $this->assessment($context))
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('Corrected Staff', $memo->fresh()->staff_name);
        $this->assertSame($context['sm']->id, $memo->fresh()->currentWorkflowStep->assigned_to);
        $this->assertDatabaseHas('audit_logs', ['event' => 'memo.workflow.return', 'actor_id' => $context['sm']->id, 'auditable_id' => $memo->id]);
        $this->get(route('sdm-memos.edit', $memo))->assertForbidden();
    }

    public function test_sm_and_manager_forward_and_manager_can_revert_to_sm_without_line_routing(): void
    {
        $context = $this->context();
        $memo = $this->submit($context);
        $this->forwardSm($context, $memo);
        $this->assertSame($context['manager']->id, $memo->fresh()->currentWorkflowStep->assigned_to);
        $this->actingAs($context['manager'])->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertSee('Forward to Dy. HOD/CMC')->assertSee('Revert to SM/CMC')
            ->assertDontSee('Revert to AM/Manager (Line)');
        $this->post(route('sdm-memos.workflow.store', $memo), ['action' => 'return_to_line', 'remarks' => 'No line route.'])->assertForbidden();
        $this->post(route('sdm-memos.workflow.store', $memo), ['action' => 'return', 'remarks' => 'Review the proposal.'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame($context['sm']->id, $memo->fresh()->currentWorkflowStep->assigned_to);
        $this->forwardSm($context, $memo);
        $this->actingAs($context['manager'])->post(route('sdm-memos.workflow.store', $memo), ['action' => 'forward'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(WorkflowStepType::DgmApproval, $memo->fresh()->currentWorkflowStep->stage);
        $this->assertSame($context['dgm']->id, $memo->fresh()->currentWorkflowStep->assigned_to);
        $this->assertDatabaseHas('audit_logs', ['event' => 'memo.workflow.forward', 'actor_id' => $context['sm']->id, 'auditable_id' => $memo->id]);
        $this->assertDatabaseHas('audit_logs', ['event' => 'memo.workflow.return', 'actor_id' => $context['manager']->id, 'auditable_id' => $memo->id]);
    }

    public function test_sm_cmc_bulk_forward_uses_the_contractual_assessment_for_cmc_created_memos(): void
    {
        $context = $this->context();
        $memo = $this->submit($context);

        $this->actingAs($context['sm'])->post(route('sdm-memos.bulk-cmc-action'), [
            'category' => CmcTeamLeadMemoCategory::ProcessedByStaff->value,
            'action' => 'forward', 'memo_ids' => [$memo->id],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame($context['manager']->id, $memo->fresh()->currentWorkflowStep->assigned_to);
        $this->assertDatabaseHas('memo_assessments', ['memo_id' => $memo->id, 'proposed_by' => $context['sm']->id]);
    }

    #[TestWith(['approve'])]
    #[TestWith(['return'])]
    #[TestWith(['cancel'])]
    public function test_dgm_retains_the_standard_approval_return_and_cancellation_actions(string $action): void
    {
        $context = $this->context();
        $memo = $this->submit($context);
        $this->forwardSm($context, $memo);
        $this->actingAs($context['manager'])->post(route('sdm-memos.workflow.store', $memo), ['action' => 'forward'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->actingAs($context['dgm'])->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertSee('Approve assessment')->assertSee('Revert to AM/Manager CMC')->assertSee('Cancel')
            ->assertDontSee('Return to CMC')->assertDontSee('Revert to CMC');

        $this->post(route('sdm-memos.workflow.store', $memo), ['action' => $action, 'remarks' => 'DGM decision.'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $memo->refresh();
        $this->assertSame(match ($action) {
            'approve' => MemoStatus::PendingPenaltyLetter,
            'cancel' => MemoStatus::Cancelled,
            'return' => MemoStatus::AmCmcReview,
        }, $memo->status);
        if ($action === 'approve') {
            $this->assertDatabaseHas('memo_assessments', ['memo_id' => $memo->id, 'proposed_by' => $context['sm']->id, 'status' => 'approved']);
        } elseif ($action === 'return') {
            $this->assertSame($context['manager']->id, $memo->currentWorkflowStep->assigned_to);
            $this->assertSame(WorkflowStepType::AmCmcToDgm, $memo->currentWorkflowStep->stage);
        }
        $this->assertDatabaseHas('audit_logs', ['event' => 'memo.workflow.'.$action, 'actor_id' => $context['dgm']->id, 'auditable_id' => $memo->id]);
    }

    public function test_other_users_cannot_skip_reviews_or_edit_a_submitted_cmc_memo(): void
    {
        $context = $this->context();
        $memo = $this->submit($context);
        foreach (['staff', 'manager', 'dgm'] as $role) {
            $this->actingAs($context[$role])->post(route('sdm-memos.workflow.store', $memo), ['action' => 'forward'])->assertForbidden();
            $this->get(route('sdm-memos.edit', $memo))->assertForbidden();
        }
        $otherSm = User::factory()->create();
        $otherSm->assignRole(UserRole::CmcTeamLead);
        $this->actingAs($otherSm)->post(route('sdm-memos.workflow.store', $memo), $this->assessment($context))->assertForbidden();
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_submission_requires_one_enabled_sm_cmc(bool $ambiguous): void
    {
        $context = $this->context();
        if ($ambiguous) {
            $other = User::factory()->create();
            $other->assignRole(UserRole::CmcTeamLead);
        } else {
            $context['sm']->update(['is_enabled' => false]);
        }

        $this->actingAs($context['staff'])->post(route('sdm-memos.store-and-submit'), $this->data($context))
            ->assertSessionHasErrors('workflow');

        $this->assertDatabaseMissing('service_deficiency_memos', ['workflow_version' => 2]);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.submitted']);
    }

    private function context(): array
    {
        $users = [];
        foreach (['staff' => UserRole::CmcStaff, 'sm' => UserRole::CmcTeamLead, 'manager' => UserRole::ManagerOperations, 'dgm' => UserRole::DeputyGeneralManager] as $key => $role) {
            $users[$key] = User::factory()->create();
            $users[$key]->assignRole($role);
        }
        $line = Line::query()->create(['code' => 'CMC', 'name' => 'CMC Line', 'is_active' => true]);
        $station = Station::query()->create(['code' => 'CMC-01', 'name' => 'CMC Station', 'line_id' => $line->id, 'is_active' => true]);
        $contract = ServiceContract::query()->create([
            'contract_group' => 'cmc-workflow', 'version' => 1, 'contractor_id' => Contractor::factory()->create()->id,
            'line_id' => $line->id, 'station_id' => $station->id, 'service_type' => SdmType::Cfs,
            'contract_number' => 'CMC-WORKFLOW', 'title' => 'CMC contract',
            'effective_from' => '2026-01-01', 'effective_to' => '2027-12-31', 'status' => 'published',
        ]);
        $contract->seedPenaltyClauses();

        return [...$users, 'station' => $station, 'contract' => $contract];
    }

    private function data(array $context): array
    {
        return [
            'service_type' => SdmType::Cfs->value, 'contractor_id' => $context['contract']->contractor_id,
            'line_code' => 'CMC', 'station_id' => $context['station']->id,
            'staff_name' => 'CMC Reported Staff', 'employee_number' => 'CMC-OUTSOURCED-01',
            'incident_date' => '2026-12-15', 'incident_time' => '10:30',
            'deficiencies' => [DeficiencyType::DressCode->value],
        ];
    }

    private function submit(array $context): ServiceDeficiencyMemo
    {
        $this->actingAs($context['staff'])->post(route('sdm-memos.store-and-submit'), $this->data($context))
            ->assertSessionHasNoErrors()->assertRedirect();

        return ServiceDeficiencyMemo::query()->sole();
    }

    private function assessment(array $context): array
    {
        return [
            'action' => 'forward',
            'items' => [['contract_penalty_clause_id' => $context['contract']->penaltyClauses()->firstOrFail()->id, 'proposed_amount' => 100]],
            'proposed_total' => 100, 'negative_points' => 1, 'staff_action' => 'warning',
        ];
    }

    private function forwardSm(array $context, ServiceDeficiencyMemo $memo): void
    {
        $this->actingAs($context['sm'])->post(route('sdm-memos.workflow.store', $memo), $this->assessment($context))
            ->assertSessionHasNoErrors()->assertRedirect();
    }
}
