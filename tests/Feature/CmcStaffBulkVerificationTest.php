<?php

namespace Tests\Feature;

use App\Enums\DeficiencyType;
use App\Enums\MemoStatus;
use App\Enums\PenaltyCalculationType;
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
use Tests\TestCase;

class CmcStaffBulkVerificationTest extends TestCase
{
    use RefreshDatabase;

    private User $cmcSm;

    private User $cmcStaff;

    private Station $station;

    private ServiceContract $contract;

    private int $clauseId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->cmcSm = User::factory()->create();
        $this->cmcSm->assignRole(UserRole::CmcTeamLead->value);
        $this->cmcStaff = User::factory()->create();
        $this->cmcStaff->assignRole(UserRole::CmcStaff->value);
        $line = Line::query()->create(['code' => 'YL', 'name' => 'Yellow Line', 'is_active' => true]);
        $this->station = Station::query()->create([
            'code' => 'YL-01',
            'name' => 'Central Secretariat',
            'line_id' => $line->id,
            'is_active' => true,
        ]);
        $this->contract = ServiceContract::query()->create([
            'contract_group' => str()->ulid()->toString(),
            'contractor_id' => Contractor::factory()->create()->id,
            'service_type' => SdmType::Cfs->value,
            'contract_number' => 'CFA/BULK-VERIFY',
            'title' => 'Bulk verification contract',
            'effective_from' => '2026-01-01',
            'effective_to' => '2026-12-31',
        ]);
        $this->contract->seedPenaltyClauses();
        $this->clauseId = $this->contract->penaltyClauses()
            ->where('calculation_type', PenaltyCalculationType::Maximum->value)
            ->where('maximum_amount', '>=', 200)
            ->firstOrFail()->id;
    }

    public function test_cmc_staff_can_verify_selected_sdms_directly_from_the_pending_list(): void
    {
        $first = $this->pendingMemo('SDM-BULK-001');
        $second = $this->pendingMemo('SDM-BULK-002');
        $unselected = $this->pendingMemo('SDM-BULK-003');
        $this->existingAssessment($first);
        $this->existingAssessment($second, 200, 3, 'final_warning');
        $pendingUrl = route('sdm-memos.index', ['category' => 'pending']);

        $this->actingAs($this->cmcStaff)->get($pendingUrl)
            ->assertOk()
            ->assertSee('Verify and forward selected SDMs')
            ->assertSee('method="POST" action="'.route('sdm-memos.bulk-verify.store').'"', false)
            ->assertDontSee('Review selected SDMs')
            ->assertSee('Select '.$first->serial_number)
            ->assertSee('Select '.$second->serial_number);
        $this->get(route('sdm-memos.index', ['category' => 'pending_action']))
            ->assertOk()->assertSee('Verify and forward selected SDMs');

        $payload = ['memo_ids' => [$first->id, $second->id], 'category' => 'pending'];
        $this->post(route('sdm-memos.bulk-verify.store'), $payload)
            ->assertRedirect($pendingUrl)->assertSessionHasNoErrors()
            ->assertSessionHas('status', '2 SDMs verified and forwarded to CMC SM.');

        foreach ([$first, $second] as $memo) {
            $this->assertSame(WorkflowStepType::CmcVerification, $memo->fresh()->currentWorkflowStep->stage);
            $this->assertSame($this->cmcSm->id, $memo->fresh()->currentWorkflowStep->assigned_to);
            $this->assertSame($this->cmcStaff->id, $memo->auditLogs()->where('event', 'memo.workflow.forward')->sole()->actor_id);
            $this->assertSame($this->cmcStaff->id, $memo->auditLogs()->where('event', 'memo.assessment.created')->sole()->actor_id);
        }
        $this->assertSame('100.00', $first->latestAssessment()->sole()->proposed_total);
        $this->assertSame('200.00', $second->latestAssessment()->sole()->proposed_total);
        $this->assertSame('final_warning', $second->latestAssessment()->sole()->staff_action);
        $this->assertSame(WorkflowStepType::CmcAssessment, $unselected->fresh()->currentWorkflowStep->stage);

        $this->post(route('sdm-memos.bulk-verify.store'), $payload)->assertSessionHasErrors('memo_ids');
        $this->assertSame(2, $first->assessments()->count());
    }

    public function test_bulk_verification_rejects_other_assignees_and_unauthorised_users(): void
    {
        $own = $this->pendingMemo('SDM-BULK-OWN');
        $otherStaff = User::factory()->create();
        $otherStaff->assignRole(UserRole::CmcStaff->value);
        $other = $this->pendingMemo('SDM-BULK-OTHER', $otherStaff);
        $payload = ['memo_ids' => [$own->id, $other->id]];

        $this->actingAs($this->cmcSm)->post(route('sdm-memos.bulk-verify.store'), $payload)->assertForbidden();
        $this->actingAs($this->cmcStaff)->post(route('sdm-memos.bulk-verify.store'), $payload)
            ->assertSessionHasErrors('memo_ids');
        $this->assertSame(WorkflowStepType::CmcAssessment, $own->fresh()->currentWorkflowStep->stage);
        $this->assertDatabaseCount('memo_assessments', 0);
    }

    public function test_bulk_verification_rolls_back_the_batch_when_an_existing_proposal_is_invalid(): void
    {
        $first = $this->pendingMemo('SDM-BULK-ROLLBACK-1');
        $second = $this->pendingMemo('SDM-BULK-ROLLBACK-2');
        $this->existingAssessment($first);
        $this->existingAssessment($second, 100_000_000);

        $this->actingAs($this->cmcStaff)->post(route('sdm-memos.bulk-verify.store'), [
            'memo_ids' => [$first->id, $second->id],
        ])->assertSessionHasErrors('memo_ids');

        $this->assertSame(WorkflowStepType::CmcAssessment, $first->fresh()->currentWorkflowStep->stage);
        $this->assertDatabaseCount('memo_assessments', 2);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.workflow.forward', 'actor_id' => $this->cmcStaff->id]);
    }

    public function test_direct_verification_uses_catalogue_defaults_when_no_assessment_exists(): void
    {
        $memo = $this->pendingMemo('SDM-BULK-DEFAULTS');
        $memo->deficiencies()->create(['type' => DeficiencyType::DressCode]);
        $this->actingAs($this->cmcStaff)->post(route('sdm-memos.bulk-verify.store'), ['memo_ids' => [$memo->id]])
            ->assertSessionHasNoErrors();
        $this->assertSame('warning', $memo->latestAssessment()->sole()->staff_action);
        $this->assertSame(0, $memo->latestAssessment()->sole()->negative_points);
        $this->assertSame(WorkflowStepType::CmcVerification, $memo->fresh()->currentWorkflowStep->stage);
    }

    public function test_incomplete_proposals_report_an_error_on_the_pending_list(): void
    {
        $memo = $this->pendingMemo('SDM-BULK-INCOMPLETE');
        $pendingUrl = route('sdm-memos.index', ['category' => 'pending']);
        $this->actingAs($this->cmcStaff)->post(route('sdm-memos.bulk-verify.store'), ['memo_ids' => [$memo->id]])
            ->assertRedirect($pendingUrl)->assertSessionHasErrors('memo_ids');
        $this->assertSame(WorkflowStepType::CmcAssessment, $memo->fresh()->currentWorkflowStep->stage);
    }

    private function existingAssessment(ServiceDeficiencyMemo $memo, int $amount = 100, int $points = 1, string $action = 'warning'): void
    {
        $memo->assessments()->create([
            'round' => 1, 'version' => 1, 'source_stage' => WorkflowStepType::LineReview->value,
            'proposed_by' => $this->cmcSm->id, 'proposed_total' => $amount, 'negative_points' => $points,
            'staff_action' => $action, 'status' => 'proposed',
        ])->items()->create([
            'contract_penalty_clause_id' => $this->clauseId, 'clause_serial_number' => 1,
            'clause_description' => 'Existing proposal', 'calculation_type' => PenaltyCalculationType::Maximum->value,
            'proposed_amount' => $amount,
        ]);
    }

    private function pendingMemo(string $serial, ?User $assignee = null): ServiceDeficiencyMemo
    {
        $assignee ??= $this->cmcStaff;
        $memo = ServiceDeficiencyMemo::query()->create([
            'serial_number' => $serial,
            'service_type' => SdmType::Cfs->value,
            'station_id' => $this->station->id,
            'station_name' => $this->station->name,
            'line_code' => 'YL',
            'line_name' => 'Yellow Line',
            'incident_date' => '2026-10-01',
            'service_contract_id' => $this->contract->id,
            'created_by' => $this->cmcSm->id,
            'status' => MemoStatus::CmcScrutiny,
            'workflow_version' => 2,
            'cmc_staff_id' => $assignee->id,
            'submitted_at' => now(),
        ]);
        $assessment = $memo->workflowSteps()->create([
            'round' => 1, 'sequence' => 1, 'stage' => WorkflowStepType::CmcAssessment,
            'role' => UserRole::CmcStaff->value, 'assigned_to' => $assignee->id, 'assigned_name' => $assignee->name,
            'decision' => 'pending', 'assignment_source' => 'workflow',
        ]);
        $memo->workflowSteps()->create([
            'round' => 1, 'sequence' => 2, 'stage' => WorkflowStepType::CmcVerification,
            'role' => UserRole::CmcTeamLead->value, 'assigned_to' => $this->cmcSm->id, 'assigned_name' => $this->cmcSm->name,
            'decision' => 'pending', 'assignment_source' => 'workflow',
        ]);
        $memo->update(['current_workflow_step_id' => $assessment->id]);

        return $memo;
    }
}
