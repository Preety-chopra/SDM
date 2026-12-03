<?php

namespace Tests\Feature;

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

        $this->actingAs($amCmc)->get(route('sdm-memos.show', $memo))
            ->assertOk()->assertSee('Revert to AM/Manager (Line)');
        $this->post($url, ['action' => 'return_to_line'])->assertSessionHasErrors('remarks');
        $this->actingAs($this->user(UserRole::ManagerOperations))
            ->post($url, ['action' => 'return_to_line', 'remarks' => $remarks])->assertForbidden();
        $this->actingAs($amCmc)->post($url, ['action' => 'return_to_line', 'remarks' => $remarks])
            ->assertRedirectToRoute('sdm-memos.show', $memo)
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
        $this->get(route('sdm-memos.show', $memo))->assertOk()->assertSee($remarks);
        $this->post($url, $forward)->assertSessionHasNoErrors();
        $this->get(route('sdm-memos.index'))->assertOk()->assertDontSee('Revert remarks:')->assertDontSee($remarks);
        $this->get(route('sdm-memos.show', $memo))->assertOk()->assertSee($remarks);
        if ($version === 1) {
            $history = $this->get(route('sdm-memos.show', $memo))->assertOk()->viewData('legacyTimelineHistory');
            $this->assertSame([
                WorkflowStage::StationManager, WorkflowStage::LineManager, WorkflowStage::OperationsManager,
                WorkflowStage::LineManager, WorkflowStage::OperationsManager, WorkflowStage::DeputyGeneralManager,
            ], $history->pluck('role')->all());
        }

        $memo->refresh();
        $this->assertSame($version === 2 ? WorkflowStepType::AmCmcToScrutiny : WorkflowStage::OperationsManager,
            $version === 2 ? $memo->currentWorkflowStep->stage : $memo->current_stage);
        if ($version === 2) {
            $this->actingAs($memo->currentWorkflowStep->assignee)->post($url, ['action' => 'forward'])->assertSessionHasNoErrors();
            $this->assertSame(WorkflowStepType::CmcAssignment, $memo->fresh()->currentWorkflowStep->stage);
            $this->post($url, ['action' => 'return_to_line', 'remarks' => $remarks])->assertForbidden();
        }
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
            ->assertOk()->assertSee($memo->serial_number)->assertSee('Revert remarks:')->assertSee('Please correct the incident details.');
        $this->actingAs($sm)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'forward',
            'forward_to_employee_number' => $am->employee_number,
        ])->assertSessionHasNoErrors();

        $this->get(route('sdm-memos.index'))->assertOk()->assertDontSee('Revert remarks:')->assertDontSee('Please correct the incident details.');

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
            $response = $this->actingAs($viewer)->get(route('sdm-memos.index'))->assertOk();

            if ($role === UserRole::Aft) {
                $response->assertDontSee($memo->serial_number)->assertDontSee(e($remark), false);

                continue;
            }

            $response
                ->assertSeeInOrder([$memo->serial_number, 'Revert remarks:', e($remark)], false)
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
            'Original SM forward.', 'Original line forward.', 'CMC return to line.', 'Line return to SM.',
            'SM resend.', 'Line resend.', null, null,
        ], $history->pluck('remarks')->all());
        foreach ($history->whereNotNull('acted_at') as $entry) {
            $this->assertSame(now()->format('d-m-Y H:i'), $entry->acted_at->format('d-m-Y H:i'));
        }
    }

    #[TestWith(['line_penalty_review', 'return'])]
    #[TestWith(['am_cmc_to_scrutiny', 'return_to_line'])]
    #[TestWith(['cmc_assessment', 'return_to_cmc_sm'])]
    #[TestWith(['cmc_verification', 'return'])]
    #[TestWith(['am_cmc_to_dgm', 'return'])]
    #[TestWith(['am_cmc_to_dgm', 'return_to_line'])]
    #[TestWith(['dgm_cmc_approval', 'return'])]
    public function test_revert_remarks_clear_on_the_next_handoff_at_every_level_and_remain_in_the_timeline(string $stage, string $action): void
    {
        $this->freezeTime();
        [$memo] = $this->memoWithLineManager(2);
        $step = $memo->workflowSteps()->where('stage', $stage)->sole();
        foreach ($memo->workflowSteps()->where('sequence', '<', $step->sequence)->get() as $previous) {
            $previous->update([
                'decision' => 'forwarded', 'acted_by' => $previous->assigned_to,
                'actor_name' => $previous->assigned_name, 'acted_at' => now(),
            ]);
        }
        $staffId = $memo->workflowSteps()->where('stage', WorkflowStepType::CmcAssessment->value)->sole()->assigned_to;
        $memo->update(['current_workflow_step_id' => $step->id, 'cmc_staff_id' => $staffId]);
        $url = route('sdm-memos.workflow.store', $memo);
        $remark = 'Recheck <evidence> before forwarding.';

        $this->actingAs($step->assignee)->post($url, ['action' => $action, 'remarks' => $remark])
            ->assertSessionHasNoErrors()->assertRedirect();

        $pending = $memo->fresh()->currentWorkflowStep;
        $this->actingAs($pending->assignee)->get(route('sdm-memos.index'))
            ->assertOk()->assertSee('Revert remarks:')->assertSee($remark)->assertDontSee($remark, false);
        $this->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertViewHas('timelineSteps', fn ($steps): bool => $steps->contains(fn ($item): bool => $item->id === $step->id && $item->decision === 'returned' && $item->remarks === $remark));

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

        $this->get(route('sdm-memos.index'))->assertOk()->assertDontSee('Revert remarks:')->assertDontSee($remark);
        $response = $this->get(route('sdm-memos.show', $memo))->assertOk();
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $returned = $xpath->query('//li[@data-timeline-state="returned"]');
        $this->assertCount(1, $returned);
        $this->assertStringContainsString($remark, $returned->item(0)->textContent);
        $this->assertStringContainsString($step->assignee->name, $returned->item(0)->textContent);
        $this->assertDatabaseHas('memo_workflow_steps', ['id' => $step->id, 'decision' => 'returned', 'remarks' => $remark]);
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
