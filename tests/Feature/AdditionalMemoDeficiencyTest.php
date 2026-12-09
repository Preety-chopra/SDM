<?php

namespace Tests\Feature;

use App\Contracts\Repositories\EmployeeHistoryRepositoryInterface;
use App\Enums\DeficiencyType;
use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Enums\WorkflowStepType;
use App\Models\Contractor;
use App\Models\ServiceContract;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AdditionalMemoDeficiencyTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith([WorkflowStepType::LineReview])]
    #[TestWith([WorkflowStepType::CmcAssessment])]
    public function test_reviewer_adds_a_deficiency_to_the_memo_and_assessment_atomically(WorkflowStepType $stage): void
    {
        [$memo, $reviewer, $clause] = $this->reviewMemo($stage);

        $this->actingAs($reviewer)->post(route('sdm-memos.workflow.store', $memo), [
            ...$this->proposal($clause->id),
            'additional_deficiencies' => ['overcharging' => ['type' => 'overcharging', 'overcharge_amount' => '125.50', 'remarks' => 'Extra fare collected.']],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('memo_deficiencies', [
            'memo_id' => $memo->id, 'type' => 'overcharging', 'overcharge_amount' => '125.50', 'remarks' => 'Extra fare collected.',
        ]);
        $this->assertSame(2, $memo->deficiencies()->count());
        $assessment = $memo->assessments()->sole();
        $this->assertSame('1000.00', $assessment->proposed_total);
        $this->assertSame(10, $assessment->negative_points);
        if ($stage === WorkflowStepType::CmcAssessment) {
            $this->assertSame('warning', $assessment->staff_action);
        }
        $this->assertDatabaseHas('audit_logs', [
            'auditable_id' => $memo->id, 'actor_id' => $reviewer->id, 'event' => 'memo.deficiencies.added',
        ]);
    }

    #[TestWith([WorkflowStepType::LineReview])]
    #[TestWith([WorkflowStepType::CmcAssessment])]
    public function test_forwarding_multiple_added_deficiencies_saves_every_penalty_in_the_total(WorkflowStepType $stage): void
    {
        [$memo, $reviewer, $overcharging] = $this->reviewMemo($stage);
        $dressCode = $memo->serviceContract->penaltyClauses()->where('serial_number', 1)->sole();
        $mobilePhone = $memo->serviceContract->penaltyClauses()->where('serial_number', 2)->sole();

        $this->actingAs($reviewer)->post(route('sdm-memos.workflow.store', $memo), [
            ...$this->proposal($overcharging->id),
            'items' => [
                ['contract_penalty_clause_id' => $dressCode->id, 'proposed_amount' => 200],
                ['contract_penalty_clause_id' => $mobilePhone->id, 'proposed_amount' => 200],
                ['contract_penalty_clause_id' => $overcharging->id, 'proposed_amount' => 1000],
            ],
            'proposed_total' => 400,
            'additional_deficiencies' => [
                DeficiencyType::MobilePhoneOnDuty->value => ['type' => DeficiencyType::MobilePhoneOnDuty->value],
                'overcharging' => ['type' => 'overcharging', 'overcharge_amount' => 125],
            ],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $assessment = $memo->assessments()->sole();
        $this->assertSame('1400.00', $assessment->proposed_total);
        $this->assertSame([
            $dressCode->id => '200.00',
            $mobilePhone->id => '200.00',
            $overcharging->id => '1000.00',
        ], $assessment->items()->orderBy('contract_penalty_clause_id')->pluck('proposed_amount', 'contract_penalty_clause_id')->all());
        $this->assertSame(3, $memo->deficiencies()->count());
        $this->assertDatabaseHas('audit_logs', [
            'auditable_id' => $memo->id, 'actor_id' => $reviewer->id, 'event' => 'memo.assessment.created',
        ]);
    }

    public function test_missing_required_details_do_not_change_the_memo_or_workflow(): void
    {
        [$memo, $reviewer, $clause] = $this->reviewMemo();

        $this->actingAs($reviewer)->post(route('sdm-memos.workflow.store', $memo), [
            ...$this->proposal($clause->id),
            'additional_deficiencies' => ['overcharging' => ['type' => 'overcharging']],
        ])->assertSessionHasErrors('additional_deficiencies.overcharging.overcharge_amount');

        $this->assertSame(1, $memo->deficiencies()->count());
        $this->assertSame(0, $memo->assessments()->count());
        $this->assertSame('pending', $memo->currentWorkflowStep->fresh()->decision);
    }

    public function test_added_deficiencies_roll_back_when_the_assessment_fails(): void
    {
        [$memo, $reviewer, $clause] = $this->reviewMemo();

        $this->actingAs($reviewer)->post(route('sdm-memos.workflow.store', $memo), [
            ...$this->proposal($clause->id, 999999),
            'additional_deficiencies' => ['overcharging' => ['type' => 'overcharging', 'overcharge_amount' => 125]],
        ])->assertSessionHasErrors('items');

        $this->assertSame(1, $memo->deficiencies()->count());
        $this->assertSame(0, $memo->auditLogs()->where('event', 'memo.deficiencies.added')->count());
    }

    public function test_unassigned_users_cannot_add_deficiencies(): void
    {
        [$memo, , $clause] = $this->reviewMemo();
        $stranger = User::factory()->create();
        $stranger->assignRole(UserRole::CmcStaff->value);

        $this->actingAs($stranger)->post(route('sdm-memos.workflow.store', $memo), [
            ...$this->proposal($clause->id),
            'additional_deficiencies' => ['overcharging' => ['type' => 'overcharging', 'overcharge_amount' => 125]],
        ])->assertForbidden();

        $this->assertSame(1, $memo->deficiencies()->count());
    }

    #[TestWith(['late_reporting', 4, ['booked_shift_from' => '22:00', 'booked_shift_to' => '07:00', 'actual_reporting_time' => '22:20'], 100, 0])]
    #[TestWith(['late_reporting', 4, ['booked_shift_from' => '22:00', 'booked_shift_to' => '07:00', 'actual_reporting_time' => '00:30'], 500, 0])]
    #[TestWith(['cash_check', 10, ['amount_type' => 'short', 'amount' => 100, 'hidden_cash_amount' => 1], 1000, 10])]
    #[TestWith(['short_deployment', 16, ['shortfall_count' => 2], 4000, 0])]
    public function test_required_details_and_calculations_are_saved(string $type, int $serial, array $details, int $amount, int $points): void
    {
        [$memo, $reviewer] = $this->reviewMemo();
        $clause = $memo->serviceContract->penaltyClauses()->where('serial_number', $serial)->sole();
        $proposal = $this->proposal($clause->id, $amount);
        if ($type === 'short_deployment') {
            $proposal['items'][0]['calculation_inputs'] = ['days' => 2, 'workers' => 2];
        }

        $this->actingAs($reviewer)->post(route('sdm-memos.workflow.store', $memo), [
            ...$proposal, 'additional_deficiencies' => [$type => ['type' => $type, ...$details]],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $deficiency = $memo->deficiencies()->where('type', $type)->sole();
        $this->assertSame($points, $memo->assessments()->sole()->negative_points);
        if ($type === 'late_reporting') {
            $this->assertSame($details['actual_reporting_time'], substr($deficiency->lateReporting->actual_reporting_time, 0, 5));
            $this->assertSame(number_format($amount, 2, '.', ''), $memo->assessments()->sole()->items()->sole()->suggested_amount);
        } elseif ($type === 'cash_check') {
            $this->assertSame('-100.00', $memo->fresh()->cashCheck->difference_amount);
            $this->assertSame('1.00', $memo->fresh()->cashCheck->hidden_cash_amount);
        } else {
            $this->assertSame(2, $deficiency->shortfall_count);
        }
    }

    #[TestWith(['late_reporting', ['type' => 'late_reporting'], 'booked_shift_from'])]
    #[TestWith(['late_reporting', ['type' => 'late_reporting', 'booked_shift_from' => '22:00', 'booked_shift_to' => '07:00', 'actual_reporting_time' => '12:00'], 'actual_reporting_time'])]
    #[TestWith(['cash_check', ['type' => 'cash_check'], 'amount'])]
    #[TestWith(['short_deployment', ['type' => 'short_deployment', 'shortfall_count' => 0], 'shortfall_count'])]
    #[TestWith(['public_complaint', ['type' => 'public_complaint'], 'complaint_number'])]
    #[TestWith(['other', ['type' => 'other'], 'remarks'])]
    public function test_invalid_additional_deficiency_details_are_rejected(string $type, array $details, string $error): void
    {
        [$memo, $reviewer, $clause] = $this->reviewMemo();

        $this->actingAs($reviewer)->post(route('sdm-memos.workflow.store', $memo), [
            ...$this->proposal($clause->id), 'additional_deficiencies' => [$type => $details],
        ])->assertSessionHasErrors('additional_deficiencies.'.$type.'.'.$error);

        $this->assertSame(1, $memo->deficiencies()->count());
        $this->assertSame(0, $memo->assessments()->count());
    }

    public function test_public_complaint_requires_evidence_and_preserves_the_document(): void
    {
        Storage::fake('local');
        [$memo, $reviewer] = $this->reviewMemo();
        $clause = $memo->serviceContract->penaltyClauses()->where('serial_number', 6)->sole();
        $payload = [...$this->proposal($clause->id, 500), 'additional_deficiencies' => ['public_complaint' => [
            'type' => 'public_complaint', 'complaint_number' => 'PC-125', 'complaint_station_id' => $memo->station_id,
        ]]];

        $this->actingAs($reviewer)->post(route('sdm-memos.workflow.store', $memo), $payload)->assertSessionHasErrors('deficiency_attachments');
        $this->assertSame(1, $memo->deficiencies()->count());

        $this->post(route('sdm-memos.workflow.store', $memo), [
            ...$payload, 'deficiency_attachments' => [UploadedFile::fake()->create('complaint.pdf', 20, 'application/pdf')],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('PC-125', $memo->fresh()->publicComplaint->complaint_serial_number);
        Storage::disk('local')->assertExists($memo->attachments()->sole()->storage_path);
    }

    public function test_the_proposal_includes_added_points_in_cumulative_history_only_after_approval(): void
    {
        [$memo, $reviewer, $clause] = $this->reviewMemo();
        $next = ServiceDeficiencyMemo::factory()->create(['contractor_id' => $memo->contractor_id, 'employee_number' => $memo->employee_number]);
        $history = app(EmployeeHistoryRepositoryInterface::class);
        $this->actingAs($reviewer)->post(route('sdm-memos.workflow.store', $memo), [
            ...$this->proposal($clause->id),
            'additional_deficiencies' => ['overcharging' => ['type' => 'overcharging', 'overcharge_amount' => 125]],
        ])->assertSessionHasNoErrors();
        $this->assertSame(0.0, $history->priorTotalsForMemo($next->id)['points']);
        $dgm = User::factory()->create();
        $dgm->assignRole(UserRole::DeputyGeneralManager->value);
        $memo->fresh()->currentWorkflowStep->update(['stage' => WorkflowStepType::DgmApproval, 'assigned_to' => $dgm->id]);

        $this->actingAs($dgm)->post(route('sdm-memos.workflow.store', $memo), ['action' => 'approve'])->assertSessionHasNoErrors();

        $this->assertSame(10.0, $history->priorTotalsForMemo($next->id)['points']);
    }

    public function test_picker_renders_the_additional_deficiency_fields_and_calculation_data(): void
    {
        [$memo, $reviewer] = $this->reviewMemo();

        $this->actingAs($reviewer)->get(route('sdm-memos.show', $memo))
            ->assertOk()
            ->assertSee('aria-label="Available deficiencies"', false)
            ->assertSee('data-deficiency-options=', false)
            ->assertSee('additional_deficiencies[overcharging][overcharge_amount]', false)
            ->assertSee('additional_deficiencies[late_reporting][actual_reporting_time]', false)
            ->assertSee('id="additional-1-overcharging-proposed-amount"', false)
            ->assertSee('x-model="negativePoints"', false);
    }

    public function test_a_newer_line_review_carries_added_points_into_the_next_cmc_assessment(): void
    {
        [$memo, $reviewer, $clause] = $this->reviewMemo(WorkflowStepType::LineReview);
        $memo->assessments()->create([
            'version' => 1, 'round' => 1, 'source_stage' => WorkflowStepType::CmcAssessment->value,
            'proposed_by' => $reviewer->id, 'negative_points' => 1, 'staff_action' => 'warning', 'proposed_total' => 200,
        ]);
        $this->actingAs($reviewer)->post(route('sdm-memos.workflow.store', $memo), [
            ...$this->proposal($clause->id), 'proposed_total' => 1,
            'additional_deficiencies' => ['overcharging' => ['type' => 'overcharging', 'overcharge_amount' => 125]],
        ])->assertSessionHasNoErrors();
        $cmcStaff = User::factory()->create();
        $cmcStaff->assignRole(UserRole::CmcStaff->value);
        $memo->fresh()->currentWorkflowStep->update(['stage' => WorkflowStepType::CmcAssessment, 'assigned_to' => $cmcStaff->id]);

        $this->actingAs($cmcStaff)->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertSee('name="negative_points" type="number" min="0" value="10"', false)
            ->assertSee('name="proposed_total" type="number" min="0" step="1" value="1000"', false);
    }

    #[TestWith(['short_deployment', 16, ['shortfall_count' => 2], 0])]
    #[TestWith(['theft_by_contractor_staff', 17, [], 50000])]
    #[TestWith(['damage_by_contractor_staff', 18, [], 5000])]
    public function test_calculation_inputs_that_are_optional_on_create_remain_optional_for_added_deficiencies(string $type, int $serial, array $details, int $amount): void
    {
        [$memo, $reviewer] = $this->reviewMemo();
        $clause = $memo->serviceContract->penaltyClauses()->where('serial_number', $serial)->sole();

        $this->actingAs($reviewer)->post(route('sdm-memos.workflow.store', $memo), [
            ...$this->proposal($clause->id, $amount),
            'additional_deficiencies' => [$type => ['type' => $type, ...$details]],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseHas('memo_deficiencies', ['memo_id' => $memo->id, 'type' => $type]);
        $this->assertSame(number_format($amount, 2, '.', ''), $memo->assessments()->sole()->proposed_total);
    }

    private function proposal(int $clauseId, int $amount = 1000): array
    {
        return ['action' => 'forward', 'items' => [['contract_penalty_clause_id' => $clauseId, 'proposed_amount' => $amount]],
            'proposed_total' => $amount, 'negative_points' => 0, 'staff_action' => 'warning'];
    }

    private function reviewMemo(WorkflowStepType $stage = WorkflowStepType::CmcAssessment): array
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $reviewer = User::factory()->create();
        $reviewer->assignRole($stage === WorkflowStepType::LineReview ? UserRole::AssistantManager->value : UserRole::CmcStaff->value);
        $contractor = Contractor::factory()->create();
        $contract = ServiceContract::query()->create([
            'contract_group' => (string) str()->ulid(), 'version' => 1, 'contractor_id' => $contractor->id,
            'service_type' => SdmType::Ticketing, 'contract_number' => 'ADDITIONAL-1', 'title' => 'Ticketing contract',
            'effective_from' => '2026-01-01', 'effective_to' => '2026-12-31', 'status' => 'published',
        ]);
        $contract->seedPenaltyClauses();
        $memo = ServiceDeficiencyMemo::factory()->create([
            'created_by' => User::factory()->create()->id, 'contractor_id' => $contractor->id,
            'service_contract_id' => $contract->id, 'employee_number' => 'ADDITIONAL-EMP',
            'status' => MemoStatus::UnderReview, 'incident_date' => '2026-12-01',
        ]);
        $memo->deficiencies()->create(['type' => DeficiencyType::DressCode]);
        $step = $memo->workflowSteps()->create([
            'round' => 1, 'sequence' => 1, 'stage' => $stage, 'role' => $reviewer->getRoleNames()->sole(),
            'assigned_to' => $reviewer->id, 'assigned_name' => $reviewer->name, 'decision' => 'pending',
        ]);
        $memo->update(['current_workflow_step_id' => $step->id]);
        $memo->workflowSteps()->create([
            'round' => 1, 'sequence' => 2, 'stage' => WorkflowStepType::AmCmcToDgm,
            'role' => UserRole::ManagerOperations->value, 'assigned_to' => User::factory()->create()->id,
            'assigned_name' => 'Next reviewer', 'decision' => 'pending',
        ]);

        return [$memo->refresh(), $reviewer, $contract->penaltyClauses()->where('serial_number', 12)->sole()];
    }
}
