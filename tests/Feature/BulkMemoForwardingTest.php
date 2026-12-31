<?php

namespace Tests\Feature;

use App\Enums\DeficiencyType;
use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Enums\WorkflowStepType;
use App\Models\AuditLog;
use App\Models\Line;
use App\Models\MemoWorkflowStep;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class BulkMemoForwardingTest extends TestCase
{
    use RefreshDatabase;

    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $line = Line::query()->create(['code' => 'RED', 'name' => 'Red Line', 'is_active' => true]);
        $this->station = Station::query()->create([
            'code' => 'RED-01',
            'name' => 'Central Station',
            'line_id' => $line->id,
            'is_active' => true,
        ]);
    }

    public function test_am_cmc_can_bulk_forward_selected_memos_to_the_requested_destination(): void
    {
        $amCmc = $this->user(UserRole::ManagerOperations);
        $cmcTeamSm = $this->user(UserRole::CmcTeamLead);
        $dgmCmc = $this->user(UserRole::DeputyGeneralManager);
        $toScrutiny = $this->memoAtAmStage('BULK-SCRUTINY', $amCmc, WorkflowStepType::AmCmcToScrutiny, $cmcTeamSm);
        $toDgm = $this->memoAtAmStage('BULK-DGM', $amCmc, WorkflowStepType::AmCmcToDgm, $dgmCmc);

        $this->actingAs($amCmc)
            ->get(route('sdm-memos.index'))
            ->assertOk()
            ->assertSee(route('sdm-memos.show', $toScrutiny))
            ->assertSee(route('sdm-memos.show', $toDgm))
            ->assertDontSee('Bulk forward AM/Manager CMC memos')
            ->assertDontSee('name="memo_ids[]"', false);

        $this->post(route('sdm-memos.bulk-forward'), [
            'destination' => WorkflowStepType::AmCmcToScrutiny->value,
            'memo_ids' => [$toScrutiny->id],
        ])->assertRedirect(route('sdm-memos.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame(MemoStatus::CmcAssignment, $toScrutiny->fresh()->status);
        $this->assertSame($cmcTeamSm->id, $toScrutiny->fresh()->currentWorkflowStep->assigned_to);

        $this->get(route('sdm-memos.index'))->assertOk()
            ->assertSee('data-sdm-action-feedback', false)
            ->assertSee('SDM action successful')
            ->assertSee('1 SDM forwarded to CMC Team SM for scrutiny.');

        $this->post(route('sdm-memos.bulk-forward'), [
            'destination' => WorkflowStepType::AmCmcToDgm->value,
            'memo_ids' => [$toDgm->id],
        ])->assertRedirect(route('sdm-memos.index'))
            ->assertSessionHasNoErrors();

        $this->assertSame(MemoStatus::DgmApproval, $toDgm->fresh()->status);
        $this->assertSame($dgmCmc->id, $toDgm->fresh()->currentWorkflowStep->assigned_to);
        $this->assertSame(2, AuditLog::query()->where('auditable_type', ServiceDeficiencyMemo::class)->count());
    }

    #[TestWith(['contractor_name', 'Recorded Agency'])]
    #[TestWith(['staff_name', 'Recorded Operator'])]
    #[TestWith(['employee_number', '000123'])]
    public function test_bulk_forward_respects_and_preserves_operator_column_filters(string $column, string $value): void
    {
        $manager = $this->user(UserRole::ManagerOperations);
        $sm = $this->user(UserRole::CmcTeamLead);
        $matching = $this->memoAtAmStage('OPERATOR-MATCH', $manager, WorkflowStepType::AmCmcToScrutiny, $sm);
        $matching->update([$column => $value]);
        $other = $this->memoAtAmStage('OPERATOR-OTHER', $manager, WorkflowStepType::AmCmcToScrutiny, $sm);
        $other->update([$column => 'Other']);

        $this->actingAs($manager)->post(route('sdm-memos.bulk-forward'), [
            'destination' => WorkflowStepType::AmCmcToScrutiny->value, 'select_all' => true, $column => $value,
        ])->assertRedirect(route('sdm-memos.index', [$column => $value]))->assertSessionHasNoErrors();

        $this->assertSame(MemoStatus::CmcAssignment, $matching->fresh()->status);
        $this->assertSame(MemoStatus::AmCmcReview, $other->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['auditable_id' => $matching->id, 'event' => 'memo.workflow.forward']);
        $this->assertDatabaseMissing('audit_logs', ['auditable_id' => $other->id, 'auditable_type' => ServiceDeficiencyMemo::class]);
    }

    public function test_bulk_forward_respects_and_preserves_the_deficiency_filter(): void
    {
        $amCmc = $this->user(UserRole::ManagerOperations);
        $smCmc = $this->user(UserRole::CmcTeamLead);
        $matching = $this->memoAtAmStage('DEFICIENCY-MATCH', $amCmc, WorkflowStepType::AmCmcToScrutiny, $smCmc);
        $matching->deficiencies()->create(['type' => DeficiencyType::LateReporting]);
        $other = $this->memoAtAmStage('DEFICIENCY-OTHER', $amCmc, WorkflowStepType::AmCmcToScrutiny, $smCmc);
        $other->deficiencies()->create(['type' => DeficiencyType::DressCode]);

        $this->actingAs($amCmc)->post(route('sdm-memos.bulk-forward'), [
            'destination' => WorkflowStepType::AmCmcToScrutiny->value,
            'select_all' => true,
            'deficiency_type' => 'late_reporting',
        ])->assertRedirect(route('sdm-memos.index', ['deficiency_type' => 'late_reporting']))
            ->assertSessionHasNoErrors();

        $this->assertSame(MemoStatus::CmcAssignment, $matching->fresh()->status);
        $this->assertSame(MemoStatus::AmCmcReview, $other->fresh()->status);
    }

    public function test_bulk_forward_respects_the_serial_search_when_selecting_all_matches(): void
    {
        $manager = $this->user(UserRole::ManagerOperations);
        $sm = $this->user(UserRole::CmcTeamLead);
        $matching = $this->memoAtAmStage('SERIAL-MATCH', $manager, WorkflowStepType::AmCmcToScrutiny, $sm);
        $other = $this->memoAtAmStage('SERIAL-OTHER', $manager, WorkflowStepType::AmCmcToScrutiny, $sm);

        $this->actingAs($manager)->post(route('sdm-memos.bulk-forward'), [
            'destination' => WorkflowStepType::AmCmcToScrutiny->value,
            'select_all' => true,
            'serial_number' => $matching->serial_number,
        ])->assertRedirect(route('sdm-memos.index', ['serial_number' => $matching->serial_number]))
            ->assertSessionHasNoErrors();

        $this->assertSame(MemoStatus::CmcAssignment, $matching->fresh()->status);
        $this->assertSame(MemoStatus::AmCmcReview, $other->fresh()->status);
    }

    public function test_am_cmc_can_forward_selected_pending_line_sdms_to_sm_cmc(): void
    {
        $amCmc = $this->user(UserRole::ManagerOperations);
        $smCmc = $this->user(UserRole::CmcTeamLead);
        $first = $this->memoAtAmStage('RECEIVED-BULK-1', $amCmc, WorkflowStepType::AmCmcToScrutiny, $smCmc);
        $second = $this->memoAtAmStage('RECEIVED-BULK-2', $amCmc, WorkflowStepType::AmCmcToScrutiny, $smCmc);
        $unselected = $this->memoAtAmStage('RECEIVED-UNSELECTED', $amCmc, WorkflowStepType::AmCmcToScrutiny, $smCmc);
        $category = ['category' => 'received_from_lines'];
        $pending = route('sdm-memos.index', $category);

        $this->actingAs($amCmc)->get($pending)
            ->assertOk()->assertSee('Forward selected to SM/CMC')->assertSee('name="memo_ids[]"', false);

        $this->post(route('sdm-memos.bulk-forward'), [
            ...$category,
            'destination' => WorkflowStepType::AmCmcToScrutiny->value,
            'memo_ids' => [$first->id, $second->id],
        ])->assertRedirect($pending)->assertSessionHasNoErrors();

        foreach ([$first, $second] as $memo) {
            $this->assertSame(WorkflowStepType::CmcAssignment, $memo->fresh()->currentWorkflowStep->stage);
            $this->assertSame($smCmc->id, $memo->fresh()->currentWorkflowStep->assigned_to);
        }
        $this->get($pending)->assertOk()->assertSee($unselected->serial_number)->assertDontSee($first->serial_number);
        $this->get(route('sdm-memos.index', [...$category, 'received_tab' => 'processed']))
            ->assertOk()->assertSee($first->serial_number)->assertSee($second->serial_number)->assertDontSee($unselected->serial_number);
    }

    public function test_am_cmc_returns_to_pending_sdms_after_forwarding_an_opened_memo_to_sm_cmc(): void
    {
        $amCmc = $this->user(UserRole::ManagerOperations);
        $smCmc = $this->user(UserRole::CmcTeamLead);
        $memo = $this->memoAtAmStage('RECEIVED-SINGLE', $amCmc, WorkflowStepType::AmCmcToScrutiny, $smCmc);
        $memo->update(['created_by' => $amCmc->id]);
        $other = $this->memoAtAmStage('RECEIVED-OTHER', $amCmc, WorkflowStepType::AmCmcToScrutiny, $smCmc);
        $pending = route('sdm-memos.index', ['category' => 'received_from_lines']);
        $detail = route('sdm-memos.show', $memo);

        $this->actingAs($amCmc)->get($pending)->assertOk()->assertSee($memo->serial_number);
        $this->from($pending)->get($detail)->assertOk()->assertSee('Forward to SM CMC');
        $this->from($detail)->post(route('sdm-memos.workflow.store', $memo), ['action' => 'forward'])
            ->assertSessionHasNoErrors()
            ->assertRedirect($pending);

        $currentStep = $memo->fresh()->currentWorkflowStep;
        $this->assertSame(WorkflowStepType::CmcAssignment, $currentStep->stage);
        $this->assertSame($smCmc->id, $currentStep->assigned_to);
        $this->get($pending)->assertOk()->assertSee($other->serial_number)->assertDontSee($memo->serial_number);
    }

    public function test_am_cmc_can_bulk_forward_resubmitted_line_sdms(): void
    {
        $amCmc = $this->user(UserRole::ManagerOperations);
        $smCmc = $this->user(UserRole::CmcTeamLead);
        $memo = $this->memoAtAmStage('RECEIVED-RESUBMITTED', $amCmc, WorkflowStepType::AmCmcToScrutiny, $smCmc);
        $this->step($memo, $amCmc, WorkflowStepType::AmCmcToScrutiny, 1)
            ->update(['decision' => 'returned', 'acted_by' => $amCmc->id, 'acted_at' => now()]);
        $category = ['category' => 'received_from_lines'];

        $this->actingAs($amCmc)->post(route('sdm-memos.bulk-forward'), [
            ...$category,
            'destination' => WorkflowStepType::AmCmcToScrutiny->value,
            'memo_ids' => [$memo->id],
        ])->assertRedirect(route('sdm-memos.index', $category))->assertSessionHasNoErrors();

        $current = $memo->fresh()->currentWorkflowStep;
        $this->assertSame(WorkflowStepType::CmcAssignment, $current->stage);
        $this->assertSame($smCmc->id, $current->assigned_to);
        $this->assertDatabaseHas('audit_logs', [
            'auditable_type' => ServiceDeficiencyMemo::class,
            'auditable_id' => $memo->id,
            'event' => 'memo.workflow.forward',
            'actor_id' => $amCmc->id,
        ]);
    }

    public function test_bulk_forwarding_line_receipts_rejects_memos_outside_the_pending_tab(): void
    {
        $amCmc = $this->user(UserRole::ManagerOperations);
        $smCmc = $this->user(UserRole::CmcTeamLead);
        $pending = $this->memoAtAmStage('RECEIVED-PENDING', $amCmc, WorkflowStepType::AmCmcToScrutiny, $smCmc);
        $aft = $this->memoAtAmStage('RECEIVED-AFT', $amCmc, WorkflowStepType::AmCmcToScrutiny, $smCmc);
        $this->step($aft, $this->user(UserRole::DgmAft), WorkflowStepType::DgmAftReview, 1)->update(['decision' => 'forwarded']);
        $this->actingAs($amCmc)->post(route('sdm-memos.bulk-forward'), [
            'category' => 'received_from_lines',
            'destination' => WorkflowStepType::AmCmcToScrutiny->value,
            'memo_ids' => [$pending->id, $aft->id],
        ])->assertSessionHasErrors('memo_ids');

        $this->assertSame(MemoStatus::AmCmcReview, $pending->fresh()->status);
        $this->assertSame(MemoStatus::AmCmcReview, $aft->fresh()->status);
    }

    public function test_am_cmc_can_forward_or_revert_selected_verified_sdms_from_the_cmc_queue(): void
    {
        $amCmc = $this->user(UserRole::ManagerOperations);
        $smCmc = $this->user(UserRole::CmcTeamLead);
        $dgmCmc = $this->user(UserRole::DeputyGeneralManager);
        $verifiedMemo = fn (string $serial): ServiceDeficiencyMemo => $this->memoAtAmStage($serial, $amCmc, WorkflowStepType::AmCmcToDgm, $dgmCmc);
        $forward = collect(['CMC-APPROVAL-1', 'CMC-APPROVAL-2'])->map($verifiedMemo);
        $revert = collect(['CMC-RECHECK-1', 'CMC-RECHECK-2'])->map($verifiedMemo);
        foreach ($forward->concat($revert) as $memo) {
            $this->step($memo, $smCmc, WorkflowStepType::CmcVerification, 5)->update(['decision' => 'forwarded']);
        }
        $category = ['category' => 'processed_by_cmc'];
        $queue = route('sdm-memos.index', $category);
        $bulkAction = route('sdm-memos.bulk-cmc-action');
        $remarks = 'Recheck the supporting calculation.';

        $this->actingAs($amCmc)->get($queue)
            ->assertOk()->assertSee('name="memo_ids[]"', false)
            ->assertSee('Send to Dy. HOD/CMC for approval')->assertSee('Revert to SM/CMC for rechecking');

        $this->post($bulkAction, [...$category, 'action' => 'forward', 'memo_ids' => $forward->pluck('id')->all()])
            ->assertRedirect($queue)->assertSessionHasNoErrors();

        $returnPayload = [...$category, 'action' => 'return', 'memo_ids' => $revert->pluck('id')->all()];
        $this->from($queue)->post($bulkAction, [...$returnPayload, 'remarks' => '   '])
            ->assertRedirect($queue)->assertSessionHasErrors('remarks');
        foreach ($revert as $memo) {
            $this->assertSame(WorkflowStepType::AmCmcToDgm, $memo->fresh()->currentWorkflowStep->stage);
        }
        $this->post($bulkAction, [...$returnPayload, 'remarks' => $remarks])
            ->assertRedirect($queue)->assertSessionHasNoErrors();

        foreach ($forward as $memo) {
            $this->assertSame(WorkflowStepType::DgmApproval, $memo->fresh()->currentWorkflowStep->stage);
            $this->assertSame($dgmCmc->id, $memo->fresh()->currentWorkflowStep->assigned_to);
        }
        foreach ($revert as $memo) {
            $this->assertSame(WorkflowStepType::CmcVerification, $memo->fresh()->currentWorkflowStep->stage);
            $this->assertSame($smCmc->id, $memo->fresh()->currentWorkflowStep->assigned_to);
            $this->assertSame($remarks, $memo->workflowSteps()->where('decision', 'returned')->sole()->remarks);
            $this->assertTrue($memo->auditLogs()->where('event', 'memo.workflow.return')->where('actor_id', $amCmc->id)->exists());
        }
        $this->get($queue)->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->isEmpty());

        $assignmentQueue = route('sdm-memos.index', ['category' => 'pending_cmc_staff_assignment']);
        $this->actingAs($smCmc)->get($assignmentQueue)
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->sort()->values()->all() === $revert->pluck('id')->all());
        $this->actingAs($this->user(UserRole::CmcTeamLead))->get($assignmentQueue)
            ->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->isEmpty());

        $this->actingAs($smCmc)->post(route('sdm-memos.workflow.store', $revert->first()), ['action' => 'forward'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->get($assignmentQueue)
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->all() === [$revert->last()->id]);
    }

    public function test_am_cmc_bulk_review_rejects_memos_assigned_to_another_user_or_at_another_stage(): void
    {
        $amCmc = $this->user(UserRole::ManagerOperations);
        $otherAmCmc = $this->user(UserRole::ManagerOperations);
        $smCmc = $this->user(UserRole::CmcTeamLead);
        $dgmCmc = $this->user(UserRole::DeputyGeneralManager);
        $eligible = $this->memoAtAmStage('CMC-ELIGIBLE', $amCmc, WorkflowStepType::AmCmcToDgm, $dgmCmc);
        $otherAssignee = $this->memoAtAmStage('CMC-OTHER-ASSIGNEE', $otherAmCmc, WorkflowStepType::AmCmcToDgm, $dgmCmc);
        $otherStage = $this->memoAtAmStage('CMC-OTHER-STAGE', $amCmc, WorkflowStepType::AmCmcToScrutiny, $smCmc);
        $payload = ['category' => 'processed_by_cmc', 'action' => 'forward'];
        $route = route('sdm-memos.bulk-cmc-action');

        $this->actingAs($smCmc)->post($route, [...$payload, 'memo_ids' => [$eligible->id]])->assertForbidden();
        foreach ([$otherAssignee, $otherStage] as $ineligible) {
            $this->actingAs($amCmc)->post($route, [...$payload, 'memo_ids' => [$eligible->id, $ineligible->id]])
                ->assertSessionHasErrors('memo_ids');
        }

        $this->assertSame(WorkflowStepType::AmCmcToDgm, $eligible->fresh()->currentWorkflowStep->stage);
        $this->assertSame(0, $eligible->auditLogs()->count());
    }

    public function test_select_all_forwards_every_eligible_memo_across_pages_and_honours_filters(): void
    {
        $amCmc = $this->user(UserRole::ManagerOperations);
        $cmcTeamSm = $this->user(UserRole::CmcTeamLead);

        $matching = collect(range(1, 17))->map(fn (int $number): ServiceDeficiencyMemo => $this->memoAtAmStage(
            'FILTERED-'.$number,
            $amCmc,
            WorkflowStepType::AmCmcToScrutiny,
            $cmcTeamSm,
            SdmType::Cfs,
        ));
        $notMatching = $this->memoAtAmStage(
            'NOT-FILTERED',
            $amCmc,
            WorkflowStepType::AmCmcToScrutiny,
            $cmcTeamSm,
            SdmType::Ticketing,
        );
        $outsideDateRange = $this->memoAtAmStage(
            'OUTSIDE-DATE-RANGE',
            $amCmc,
            WorkflowStepType::AmCmcToScrutiny,
            $cmcTeamSm,
            SdmType::Cfs,
            '2026-09-25',
        );

        $this->actingAs($amCmc)->post(route('sdm-memos.bulk-forward'), [
            'destination' => WorkflowStepType::AmCmcToScrutiny->value,
            'select_all' => '1',
            'service_type' => SdmType::Cfs->value,
            'incident_date_from' => '2026-09-10',
            'incident_date_to' => '2026-09-20',
        ])->assertRedirect(route('sdm-memos.index', [
            'service_type' => SdmType::Cfs->value,
            'incident_date_from' => '2026-09-10',
            'incident_date_to' => '2026-09-20',
        ]))
            ->assertSessionHas('status', '17 SDMs forwarded to CMC Team SM for scrutiny.');

        $this->assertSame(
            17,
            ServiceDeficiencyMemo::query()->whereKey($matching->pluck('id'))->where('status', MemoStatus::CmcAssignment->value)->count(),
        );
        $this->assertSame(MemoStatus::AmCmcReview, $notMatching->fresh()->status);
        $this->assertSame(MemoStatus::AmCmcReview, $outsideDateRange->fresh()->status);
    }

    public function test_select_all_respects_the_last_updated_calendar_filter(): void
    {
        $amCmc = $this->user(UserRole::ManagerOperations);
        $cmcTeamSm = $this->user(UserRole::CmcTeamLead);
        $matching = $this->memoAtAmStage('UPDATED-MATCH', $amCmc, WorkflowStepType::AmCmcToScrutiny, $cmcTeamSm);
        $matching->forceFill(['updated_at' => '2026-12-14 23:59:59'])->save();
        $other = $this->memoAtAmStage('UPDATED-OTHER', $amCmc, WorkflowStepType::AmCmcToScrutiny, $cmcTeamSm);
        $other->forceFill(['updated_at' => '2026-12-15 00:00:00'])->save();

        $this->actingAs($amCmc)->post(route('sdm-memos.bulk-forward'), [
            'destination' => WorkflowStepType::AmCmcToScrutiny->value,
            'select_all' => '1',
            'updated_date' => '2026-12-14',
        ])->assertRedirect(route('sdm-memos.index', ['updated_date' => '2026-12-14']));

        $this->assertSame(MemoStatus::CmcAssignment, $matching->fresh()->status);
        $this->assertSame(MemoStatus::AmCmcReview, $other->fresh()->status);
    }

    public function test_select_all_without_filters_forwards_every_memo_at_the_selected_stage(): void
    {
        $amCmc = $this->user(UserRole::ManagerOperations);
        $cmcTeamSm = $this->user(UserRole::CmcTeamLead);
        $dgmCmc = $this->user(UserRole::DeputyGeneralManager);
        $first = $this->memoAtAmStage('ALL-FIRST', $amCmc, WorkflowStepType::AmCmcToScrutiny, $cmcTeamSm);
        $second = $this->memoAtAmStage('ALL-SECOND', $amCmc, WorkflowStepType::AmCmcToScrutiny, $cmcTeamSm);
        $otherStage = $this->memoAtAmStage('ALL-OTHER-STAGE', $amCmc, WorkflowStepType::AmCmcToDgm, $dgmCmc);

        $this->actingAs($amCmc)->post(route('sdm-memos.bulk-forward'), [
            'destination' => WorkflowStepType::AmCmcToScrutiny->value,
            'select_all' => '1',
        ])->assertRedirect(route('sdm-memos.index'))
            ->assertSessionHas('status', '2 SDMs forwarded to CMC Team SM for scrutiny.');

        $this->assertSame(MemoStatus::CmcAssignment, $first->fresh()->status);
        $this->assertSame(MemoStatus::CmcAssignment, $second->fresh()->status);
        $this->assertSame(MemoStatus::AmCmcReview, $otherStage->fresh()->status);
    }

    public function test_bulk_forwarding_rejects_unauthorised_users_and_memos_at_the_wrong_am_stage(): void
    {
        $amCmc = $this->user(UserRole::ManagerOperations);
        $otherAmCmc = $this->user(UserRole::ManagerOperations);
        $cmcTeamSm = $this->user(UserRole::CmcTeamLead);
        $memo = $this->memoAtAmStage('NOT-MINE', $otherAmCmc, WorkflowStepType::AmCmcToScrutiny, $cmcTeamSm);

        $this->actingAs($cmcTeamSm)->post(route('sdm-memos.bulk-forward'), [
            'destination' => WorkflowStepType::AmCmcToScrutiny->value,
            'memo_ids' => [$memo->id],
        ])->assertForbidden();

        $this->actingAs($amCmc)->post(route('sdm-memos.bulk-forward'), [
            'destination' => WorkflowStepType::AmCmcToDgm->value,
            'memo_ids' => [$memo->id],
        ])->assertSessionHasErrors('memo_ids');

        $this->assertSame(MemoStatus::AmCmcReview, $memo->fresh()->status);
        $this->assertDatabaseMissing('audit_logs', ['auditable_type' => ServiceDeficiencyMemo::class]);
    }

    public function test_am_cmc_can_resend_a_forwarded_sdm_to_another_cmc_sm_before_it_is_acted_on(): void
    {
        $amCmc = $this->user(UserRole::ManagerOperations);
        $originalCmcSm = $this->user(UserRole::CmcTeamLead);
        $replacementCmcSm = $this->user(UserRole::CmcTeamLead);
        $memo = $this->memoAtAmStage('CMC-SM-REASSIGN', $amCmc, WorkflowStepType::AmCmcToScrutiny, $originalCmcSm);
        $memo->update(['created_by' => $amCmc->id]);
        $this->step($memo, $originalCmcSm, WorkflowStepType::CmcVerification, 6);

        $this->actingAs($amCmc)->post(route('sdm-memos.bulk-forward'), [
            'destination' => WorkflowStepType::AmCmcToScrutiny->value,
            'memo_ids' => [$memo->id],
        ])->assertSessionHasNoErrors();

        $this->get(route('sdm-memos.show', $memo))
            ->assertOk()
            ->assertSee('Re-send to another SM/CMC')
            ->assertSee($replacementCmcSm->name);

        $this->patch(route('sdm-memos.cmc-team-lead.update', $memo), [
            'cmc_team_lead_id' => $replacementCmcSm->id,
        ])->assertRedirect(route('sdm-memos.show', $memo))
            ->assertSessionHas('status', 'SDM re-sent to another SM/CMC.')
            ->assertSessionHasNoErrors();

        $currentStep = $memo->fresh()->currentWorkflowStep;
        $this->assertSame($replacementCmcSm->id, $currentStep->assigned_to);
        $this->assertSame($replacementCmcSm->name, $currentStep->assigned_name);
        $this->assertSame($replacementCmcSm->employee_number, $currentStep->assigned_employee_number);
        $this->assertSame(
            $replacementCmcSm->id,
            $memo->workflowSteps()->where('stage', WorkflowStepType::CmcVerification->value)->value('assigned_to'),
        );
        $this->assertDatabaseHas('audit_logs', [
            'auditable_type' => ServiceDeficiencyMemo::class,
            'auditable_id' => $memo->id,
            'event' => 'memo.cmc_team_lead.reassigned',
            'actor_id' => $amCmc->id,
        ]);
    }

    public function test_only_the_am_cmc_who_forwarded_a_pending_sdm_can_resend_it_to_another_cmc_sm(): void
    {
        $amCmc = $this->user(UserRole::ManagerOperations);
        $otherAmCmc = $this->user(UserRole::ManagerOperations);
        $originalCmcSm = $this->user(UserRole::CmcTeamLead);
        $replacementCmcSm = $this->user(UserRole::CmcTeamLead);
        $memo = $this->memoAtAmStage('CMC-SM-REASSIGN-DENIED', $amCmc, WorkflowStepType::AmCmcToScrutiny, $originalCmcSm);

        $this->actingAs($amCmc)->post(route('sdm-memos.bulk-forward'), [
            'destination' => WorkflowStepType::AmCmcToScrutiny->value,
            'memo_ids' => [$memo->id],
        ])->assertSessionHasNoErrors();

        $this->actingAs($otherAmCmc)->patch(route('sdm-memos.cmc-team-lead.update', $memo), [
            'cmc_team_lead_id' => $replacementCmcSm->id,
        ])->assertForbidden();

        $this->assertSame($originalCmcSm->id, $memo->fresh()->currentWorkflowStep->assigned_to);
    }

    private function user(UserRole $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }

    private function memoAtAmStage(
        string $serialNumber,
        User $amCmc,
        WorkflowStepType $amStage,
        User $nextAssignee,
        SdmType $serviceType = SdmType::Cfs,
        string $incidentDate = '2026-09-15',
    ): ServiceDeficiencyMemo {
        $memo = ServiceDeficiencyMemo::query()->create([
            'service_type' => $serviceType->value,
            'serial_number' => $serialNumber,
            'station_id' => $this->station->id,
            'station_name' => $this->station->name,
            'line_code' => 'RED',
            'line_name' => 'Red Line',
            'incident_date' => $incidentDate,
            'status' => MemoStatus::AmCmcReview->value,
            'workflow_version' => 2,
            'submitted_at' => now(),
        ]);

        $sequence = $amStage === WorkflowStepType::AmCmcToScrutiny ? 3 : 6;
        $current = $this->step($memo, $amCmc, $amStage, $sequence);
        $nextStage = $amStage === WorkflowStepType::AmCmcToScrutiny
            ? WorkflowStepType::CmcAssignment
            : WorkflowStepType::DgmApproval;
        $this->step($memo, $nextAssignee, $nextStage, $sequence + 1);
        $memo->update(['current_workflow_step_id' => $current->id]);

        return $memo->refresh();
    }

    private function step(ServiceDeficiencyMemo $memo, User $assignee, WorkflowStepType $stage, int $sequence): MemoWorkflowStep
    {
        return MemoWorkflowStep::query()->create([
            'memo_id' => $memo->id,
            'round' => 1,
            'sequence' => $sequence,
            'stage' => $stage->value,
            'role' => $stage->role()->value,
            'assigned_to' => $assignee->id,
            'assigned_name' => $assignee->name,
            'assigned_employee_number' => $assignee->employee_number,
            'decision' => 'pending',
        ]);
    }
}
