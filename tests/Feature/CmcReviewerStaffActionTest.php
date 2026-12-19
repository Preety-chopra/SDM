<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Enums\UserRole;
use App\Enums\WorkflowStepType;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class CmcReviewerStaffActionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public static function reviewStages(): array
    {
        return [
            'SM CMC' => [WorkflowStepType::CmcVerification],
            'Manager CMC' => [WorkflowStepType::AmCmcToDgm],
            'Dy. HOD/CMC' => [WorkflowStepType::DgmApproval],
        ];
    }

    public static function actionChanges(): array
    {
        $cases = [];
        foreach (self::reviewStages() as $name => [$stage]) {
            foreach (['warning' => 'warning', 'final_warning' => 'final_warning_1', 'recall' => 'recall'] as $submitted => $expected) {
                $cases[$name.' '.$submitted] = [$stage, $submitted, $expected];
            }
        }

        return $cases;
    }

    #[DataProvider('reviewStages')]
    public function test_assigned_reviewers_see_the_three_choices_with_the_current_proposal_selected(WorkflowStepType $stage): void
    {
        [$memo, $actors] = $this->reviewMemo($stage, 'recall');

        $response = $this->actingAs($actors[$stage->value])->get(route('sdm-memos.show', $memo))->assertOk();
        $document = new DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new DOMXPath($document);
        $options = $xpath->query('//select[@name="staff_action"]/option');
        $this->assertSame(['Warning', 'Final Warning', 'Recall'], array_map(
            fn ($option): string => trim($option->textContent), iterator_to_array($options),
        ));
        $this->assertSame('recall', $xpath->query('//select[@name="staff_action"]/option[@selected]')->item(0)?->getAttribute('value'));
    }

    #[DataProvider('actionChanges')]
    public function test_reviewers_can_change_and_audit_the_staff_action_without_changing_the_assessment_amounts(WorkflowStepType $stage, string $submitted, string $expected): void
    {
        [$memo, $actors] = $this->reviewMemo($stage, $submitted === 'warning' ? 'recall' : 'warning');
        $original = $memo->latestAssessment;
        $before = $original->staff_action;
        $actor = $actors[$stage->value];

        $this->actingAs($actor)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => $stage === WorkflowStepType::DgmApproval ? 'approve' : 'forward',
            'staff_action' => $submitted,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $assessment = $original->fresh();
        $this->assertSame($expected, $assessment->staff_action);
        $this->assertSame('250.00', $assessment->proposed_total);
        $this->assertSame(7, $assessment->negative_points);
        $this->assertSame($original->proposed_by, $assessment->proposed_by);
        $this->assertSame(1, $memo->assessments()->count());
        $audit = $memo->auditLogs()->where('event', 'memo.assessment.staff_action.updated')->sole();
        $this->assertSame($actor->id, $audit->actor_id);
        $this->assertSame($before, $audit->before_values['staff_action']);
        $this->assertSame($expected, $audit->after_values['staff_action']);
        $this->assertSame($stage->value, $audit->after_values['stage']);
        $this->assertSame($assessment->id, $audit->after_values['assessment_id']);
        $this->assertSame($stage === WorkflowStepType::DgmApproval ? 'approved' : 'proposed', $assessment->status);
    }

    public function test_each_review_level_inherits_the_previous_choice_and_dgm_approves_the_final_choice(): void
    {
        [$memo, $actors] = $this->reviewMemo(WorkflowStepType::CmcVerification);
        foreach ([
            WorkflowStepType::CmcVerification->value => ['forward', 'recall'],
            WorkflowStepType::AmCmcToDgm->value => ['forward', 'final_warning'],
            WorkflowStepType::DgmApproval->value => ['approve', 'warning'],
        ] as $stage => [$action, $staffAction]) {
            $this->actingAs($actors[$stage])->post(route('sdm-memos.workflow.store', $memo), [
                'action' => $action, 'staff_action' => $staffAction,
            ])->assertSessionHasNoErrors();
        }

        $approved = $memo->assessments()->where('status', 'approved')->sole();
        $this->assertSame('warning', $approved->staff_action);
        $this->assertSame(MemoStatus::PendingPenaltyLetter, $memo->fresh()->status);
        $changes = $memo->auditLogs()->where('event', 'memo.assessment.staff_action.updated')->reorder('id')->get();
        $this->assertSame(['warning', 'recall', 'final_warning_1'], $changes->pluck('before_values.staff_action')->all());
        $this->assertSame(['recall', 'final_warning_1', 'warning'], $changes->pluck('after_values.staff_action')->all());
    }

    #[DataProvider('reviewStages')]
    public function test_keeping_final_warning_preserves_its_number_and_does_not_create_a_change_audit(WorkflowStepType $stage): void
    {
        [$memo, $actors] = $this->reviewMemo($stage, 'final_warning_2');

        $this->actingAs($actors[$stage->value])->post(route('sdm-memos.workflow.store', $memo), [
            'action' => $stage === WorkflowStepType::DgmApproval ? 'approve' : 'forward',
            'staff_action' => 'final_warning',
        ])->assertSessionHasNoErrors();

        $this->assertSame('final_warning_2', $memo->latestAssessment()->sole()->staff_action);
        $this->assertSame(0, $memo->auditLogs()->where('event', 'memo.assessment.staff_action.updated')->count());
    }

    #[DataProvider('reviewStages')]
    public function test_another_reviewer_cannot_change_an_sdm_pending_with_someone_else(WorkflowStepType $stage): void
    {
        [$memo, $actors] = $this->reviewMemo($stage);
        $other = User::factory()->create();
        $other->assignRole($stage->role()->value);

        $this->actingAs($other)->get(route('sdm-memos.show', $memo))->assertOk()->assertDontSee('name="staff_action"', false);
        $this->post(route('sdm-memos.workflow.store', $memo), [
            'action' => $stage === WorkflowStepType::DgmApproval ? 'approve' : 'forward', 'staff_action' => 'recall',
        ])->assertForbidden();

        $this->assertSame('warning', $memo->latestAssessment()->sole()->staff_action);
        $this->assertSame(0, $memo->auditLogs()->count());
    }

    #[DataProvider('reviewStages')]
    public function test_invalid_staff_actions_do_not_advance_the_workflow(WorkflowStepType $stage): void
    {
        [$memo, $actors] = $this->reviewMemo($stage);
        $stepId = $memo->current_workflow_step_id;

        $this->actingAs($actors[$stage->value])->post(route('sdm-memos.workflow.store', $memo), [
            'action' => $stage === WorkflowStepType::DgmApproval ? 'approve' : 'forward', 'staff_action' => 'dismissal',
        ])->assertSessionHasErrors('staff_action');

        $this->assertSame('warning', $memo->latestAssessment()->sole()->staff_action);
        $this->assertSame($stepId, $memo->fresh()->current_workflow_step_id);
        $this->assertSame(0, $memo->auditLogs()->count());
    }

    #[DataProvider('reviewStages')]
    public function test_omitting_staff_action_keeps_the_proposal_for_existing_and_bulk_workflow_calls(WorkflowStepType $stage): void
    {
        [$memo, $actors] = $this->reviewMemo($stage, 'recall');

        $this->actingAs($actors[$stage->value])->post(route('sdm-memos.workflow.store', $memo), [
            'action' => $stage === WorkflowStepType::DgmApproval ? 'approve' : 'forward',
        ])->assertSessionHasNoErrors();

        $this->assertSame('recall', $memo->latestAssessment()->sole()->staff_action);
        $this->assertSame(0, $memo->auditLogs()->where('event', 'memo.assessment.staff_action.updated')->count());
    }

    public function test_dgm_approval_failure_rolls_back_the_staff_action_and_its_audit(): void
    {
        [$memo, $actors] = $this->reviewMemo(WorkflowStepType::DgmApproval);
        $memo->assessments()->update(['cap_warning' => true]);

        $this->actingAs($actors[WorkflowStepType::DgmApproval->value])->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'approve', 'staff_action' => 'recall',
        ])->assertSessionHasErrors('cap_acknowledged');

        $this->assertSame('warning', $memo->latestAssessment()->sole()->staff_action);
        $this->assertSame('proposed', $memo->latestAssessment()->sole()->status);
        $this->assertSame(0, $memo->auditLogs()->count());
    }

    public function test_returning_an_sdm_does_not_apply_a_submitted_staff_action(): void
    {
        [$memo, $actors] = $this->reviewMemo(WorkflowStepType::DgmApproval);

        $this->actingAs($actors[WorkflowStepType::DgmApproval->value])->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'return', 'remarks' => 'Recheck the proposal.', 'staff_action' => 'recall',
        ])->assertSessionHasNoErrors();

        $this->assertSame('warning', $memo->latestAssessment()->sole()->staff_action);
        $this->assertSame(0, $memo->auditLogs()->where('event', 'memo.assessment.staff_action.updated')->count());
    }

    public function test_reviewers_cannot_change_the_action_after_their_pending_step_is_completed(): void
    {
        [$memo, $actors] = $this->reviewMemo(WorkflowStepType::CmcVerification);
        $actor = $actors[WorkflowStepType::CmcVerification->value];
        $this->actingAs($actor)->post(route('sdm-memos.workflow.store', $memo), ['action' => 'forward'])->assertSessionHasNoErrors();

        $this->get(route('sdm-memos.show', $memo))->assertOk()->assertDontSee('name="staff_action"', false);
        $this->post(route('sdm-memos.workflow.store', $memo), ['action' => 'forward', 'staff_action' => 'recall'])->assertForbidden();
        $this->assertSame('warning', $memo->latestAssessment()->sole()->staff_action);
    }

    public function test_dgm_changes_only_the_latest_cmc_assessment(): void
    {
        [$memo, $actors] = $this->reviewMemo(WorkflowStepType::DgmApproval);
        $original = $memo->latestAssessment;
        $latest = $original->replicate()->fill(['version' => 2, 'staff_action' => 'final_warning_2']);
        $latest->save();

        $this->actingAs($actors[WorkflowStepType::DgmApproval->value])->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'approve', 'staff_action' => 'recall',
        ])->assertSessionHasNoErrors();

        $this->assertSame('warning', $original->fresh()->staff_action);
        $this->assertSame('recall', $latest->fresh()->staff_action);
        $this->assertSame('approved', $latest->fresh()->status);
    }

    public function test_reviewers_do_not_fall_back_to_an_older_proposal_when_the_latest_assessment_is_approved(): void
    {
        [$memo, $actors] = $this->reviewMemo(WorkflowStepType::DgmApproval);
        $original = $memo->latestAssessment;
        $approved = $original->replicate()->fill(['version' => 2, 'status' => 'approved', 'staff_action' => 'recall']);
        $approved->save();

        $this->actingAs($actors[WorkflowStepType::DgmApproval->value])->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'approve', 'staff_action' => 'final_warning',
        ])->assertSessionHasErrors('staff_action');

        $this->assertSame('warning', $original->fresh()->staff_action);
        $this->assertSame('recall', $approved->fresh()->staff_action);
        $this->assertSame(0, $memo->auditLogs()->count());
    }

    public function test_staff_action_selection_is_preserved_when_review_validation_fails(): void
    {
        [$memo, $actors] = $this->reviewMemo(WorkflowStepType::DgmApproval);
        $url = route('sdm-memos.show', $memo);

        $this->actingAs($actors[WorkflowStepType::DgmApproval->value])->from($url)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'approve', 'staff_action' => 'recall', 'remarks' => str_repeat('x', 5001),
        ])->assertRedirect($url)->assertSessionHasErrors('remarks');

        $response = $this->get($url)->assertOk();
        $document = new DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new DOMXPath($document);
        $this->assertSame('recall', $xpath->query('//select[@name="staff_action"]/option[@selected]')->item(0)?->getAttribute('value'));
    }

    public function test_legacy_cmc_reviews_show_unavailable_history_instead_of_current_totals(): void
    {
        [$memo, $actors] = $this->reviewMemo(WorkflowStepType::CmcVerification);

        $response = $this->actingAs($actors[WorkflowStepType::CmcVerification->value])
            ->get(route('sdm-memos.show', $memo))->assertOk();

        $document = new DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new DOMXPath($document);
        foreach (['Cumulative Negative Points', 'Previous final warnings'] as $label) {
            $this->assertSame('Unavailable', trim($xpath->evaluate('string(//article//dt[normalize-space(.)="'.$label.'"]/following-sibling::dd[1])')));
        }
    }

    private function reviewMemo(WorkflowStepType $stage, string $staffAction = 'warning'): array
    {
        $this->travelTo('2026-12-17 09:00:00');
        $staff = User::factory()->create();
        $staff->assignRole(UserRole::CmcStaff->value);
        $memo = ServiceDeficiencyMemo::factory()->create([
            'created_by' => User::factory()->create()->id,
            'serial_number' => 'REVIEW-'.str()->ulid(),
            'cmc_staff_id' => $staff->id,
            'status' => match ($stage) {
                WorkflowStepType::CmcVerification => MemoStatus::CmcScrutiny,
                WorkflowStepType::AmCmcToDgm => MemoStatus::AmCmcReview,
                default => MemoStatus::DgmApproval,
            },
        ]);
        $memo->assessments()->create([
            'round' => 1, 'version' => 1, 'source_stage' => WorkflowStepType::CmcAssessment->value,
            'proposed_by' => $staff->id, 'negative_points' => 7, 'proposed_total' => 250,
            'staff_action' => $staffAction, 'status' => 'proposed',
        ]);
        $memo->workflowSteps()->create([
            'round' => 1, 'sequence' => 1, 'stage' => WorkflowStepType::CmcAssessment,
            'role' => UserRole::CmcStaff->value, 'assigned_to' => $staff->id, 'assigned_name' => $staff->name,
            'decision' => 'forwarded', 'acted_by' => $staff->id, 'acted_at' => now(),
        ]);
        $actors = [];
        foreach ([WorkflowStepType::CmcVerification, WorkflowStepType::AmCmcToDgm, WorkflowStepType::DgmApproval] as $index => $reviewStage) {
            $actor = User::factory()->create();
            $actor->assignRole($reviewStage->role()->value);
            $actors[$reviewStage->value] = $actor;
            $step = $memo->workflowSteps()->create([
                'round' => 1, 'sequence' => $index + 2, 'stage' => $reviewStage,
                'role' => $reviewStage->role()->value, 'assigned_to' => $actor->id,
                'assigned_name' => $actor->name, 'decision' => 'pending',
            ]);
            if ($reviewStage === $stage) {
                $memo->update(['current_workflow_step_id' => $step->id]);
            }
        }

        return [$memo, $actors];
    }
}
