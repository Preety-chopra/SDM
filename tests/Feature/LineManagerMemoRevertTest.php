<?php

namespace Tests\Feature;

use App\Enums\DeficiencyType;
use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Models\Contractor;
use App\Models\Line;
use App\Models\ServiceContract;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class LineManagerMemoRevertTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    #[TestWith([1, false])]
    #[TestWith([2, false])]
    #[TestWith([2, true])]
    public function test_assigned_am_cmc_reverts_to_the_line_manager_who_forwarded_and_line_can_resend(int $version, bool $afterScrutiny): void
    {
        [$memo, , $lineManager] = $this->memoWithLineManager($version);
        $forward = ['action' => 'forward'];
        if ($version === 2) {
            $forward['items'] = [[
                'contract_penalty_clause_id' => $memo->serviceContract->penaltyClauses->first()->id,
                'proposed_amount' => 100,
            ]];
        }
        $url = route('sdm-memos.workflow.store', $memo);
        $this->actingAs($lineManager)->post($url, $forward)->assertSessionHasNoErrors();
        $memo->refresh();

        if ($afterScrutiny) {
            $step = $memo->workflowSteps()->where('stage', WorkflowStepType::AmCmcToDgm->value)->sole();
            $memo->workflowSteps()->where('sequence', '<', $step->sequence)->where('decision', 'pending')
                ->update(['decision' => 'forwarded', 'acted_at' => now()]);
            $memo->update([
                'current_workflow_step_id' => $step->id,
                'cmc_staff_id' => $memo->workflowSteps()->where('stage', WorkflowStepType::CmcAssessment->value)->sole()->assigned_to,
            ]);
        }

        $amCmc = $version === 2 ? $memo->currentWorkflowStep->assignee : $memo->approvals()
            ->where('role', WorkflowStage::OperationsManager->value)->sole()->assignee;
        $lineStep = $version === 2 ? $memo->lineReviewWorkflowStep : $memo->lineManagerApproval;
        $lineStep->update(['assigned_to' => $this->user(UserRole::AssistantManager)->id]);
        $remarks = 'Please verify the incident evidence and send the SDM again.';
        if ($version === 2) {
            $memo->workflowSteps()->whereIn('stage', [
                WorkflowStepType::AmCmcToScrutiny->value, WorkflowStepType::CmcAssessment->value,
            ])->update(['remarks' => 'Private CMC review remarks.']);
        }

        $this->actingAs($amCmc)->get(route('sdm-memos.show', $memo))
            ->assertOk()->assertSee('Revert to AM/Manager (Line)');
        $this->post($url, ['action' => 'return_to_line'])->assertSessionHasErrors('remarks');
        $this->actingAs($this->user(UserRole::ManagerOperations))
            ->post($url, ['action' => 'return_to_line', 'remarks' => $remarks])->assertForbidden();
        $this->actingAs($amCmc)->post($url, ['action' => 'return_to_line', 'remarks' => $remarks])
            ->assertRedirectToRoute('sdm-memos.index', ['category' => $afterScrutiny ? 'processed_by_cmc' : 'received_from_lines'])
            ->assertSessionHas('status', 'SDM reverted to AM/Manager (Line).');

        $memo->refresh();
        $pending = $version === 2 ? $memo->currentWorkflowStep : $memo->lineManagerApproval;
        $this->assertSame($lineManager->id, $pending->assigned_to);
        $this->assertSame('pending', $pending->decision);
        $this->assertSame($version === 2 ? WorkflowStepType::LineReview : WorkflowStage::LineManager,
            $version === 2 ? $pending->stage : $memo->current_stage);
        if ($version === 2) {
            $this->assertSame('forwarded', $lineStep->fresh()->decision);
            $this->assertSame($lineManager->id, $lineStep->fresh()->acted_by);
            $this->assertNull($memo->cmc_staff_id);
        }
        $audit = $memo->auditLogs()->where('event', 'memo.workflow.return')->sole();
        $this->assertSame($amCmc->id, $audit->actor_id);
        $this->assertSame($lineManager->id, $audit->after_values['returned_to']);
        $this->assertSame($remarks, $audit->after_values['remarks']);

        $this->actingAs($lineManager)->get(route('sdm-memos.index', ['category' => 'pending']))
            ->assertOk()->assertSee($memo->serial_number);
        $response = $this->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertSee('Reason for reversion:')->assertSee($remarks)->assertSee($amCmc->name);
        if ($afterScrutiny) {
            $response->assertSee('Private CMC review remarks.');
            $this->actingAs($this->user(UserRole::AssistantManager))->get(route('sdm-memos.show', $memo))
                ->assertOk()->assertDontSee('Private CMC review remarks.');
        } else {
            $response->assertDontSee('Private CMC review remarks.');
        }
        $this->actingAs($memo->creator)->get(route('sdm-memos.show', $memo))
            ->assertOk()->assertDontSee($remarks);
        $this->actingAs($lineManager);
        if ($version === 2) {
            $response->assertViewHas('workflowRemarks', fn ($entries): bool => collect($entries)
                ->where('remarks', $remarks)->count() === 1);
            $response->assertViewHas('timelineSteps', fn ($steps): bool => $steps->every(fn ($step): bool => in_array(
                $step->stage, [WorkflowStepType::StationManager, WorkflowStepType::LineReview], true,
            )));
        }
        $this->post($url, $forward)->assertSessionHasNoErrors();
        $this->get(route('sdm-memos.index'))->assertOk()->assertDontSee('Reason for reversion:')->assertDontSee($remarks);
        $this->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertDontSee('Reason for reversion:')->assertSee($remarks);
        if ($version === 1) {
            $history = $this->get(route('sdm-memos.show', $memo))->assertOk()->viewData('legacyTimelineHistory');
            $this->assertSame([
                WorkflowStage::StationManager, WorkflowStage::LineManager,
                WorkflowStage::LineManager,
            ], $history->pluck('role')->all());
        }

        $memo->refresh();
        $this->assertSame($version === 2 ? WorkflowStepType::AmCmcToScrutiny : WorkflowStage::OperationsManager,
            $version === 2 ? $memo->currentWorkflowStep->stage : $memo->current_stage);
        $receivedQueue = route('sdm-memos.index', ['category' => 'received_from_lines']);
        $receiver = $version === 2 ? $memo->currentWorkflowStep->assignee : $amCmc;
        $this->actingAs($receiver)->get($receivedQueue)
            ->assertOk()->assertSee($memo->serial_number);
        if ($version === 2) {
            $this->actingAs($memo->currentWorkflowStep->assignee)->post($url, ['action' => 'forward'])->assertSessionHasNoErrors();
            $this->assertSame(WorkflowStepType::CmcAssignment, $memo->fresh()->currentWorkflowStep->stage);
            $this->get($receivedQueue)->assertOk()->assertDontSee($memo->serial_number);
            $this->get(route('sdm-memos.index', ['category' => 'received_from_lines', 'received_tab' => 'processed']))
                ->assertOk()->assertSee($memo->serial_number);
            $this->actingAs($memo->fresh()->currentWorkflowStep->assignee)
                ->get(route('sdm-memos.index', ['category' => 'pending_cmc_staff_assignment']))
                ->assertOk()->assertSee($memo->serial_number);
            $this->actingAs($amCmc);
            $this->post($url, ['action' => 'return_to_line', 'remarks' => $remarks])->assertForbidden();
        }
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_station_manager_receiving_a_nested_revert_sees_all_remarks_but_no_cmc_actions(int $version): void
    {
        [$memo, $sm, $am] = $this->memoWithLineManager($version);
        $relation = $version === 2 ? $memo->workflowSteps() : $memo->approvals();
        $relation->where('sequence', 1)->update(['remarks' => 'Original station remark.']);
        $url = route('sdm-memos.workflow.store', $memo);
        $forward = ['action' => 'forward', 'remarks' => 'Original line remark.'];
        if ($version === 2) {
            $forward['items'] = [['contract_penalty_clause_id' => $memo->serviceContract->penaltyClauses->first()->id, 'proposed_amount' => 100]];
        }
        $this->actingAs($am)->post($url, $forward)->assertSessionHasNoErrors();
        $cmc = $version === 2 ? $memo->fresh()->currentWorkflowStep->assignee
            : $memo->approvals()->where('role', WorkflowStage::OperationsManager->value)->sole()->assignee;
        $this->actingAs($cmc)->post($url, ['action' => 'return_to_line', 'remarks' => 'CMC remark <recheck evidence>.'])
            ->assertSessionHasNoErrors();
        $this->actingAs($am)->post($url, ['action' => 'return', 'remarks' => 'Line return remark.'])
            ->assertSessionHasNoErrors();

        $response = $this->actingAs($sm)->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertSee(['Original station remark.', 'Original line remark.', 'CMC remark <recheck evidence>.', 'Line return remark.'])
            ->assertDontSee('CMC remark <recheck evidence>.', false);
        $history = $response->viewData($version === 2 ? 'timelineSteps' : 'legacyTimelineHistory');
        $this->assertNotContains($version === 2 ? WorkflowStepType::AmCmcToScrutiny : WorkflowStage::OperationsManager,
            $history->pluck($version === 2 ? 'stage' : 'role')->all());
        $this->actingAs($memo->creator)->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertDontSee(['Original line remark.', 'CMC remark <recheck evidence>.', 'Line return remark.']);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_assigned_am_line_reverts_to_the_sm_who_forwarded_and_the_sm_can_resend(int $version): void
    {
        [$memo, $sm, $am] = $this->memoWithLineManager($version);

        $this->actingAs($am)->get(route('sdm-memos.show', $memo))
            ->assertOk()->assertSee('Revert to SM')->assertSee('Revert remark (mandatory)');

        $this->actingAs($am)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'return',
            'remarks' => 'Please correct the incident details.',
        ])->assertRedirectToRoute('sdm-memos.index', ['category' => 'pending'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'SDM workflow updated.');

        $memo->refresh();
        $pending = $version === 2 ? $memo->currentWorkflowStep : $memo->stationManagerApproval;
        $this->assertSame($sm->id, $pending->assigned_to);
        $this->assertSame('pending', $pending->decision);
        $this->assertSame($version === 2 ? MemoStatus::AwaitingStationManager : MemoStatus::Submitted, $memo->status);
        $this->assertTrue($sm->can('update', $memo));
        $audit = $memo->auditLogs()->where('event', 'memo.workflow.return')->sole();
        $this->assertSame($am->id, $audit->actor_id);
        $this->assertSame($sm->id, $audit->after_values['returned_to']);
        $this->assertSame('Please correct the incident details.', $audit->after_values['remarks']);

        $this->actingAs($sm)->get(route('sdm-memos.index', ['category' => 'pending']))
            ->assertOk()->assertSee($memo->serial_number)->assertSee('Reason for reversion:')->assertSee('Please correct the incident details.');
        $this->get(route('sdm-memos.index', ['status' => 'reverted_by_am']))
            ->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->getCollection()->modelKeys() === [$memo->id]);
        $this->actingAs($sm)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'forward',
            'forward_to_employee_number' => $am->employee_number,
        ])->assertSessionHasNoErrors();

        $this->get(route('sdm-memos.index'))->assertOk()->assertDontSee('Reason for reversion:')->assertDontSee('Please correct the incident details.');
        $this->get(route('sdm-memos.index', ['status' => 'reverted_by_am']))
            ->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->isEmpty());

        $memo->refresh();
        $pending = $version === 2 ? $memo->currentWorkflowStep : $memo->lineManagerApproval;
        $this->assertSame($am->id, $pending->assigned_to);
        $this->assertSame('pending', $pending->decision);
        if ($version === 2) {
            $this->assertSame(WorkflowStepType::LineReview, $pending->stage);
            $this->assertSame(1, $memo->workflowSteps()->where('decision', 'returned')->count());
            $this->assertSame(WorkflowStepType::AmCmcToScrutiny, $memo->workflowSteps()->where('sequence', '>', $pending->sequence)->first()->stage);
        }

        $this->actingAs($am)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'forward',
            ...($version === 2 ? ['items' => [[
                'contract_penalty_clause_id' => $memo->serviceContract->penaltyClauses->first()->id,
                'proposed_amount' => 100,
            ]]] : []),
        ])->assertSessionHasNoErrors();
        $memo->refresh();
        $this->assertSame($version === 2 ? WorkflowStepType::AmCmcToScrutiny : WorkflowStage::OperationsManager,
            $version === 2 ? $memo->currentWorkflowStep->stage : $memo->current_stage);
        $this->actingAs($am)->get(route('sdm-memos.index'))
            ->assertOk()->assertDontSee('Please correct the incident details.');
        if ($version === 2) {
            $this->assertSame($sm->id, $memo->stationManagerWorkflowStep?->acted_by);
        }
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_revert_requires_a_nonblank_remark_without_changing_the_workflow(int $version): void
    {
        [$memo, , $am] = $this->memoWithLineManager($version);

        $this->actingAs($am)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'return', 'remarks' => '   ',
        ])->assertSessionHasErrors(['remarks' => 'The remarks field is required.']);

        $this->assertSame($memo->status, $memo->fresh()->status);
        $this->assertSame(0, $memo->auditLogs()->where('event', 'memo.workflow.return')->count());
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_another_am_cannot_revert_the_memo(int $version): void
    {
        [$memo] = $this->memoWithLineManager($version);
        $otherAm = $this->user(UserRole::AssistantManager);

        $this->actingAs($otherAm)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'return', 'remarks' => 'Not assigned to me.',
        ])->assertForbidden();
        $this->assertSame($memo->status, $memo->fresh()->status);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_revert_does_not_route_to_a_different_sm_when_the_sender_is_disabled(int $version): void
    {
        [$memo, $sm, $am] = $this->memoWithLineManager($version);
        $sm->update(['is_enabled' => false]);

        $this->actingAs($am)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'return', 'remarks' => 'Correct the details.',
        ])->assertSessionHasErrors(['action' => 'The Station Manager who sent this SDM must be enabled before it can be reverted.']);

        $this->assertSame($memo->status, $memo->fresh()->status);
        $this->assertSame(0, $memo->auditLogs()->where('event', 'memo.workflow.return')->count());
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_view_all_shows_the_latest_revert_remark_below_the_number_at_every_level(int $version): void
    {
        [$memo, $sm, $am] = $this->memoWithLineManager($version);
        $remark = 'Correct <script>alert(1)</script> incident details.';
        $this->actingAs($am)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'return', 'remarks' => 'Earlier remark.',
        ])->assertSessionHasNoErrors();
        $this->actingAs($sm)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'forward', 'forward_to_employee_number' => $am->employee_number,
        ])->assertSessionHasNoErrors();
        $this->actingAs($am)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'return', 'remarks' => $remark,
        ])->assertSessionHasNoErrors();

        foreach (UserRole::cases() as $role) {
            $viewer = match ($role) {
                UserRole::Station => $memo->creator,
                UserRole::StationManager => $sm,
                default => $this->user($role),
            };
            $response = $this->actingAs($viewer)->get(route('sdm-memos.index'));

            if ($role === UserRole::DgmAft) {
                $response->assertForbidden();

                continue;
            }

            $response->assertOk();

            if ($role === UserRole::Aft) {
                $response->assertDontSee($memo->serial_number)->assertDontSee(e($remark), false);

                continue;
            }

            if ($role === UserRole::Station) {
                $response->assertSee($memo->serial_number)->assertDontSee(e($remark), false)
                    ->assertDontSee('Reason for reversion:');

                continue;
            }

            $response
                ->assertSeeInOrder([$memo->serial_number, 'Reason for reversion:', e($remark)], false)
                ->assertSee('aria-label="Reverted SDM"', false)
                ->assertDontSee($remark, false)
                ->assertDontSee('Earlier remark.');
        }
    }

    public function test_legacy_revert_and_forward_remarks_remain_visible_after_resending(): void
    {
        [$memo, $sm, $am] = $this->memoWithLineManager(1);
        $memo->stationManagerApproval->update(['remarks' => 'Initial forwarding remark.']);
        $url = route('sdm-memos.workflow.store', $memo);

        foreach (['First revert remark.', 'Second revert remark.'] as $remarks) {
            $this->actingAs($am)->post($url, ['action' => 'return', 'remarks' => $remarks])
                ->assertSessionHasNoErrors()->assertRedirect();
            $this->actingAs($sm)->post($url, [
                'action' => 'forward',
                'forward_to_employee_number' => $am->employee_number,
                'remarks' => 'Resent after correction.',
            ])->assertSessionHasNoErrors()->assertRedirect();
        }

        $this->get(route('sdm-memos.show', $memo))
            ->assertOk()
            ->assertSee(['Initial forwarding remark.', 'First revert remark.', 'Second revert remark.', 'Resent after correction.'])
            ->assertSeeInOrder(['Approval history', 'Initial forwarding remark.', 'First revert remark.', 'Resent after correction.', 'Second revert remark.', 'Resent after correction.']);

        $this->actingAs($memo->creator)->get(route('sdm-memos.show', $memo))
            ->assertOk()
            ->assertSee('Initial forwarding remark.')
            ->assertDontSee('First revert remark.');
    }

    public function test_legacy_history_orders_nested_returns_and_resends_even_in_the_same_second(): void
    {
        $this->freezeTime();
        [$memo, $sm, $am] = $this->memoWithLineManager(1);
        $memo->stationManagerApproval->update(['remarks' => 'Original SM forward.', 'signer_name' => $sm->name]);
        $url = route('sdm-memos.workflow.store', $memo);
        $this->actingAs($am)->post($url, ['action' => 'forward', 'remarks' => 'Original line forward.'])->assertSessionHasNoErrors();
        $cmc = $memo->fresh()->approvals()->where('role', WorkflowStage::OperationsManager->value)->sole()->assignee;
        $this->actingAs($cmc)->post($url, ['action' => 'return_to_line', 'remarks' => 'CMC return to line.'])->assertSessionHasNoErrors();
        $this->actingAs($am)->post($url, ['action' => 'return', 'remarks' => 'Line return to SM.'])->assertSessionHasNoErrors();
        $this->actingAs($sm)->post($url, [
            'action' => 'forward', 'forward_to_employee_number' => $am->employee_number, 'remarks' => 'SM resend.',
        ])->assertSessionHasNoErrors();
        $this->actingAs($am)->post($url, ['action' => 'forward', 'remarks' => 'Line resend.'])->assertSessionHasNoErrors();

        $response = $this->get(route('sdm-memos.show', $memo))->assertOk();

        $history = $response->viewData('legacyTimelineHistory');
        $this->assertSame([
            'Original SM forward.', 'Original line forward.', 'Line return to SM.',
            'SM resend.', 'Line resend.',
        ], $history->pluck('remarks')->all());
        foreach ($history->whereNotNull('acted_at') as $entry) {
            $this->assertSame(now()->format('d-m-Y H:i'), $entry->acted_at->format('d-m-Y H:i'));
        }
    }

    public function test_cmc_staff_show_page_labels_the_revert_to_sm_cmc_button(): void
    {
        [$memo] = $this->memoWithLineManager(2);
        $step = $memo->workflowSteps()->where('stage', WorkflowStepType::CmcAssessment->value)->sole();
        $memo->update([
            'status' => MemoStatus::CmcScrutiny,
            'current_workflow_step_id' => $step->id,
            'cmc_staff_id' => $step->assigned_to,
        ]);

        $response = $this->actingAs($step->assignee)->get(route('sdm-memos.show', $memo))->assertOk();

        $document = new \DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $buttons = $xpath->query('//button[@aria-controls="revert-return_to_cmc_sm-memo-'.$memo->id.'"]');
        $this->assertCount(1, $buttons);
        $this->assertSame('Revert to SM CMC', trim($buttons->item(0)->textContent));
    }

    #[TestWith(['line_penalty_review', 'return', 'Station Manager (Line) – Review (Reverted)'])]
    #[TestWith(['am_cmc_to_scrutiny', 'return_to_line', 'AM/Manager (Line) – Review (Reverted)'])]
    #[TestWith(['cmc_assessment', 'return_to_cmc_sm', 'SM CMC – Review (Reverted)'])]
    #[TestWith(['cmc_verification', 'return', 'CMC Staff – Review and Assessment (Reverted)'])]
    #[TestWith(['am_cmc_to_dgm', 'return', 'SM CMC – Assessment Verification (Reverted)'])]
    #[TestWith(['am_cmc_to_dgm', 'return_to_line', 'AM/Manager (Line) – Review (Reverted)'])]
    #[TestWith(['dgm_cmc_approval', 'return', 'AM/Manager CMC – Final Review (Reverted)'])]
    public function test_revert_remarks_clear_on_the_next_handoff_at_every_level_and_remain_in_the_timeline(string $stage, string $action, string $stageLabel): void
    {
        $this->freezeTime();
        [$memo] = $this->memoWithLineManager(2);
        $step = $memo->workflowSteps()->where('stage', $stage)->sole();
        foreach ($memo->workflowSteps()->where('sequence', '<', $step->sequence)->get() as $previous) {
            $previous->update([
                'decision' => 'forwarded', 'acted_by' => $previous->assigned_to,
                'actor_name' => $previous->assigned_name, 'acted_at' => now(),
                'remarks' => 'Earlier review remark '.$previous->sequence.'.',
            ]);
        }
        $staffId = $memo->workflowSteps()->where('stage', WorkflowStepType::CmcAssessment->value)->sole()->assigned_to;
        $memo->update(['current_workflow_step_id' => $step->id, 'cmc_staff_id' => $staffId]);
        $url = route('sdm-memos.workflow.store', $memo);
        $remark = 'Recheck <evidence> before forwarding.';

        $this->actingAs($step->assignee)->post($url, ['action' => $action, 'remarks' => $remark])
            ->assertSessionHasNoErrors()->assertRedirect();

        $pending = $memo->fresh()->currentWorkflowStep;
        $list = $this->actingAs($pending->assignee)->get(route('sdm-memos.index'))->assertOk()->assertSee($stageLabel);
        $list->assertSee('Reason for reversion:')->assertSee($remark)->assertDontSee($remark, false);
        $response = $this->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertSee($stageLabel)
            ->assertSee('Earlier review remark 1.')
            ->assertViewHas('workflowRemarks', fn ($remarks): bool => count($remarks) === $step->sequence);
        $hideCmcAction = $pending->stage === WorkflowStepType::LineReview;
        $response->assertViewHas('timelineSteps', fn ($steps): bool => $steps->contains('id', $step->id) !== $hideCmcAction);

        $forward = ['action' => 'forward'];
        if ($pending->stage === WorkflowStepType::StationManager) {
            $forward['forward_to_employee_number'] = $step->assignee->employee_number;
        } elseif ($pending->stage === WorkflowStepType::CmcAssignment) {
            $forward = ['action' => 'assign', 'cmc_staff_id' => $staffId];
        } elseif (in_array($pending->stage, [WorkflowStepType::LineReview, WorkflowStepType::CmcAssessment], true)) {
            $forward['items'] = [['contract_penalty_clause_id' => $memo->serviceContract->penaltyClauses->first()->id, 'proposed_amount' => 100]];
            $forward['proposed_total'] = 100;
            $forward['negative_points'] = 1;
            $forward['staff_action'] = 'warning';
        }
        $this->post($url, $forward)->assertSessionHasNoErrors()->assertRedirect();

        $this->get(route('sdm-memos.index'))->assertOk()->assertDontSee('Reason for reversion:')->assertDontSee($remark);
        $response = $this->get(route('sdm-memos.show', $memo))->assertOk()->assertDontSee('(Reverted)');
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $returned = $xpath->query('//li[@data-timeline-state="returned"]');
        $this->assertCount($hideCmcAction ? 0 : 1, $returned);
        $response->assertSee($remark);
        if (! $hideCmcAction) {
            $this->assertStringContainsString($remark, $returned->item(0)->textContent);
            $this->assertStringContainsString($step->assignee->name, $returned->item(0)->textContent);
        }
        $this->assertDatabaseHas('memo_workflow_steps', ['id' => $step->id, 'decision' => 'returned', 'remarks' => $remark]);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_reverted_reviews_preserve_saved_discrepancies_amounts_and_inputs_until_manual_removal(bool $afterScrutiny): void
    {
        [$memo, $sm, $am] = $this->memoWithLineManager(2);
        $memo->deficiencies()->create(['type' => DeficiencyType::DressCode->value]);
        $this->actingAs($sm)->post(route('sdm-memos.update', $memo), [
            'service_type' => SdmType::Cfs->value,
            'contractor_id' => $memo->contractor_id,
            'incident_date' => $memo->incident_date->toDateString(),
            'incident_time' => '10:30',
            'staff_name' => 'Staff corrected by SM',
            'employee_number' => 'OUT-SM-CORRECTED',
            'outsourced_staff_acknowledged' => '1',
            'deficiencies' => [DeficiencyType::MobilePhoneOnDuty->value],
            'deficiency_remarks' => [DeficiencyType::MobilePhoneOnDuty->value => 'Mobile phone observed by SM.'],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $clauses = $memo->serviceContract->penaltyClauses->keyBy('serial_number');
        $smClause = $clauses[2];
        $addedClause = $clauses[3];
        $calculatedClause = $clauses[10];
        $showUrl = route('sdm-memos.show', $memo);
        $workflowUrl = route('sdm-memos.workflow.store', $memo);
        $this->actingAs($am)->get($showUrl)->assertOk()
            ->assertSee("x-data='memoAssessment([\"{$smClause->id}\"])'", false);
        $items = [
            ['contract_penalty_clause_id' => $addedClause->id, 'proposed_amount' => '125', 'justification' => 'Added by AM.'],
            ['contract_penalty_clause_id' => $calculatedClause->id, 'proposed_amount' => '6000',
                'calculation_inputs' => ['days' => '2', 'workers' => '3'], 'justification' => 'Short deployment checked by AM.'],
        ];
        $this->post($workflowUrl, ['action' => 'forward', 'items' => $items])
            ->assertRedirect()->assertSessionHasNoErrors();
        $firstAssessment = $memo->assessments()->sole();
        $cmc = $memo->fresh()->currentWorkflowStep->assignee;

        if ($afterScrutiny) {
            $this->actingAs($cmc)->post($workflowUrl, ['action' => 'forward'])->assertSessionHasNoErrors();
            $memo->refresh();
            $cmcSm = $memo->currentWorkflowStep->assignee;
            $staff = $memo->workflowSteps()->where('stage', WorkflowStepType::CmcAssessment->value)->sole()->assignee;
            $this->actingAs($cmcSm)->post($workflowUrl, ['action' => 'assign', 'cmc_staff_id' => $staff->id])
                ->assertSessionHasNoErrors();
            $items[0]['proposed_amount'] = '75';
            $items[0]['justification'] = 'Revised by CMC Staff.';
            $this->actingAs($staff)->post($workflowUrl, [
                'action' => 'forward', 'items' => $items, 'proposed_total' => '6075',
                'negative_points' => 7, 'staff_action' => 'warning',
            ])->assertRedirect()->assertSessionHasNoErrors();
            $this->actingAs($memo->fresh()->currentWorkflowStep->assignee)
                ->post($workflowUrl, ['action' => 'forward'])->assertSessionHasNoErrors();
        }

        for ($round = 0; $round < 2; $round++) {
            $cmc = $memo->fresh()->currentWorkflowStep->assignee;
            $this->actingAs($cmc)->post($workflowUrl, [
                'action' => 'return_to_line', 'remarks' => 'Please recheck and resend.',
            ])->assertRedirect()->assertSessionHasNoErrors();
            $response = $this->actingAs($am)->get($showUrl)->assertOk();
            $this->assertSame(
                [$addedClause->id, $calculatedClause->id],
                $response->viewData('lineReviewPenaltyPrefillItems')->keys()->all(),
            );
            $response->assertSee("x-data='memoAssessment([\"{$addedClause->id}\",\"{$calculatedClause->id}\"])'", false);
            $document = new \DOMDocument;
            @$document->loadHTML($response->getContent());
            $xpath = new \DOMXPath($document);
            $this->assertSame($round === 0 ? '125' : $items[0]['proposed_amount'], $xpath->evaluate('string(//input[@name="items[2][proposed_amount]"]/@value)'));
            $this->assertSame($round === 0 ? 'Added by AM.' : $items[0]['justification'], $xpath->evaluate('string(//textarea[@name="items[2][justification]"])'));
            $this->assertSame('2', $xpath->evaluate('string(//input[@name="items[9][calculation_inputs][days]"]/@value)'));
            $this->assertSame('3', $xpath->evaluate('string(//input[@name="items[9][calculation_inputs][workers]"]/@value)'));
            $this->post($workflowUrl, ['action' => 'forward', 'items' => $items])
                ->assertRedirect()->assertSessionHasNoErrors();
            $cmc = $memo->fresh()->currentWorkflowStep->assignee;
            $latest = $memo->assessments()->reorder('version', 'desc')->firstOrFail();
            $this->assertSame([$addedClause->id, $calculatedClause->id], $latest->items->pluck('contract_penalty_clause_id')->all());
            $this->assertSame($items[0]['proposed_amount'].'.00', $latest->items->first()->proposed_amount);
            $this->assertSame($items[0]['justification'], $latest->items->first()->justification);
            $this->assertSame(['days' => '2', 'workers' => '3'], $latest->items->last()->calculation_inputs);
            $this->assertDatabaseHas('audit_logs', [
                'auditable_id' => $memo->id, 'actor_id' => $am->id, 'event' => 'memo.assessment.created',
            ]);
        }

        $this->actingAs($cmc)->post($workflowUrl, ['action' => 'return_to_line', 'remarks' => 'Final review.'])
            ->assertSessionHasNoErrors();
        $this->actingAs($am)->post($workflowUrl, ['action' => 'forward', 'items' => [$items[0]]])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($cmc)->post($workflowUrl, ['action' => 'return_to_line', 'remarks' => 'Confirm the removal.'])
            ->assertSessionHasNoErrors();
        $this->actingAs($am)->get($showUrl)->assertOk()
            ->assertSee("x-data='memoAssessment([\"{$addedClause->id}\"])'", false);
        $this->assertSame(2, $firstAssessment->items()->count());
        $this->assertDatabaseHas('memo_deficiencies', [
            'memo_id' => $memo->id, 'type' => DeficiencyType::MobilePhoneOnDuty->value, 'remarks' => 'Mobile phone observed by SM.',
        ]);
        $this->assertDatabaseMissing('memo_deficiencies', ['memo_id' => $memo->id, 'type' => DeficiencyType::DressCode->value]);
        $this->assertDatabaseHas('service_deficiency_memos', [
            'id' => $memo->id, 'staff_name' => 'Staff corrected by SM', 'employee_number' => 'OUT-SM-CORRECTED',
        ]);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_sm_can_add_and_remove_discrepancies_after_revert_and_every_role_sees_the_saved_selection(int $version): void
    {
        [$memo, $sm, $am] = $this->memoWithLineManager($version);
        $memo->deficiencies()->create(['type' => DeficiencyType::DressCode->value]);
        $workflowUrl = route('sdm-memos.workflow.store', $memo);
        $this->actingAs($am)->post($workflowUrl, ['action' => 'return', 'remarks' => 'Correct the discrepancies.'])
            ->assertSessionHasNoErrors();

        $this->actingAs($sm)->post(route('sdm-memos.update', $memo), $this->discrepancyEditData($memo))
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('memo_deficiencies', ['memo_id' => $memo->id, 'type' => DeficiencyType::DressCode->value]);
        $this->assertDatabaseHas('memo_deficiencies', [
            'memo_id' => $memo->id, 'type' => DeficiencyType::MobilePhoneOnDuty->value, 'remarks' => 'Observed after rechecking.',
        ]);
        $this->get(route('sdm-memos.edit', $memo))->assertOk()
            ->assertSee('data-selected-deficiencies=\'["mobile_phone_on_duty"]\'', false);
        $this->post($workflowUrl, ['action' => 'forward', 'forward_to_employee_number' => $am->employee_number])
            ->assertSessionHasNoErrors();

        foreach ([$sm, $am, $memo->creator, $this->user(UserRole::ManagerOperations),
            $this->user(UserRole::CmcTeamLead), $this->user(UserRole::CmcStaff),
            $this->user(UserRole::DeputyGeneralManager), $this->user(UserRole::Administrator)] as $viewer) {
            $response = $this->actingAs($viewer)->get(route('sdm-memos.show', $memo))->assertOk();
            $this->assertSame([DeficiencyType::MobilePhoneOnDuty->value], $response->viewData('deficiencyLabels')->keys()->all());
            $this->actingAs($viewer)->get(route('sdm-memos.index'))->assertOk()
                ->assertViewHas('memos', fn ($memos): bool => collect($memos instanceof Paginator ? $memos->items() : $memos)->contains(
                    fn ($row): bool => $row->id === $memo->id
                        && $row->deficiencyLabels()->keys()->all() === [DeficiencyType::MobilePhoneOnDuty->value],
                ));
        }
    }

    public function test_sm_discrepancy_changes_after_an_assessment_reach_the_next_review_without_erasing_reviewer_changes(): void
    {
        $this->freezeTime();
        [$memo, $sm, $am] = $this->memoWithLineManager(2);
        $memo->deficiencies()->createMany([
            ['type' => DeficiencyType::DressCode->value],
            ['type' => DeficiencyType::Misbehavior->value],
        ]);
        $clauses = $memo->serviceContract->penaltyClauses->keyBy('serial_number');
        $workflowUrl = route('sdm-memos.workflow.store', $memo);
        // AM removes clause 5 and adds clause 3 independently of the recorded deficiencies.
        $this->actingAs($am)->post($workflowUrl, ['action' => 'forward', 'items' => [
            ['contract_penalty_clause_id' => $clauses[1]->id, 'proposed_amount' => 100],
            ['contract_penalty_clause_id' => $clauses[3]->id, 'proposed_amount' => 75, 'justification' => 'Added by AM.'],
        ]])->assertSessionHasNoErrors();
        $original = $memo->assessments()->sole();
        $cmc = $memo->fresh()->currentWorkflowStep->assignee;
        $this->actingAs($cmc)->post($workflowUrl, ['action' => 'return_to_line', 'remarks' => 'Recheck at station.'])
            ->assertSessionHasNoErrors();
        $this->actingAs($am)->post($workflowUrl, ['action' => 'return', 'remarks' => 'SM to correct discrepancies.'])
            ->assertSessionHasNoErrors();
        $this->actingAs($sm)->post(route('sdm-memos.update', $memo), $this->discrepancyEditData($memo, [
            DeficiencyType::MobilePhoneOnDuty->value, DeficiencyType::Misbehavior->value,
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $this->post(route('sdm-memos.update', $memo), $this->discrepancyEditData($memo, [
            DeficiencyType::MobilePhoneOnDuty->value, DeficiencyType::Misbehavior->value,
        ]))->assertRedirect()->assertSessionHasNoErrors();
        $this->post($workflowUrl, ['action' => 'forward', 'forward_to_employee_number' => $am->employee_number])
            ->assertSessionHasNoErrors();

        $response = $this->actingAs($am)->get(route('sdm-memos.show', $memo))->assertOk();
        $prefill = $response->viewData('lineReviewPenaltyPrefillItems');
        $this->assertEqualsCanonicalizing([$clauses[2]->id, $clauses[3]->id], $prefill->keys()->all());
        $this->assertSame('75.00', $prefill[$clauses[3]->id]['proposed_amount']);
        $this->assertSame('Added by AM.', $prefill[$clauses[3]->id]['justification']);
        $this->assertSame('200', $prefill[$clauses[2]->id]['proposed_amount']);
        $this->post($workflowUrl, ['action' => 'forward', 'items' => $prefill->values()->all()])
            ->assertSessionHasNoErrors();
        $latest = $memo->fresh()->latestAssessment;
        $this->assertEqualsCanonicalizing([$clauses[2]->id, $clauses[3]->id], $latest->items->pluck('contract_penalty_clause_id')->all());
        $this->assertSame('275.00', $latest->proposed_total);
        $this->assertSame([$clauses[1]->id, $clauses[3]->id], $original->items->pluck('contract_penalty_clause_id')->all());

        $this->actingAs($cmc)->post($workflowUrl, ['action' => 'forward'])->assertSessionHasNoErrors();
        $cmcSm = $memo->fresh()->currentWorkflowStep->assignee;
        $this->actingAs($cmcSm)->post($workflowUrl, ['action' => 'verify'])->assertSessionHasNoErrors();
        $this->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertSee('memoAssessment('.$latest->items->pluck('contract_penalty_clause_id')->map(fn ($id) => (string) $id)->toJson().')', false);
        $this->post($workflowUrl, ['action' => 'forward', 'items' => $prefill->values()->all(),
            'proposed_total' => 275, 'negative_points' => 2, 'staff_action' => 'warning',
        ])->assertSessionHasNoErrors();
        $this->assertSame('275.00', $memo->fresh()->latestAssessment->proposed_total);
    }

    public function test_removing_all_review_discrepancies_does_not_restore_the_saved_selection_after_validation_fails(): void
    {
        [$memo, , $am] = $this->memoWithLineManager(2);
        $memo->deficiencies()->create(['type' => DeficiencyType::DressCode->value]);
        $showUrl = route('sdm-memos.show', $memo);

        $this->actingAs($am)->from($showUrl)->post(route('sdm-memos.workflow.store', $memo), ['action' => 'forward'])
            ->assertRedirect($showUrl)->assertSessionHasErrors('items');

        $this->get($showUrl)->assertOk()->assertSee("x-data='memoAssessment([])'", false);
        $this->assertDatabaseCount('memo_assessments', 0);
    }

    #[TestWith([UserRole::CmcStaff])]
    #[TestWith([UserRole::CmcTeamLead])]
    public function test_cmc_reviewers_can_replace_discrepancies_after_revert_and_the_latest_selection_survives_another_revert(UserRole $role): void
    {
        [$memo, , $am] = $this->memoWithLineManager(2);
        $memo->deficiencies()->create(['type' => DeficiencyType::DressCode->value]);
        $clauses = $memo->serviceContract->penaltyClauses->keyBy('serial_number');
        $url = route('sdm-memos.workflow.store', $memo);
        $showUrl = route('sdm-memos.show', $memo);
        $this->actingAs($am)->post($url, ['action' => 'forward', 'items' => [
            ['contract_penalty_clause_id' => $clauses[1]->id, 'proposed_amount' => 100],
        ]])->assertSessionHasNoErrors();
        $this->actingAs($memo->fresh()->currentWorkflowStep->assignee)->post($url, ['action' => 'forward'])
            ->assertSessionHasNoErrors();
        $cmcSm = $memo->fresh()->currentWorkflowStep->assignee;
        $staff = $memo->workflowSteps()->where('stage', WorkflowStepType::CmcAssessment)->sole()->assignee;
        $this->actingAs($cmcSm)->post($url, $role === UserRole::CmcStaff
            ? ['action' => 'assign', 'cmc_staff_id' => $staff->id]
            : ['action' => 'verify'])->assertSessionHasNoErrors();
        $reviewer = $memo->fresh()->currentWorkflowStep->assignee;

        foreach ([2, 3] as $serial) {
            $this->actingAs($reviewer)->post($url, ['action' => 'forward', 'items' => [
                ['contract_penalty_clause_id' => $clauses[$serial]->id, 'proposed_amount' => 125, 'justification' => 'Rechecked selection.'],
            ], 'proposed_total' => 125, 'negative_points' => 3, 'staff_action' => 'warning'])
                ->assertRedirect()->assertSessionHasNoErrors();
            $latest = $memo->fresh()->latestAssessment;
            $this->assertSame([$clauses[$serial]->id], $latest->items->pluck('contract_penalty_clause_id')->all());
            $this->assertSame('125.00', $latest->proposed_total);
            $this->assertDatabaseHas('audit_logs', ['auditable_id' => $memo->id,
                'event' => 'memo.assessment.created', 'actor_id' => $reviewer->id]);
            $this->actingAs($memo->fresh()->currentWorkflowStep->assignee)
                ->post($url, [
                    'action' => $role === UserRole::CmcTeamLead ? 'return_to_cmc_manager' : 'return',
                    'remarks' => 'Recheck the proposal.',
                ])
                ->assertRedirect()->assertSessionHasNoErrors();
            if ($role === UserRole::CmcTeamLead) {
                $this->assertSame(WorkflowStepType::AmCmcToScrutiny, $memo->fresh()->currentWorkflowStep->stage);
                $this->actingAs($memo->fresh()->currentWorkflowStep->assignee)
                    ->post($url, ['action' => 'forward'])->assertRedirect()->assertSessionHasNoErrors();
                $reviewer = $memo->fresh()->currentWorkflowStep->assignee;
                $this->actingAs($reviewer)->post($url, ['action' => 'verify'])->assertRedirect()->assertSessionHasNoErrors();
            }
            $this->assertSame(WorkflowStepType::CmcAssessment, $memo->fresh()->currentWorkflowStep->stage);
            $this->assertSame($reviewer->id, $memo->fresh()->currentWorkflowStep->assigned_to);
            $this->assertTrue($reviewer->can('act', $memo->fresh()));
            $response = $this->actingAs($reviewer)->get($showUrl)->assertOk()
                ->assertSee("x-data='memoAssessment([\"{$clauses[$serial]->id}\"])'", false);
            $document = new \DOMDocument;
            @$document->loadHTML($response->getContent());
            $xpath = new \DOMXPath($document);
            $this->assertSame('125', $xpath->evaluate('string(//input[@name="proposed_total"]/@value)'));
            $this->assertSame('Rechecked selection.', $xpath->evaluate('string(//textarea[@name="items['.($serial - 1).'][justification]"])'));
        }
        $this->assertSame(3, $memo->assessments()->count());
        $this->assertSame([$clauses[1]->id], $memo->assessments()->first()->items->pluck('contract_penalty_clause_id')->all());
    }

    private function discrepancyEditData(ServiceDeficiencyMemo $memo, array $types = ['mobile_phone_on_duty']): array
    {
        return [
            'service_type' => SdmType::Cfs->value, 'contractor_id' => $memo->contractor_id,
            'incident_date' => $memo->incident_date->toDateString(), 'incident_time' => '10:30',
            'staff_name' => 'Rechecked staff', 'employee_number' => 'OUT-RECHECKED',
            'outsourced_staff_acknowledged' => '1', 'deficiencies' => $types,
            'deficiency_remarks' => [DeficiencyType::MobilePhoneOnDuty->value => 'Observed after rechecking.'],
        ];
    }

    private function memoWithLineManager(int $version): array
    {
        $originalSm = $this->user(UserRole::StationManager);
        $sm = $this->user(UserRole::StationManager);
        $am = $this->user(UserRole::AssistantManager);
        $line = Line::query()->create(['code' => 'TL', 'name' => 'Test Line', 'is_active' => true]);
        $station = Station::query()->create(['code' => 'TS', 'name' => 'Test Station', 'line_id' => $line->id, 'is_active' => true]);
        $creator = $this->user(UserRole::Station);
        $contractor = Contractor::query()->create(['name' => 'Test Contractor', 'is_active' => true]);
        $contract = ServiceContract::query()->create([
            'contract_group' => str()->ulid()->toString(), 'contractor_id' => $contractor->id,
            'service_type' => SdmType::Cfs->value, 'contract_number' => 'TEST-CONTRACT',
            'title' => 'Test Contract', 'effective_from' => now()->startOfYear(),
            'effective_to' => now()->endOfYear(),
        ]);
        $contract->seedPenaltyClauses();
        $memo = ServiceDeficiencyMemo::query()->create([
            'service_type' => SdmType::Cfs->value,
            'serial_number' => 'LINE-REVERT-'.$version,
            'station_id' => $station->id,
            'service_contract_id' => $version === 2 ? $contract->id : null,
            'contractor_id' => $contractor->id,
            'created_by' => $creator->id,
            'station_name' => 'Test Station',
            'line_name' => 'Test Line',
            'line_code' => 'TL',
            'incident_date' => now()->toDateString(),
            'submitted_at' => now(),
            'workflow_version' => $version,
            'status' => $version === 2 ? MemoStatus::LineReview->value : MemoStatus::UnderReview->value,
            'current_stage' => WorkflowStage::LineManager->value,
        ]);

        if ($version === 2) {
            foreach (WorkflowStepType::generalRoute() as $index => $stage) {
                $assignee = match ($stage) {
                    WorkflowStepType::StationManager => $originalSm,
                    WorkflowStepType::LineReview => $am,
                    default => $this->user($stage->role()),
                };
                $step = $memo->workflowSteps()->create([
                    'round' => 1, 'sequence' => $index + 1,
                    'stage' => $stage->value, 'role' => $stage->role()->value,
                    'assigned_to' => $assignee->id, 'assigned_name' => $assignee->name,
                    'assigned_employee_number' => $assignee->employee_number,
                    'decision' => $index === 0 ? 'forwarded' : 'pending',
                    'acted_by' => $index === 0 ? $sm->id : null,
                    'acted_at' => $index === 0 ? now() : null,
                ]);
                if ($stage === WorkflowStepType::LineReview) {
                    $memo->update(['current_workflow_step_id' => $step->id]);
                }
            }
        } else {
            foreach (WorkflowStage::cases() as $index => $stage) {
                $assignee = match ($stage) {
                    WorkflowStage::StationManager => $originalSm,
                    WorkflowStage::LineManager => $am,
                    default => $this->user($stage->role()),
                };
                $memo->approvals()->create([
                    'sequence' => $index + 1, 'role' => $stage->value,
                    'assigned_to' => $assignee->id, 'assigned_name' => $assignee->name,
                    'assigned_employee_number' => $assignee->employee_number,
                    'decision' => $index === 0 ? 'approved' : 'pending',
                    'acted_by' => $index === 0 ? $sm->id : null,
                    'acted_at' => $index === 0 ? now() : null,
                ]);
            }
        }

        return [$memo->refresh(), $sm, $am];
    }

    private function user(UserRole $role): User
    {
        $user = User::factory()->create(['employee_number' => fake()->unique()->numerify('EMP-########')]);
        $user->assignRole($role->value);

        return $user;
    }
}
