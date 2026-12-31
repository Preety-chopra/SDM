<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Models\Contractor;
use App\Models\Line;
use App\Models\MemoWorkflowStep;
use App\Models\ServiceContract;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use App\Support\CmcSdmTableRow;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class CmcTeamLeadMemoTableTest extends TestCase
{
    use RefreshDatabase;

    private Station $station;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $line = Line::query()->create(['code' => 'YL', 'name' => 'Yellow Line', 'is_active' => true]);
        $this->station = Station::query()->create([
            'code' => 'YL-01',
            'name' => 'Central Secretariat',
            'line_id' => $line->id,
            'is_active' => true,
        ]);
    }

    #[TestWith(['YL', 'YL'])]
    #[TestWith(['2', 'L-2'])]
    public function test_cmc_sm_all_memos_table_has_filters_without_selection_or_row_actions(string $lineCode, string $expectedLine): void
    {
        $cmcSm = $this->user(UserRole::CmcTeamLead, 'CMC-SM-01');
        $cmcStaff = $this->user(UserRole::CmcStaff, 'CMC-STAFF-01');
        $assignmentMemo = $this->memoAtStage('CMC-TABLE-ASSIGN', $cmcSm, WorkflowStepType::CmcAssignment);
        $verificationMemo = $this->memoAtStage('CMC-TABLE-VERIFY', $cmcSm, WorkflowStepType::CmcVerification, $cmcStaff);
        $assignmentMemo->update(['line_code' => $lineCode]);
        $verificationMemo->update(['line_code' => $lineCode]);

        $response = $this->actingAs($cmcSm)
            ->get(route('sdm-memos.index'));

        $response
            ->assertOk()
            ->assertSee('form="sdm-filter-form"', false)
            ->assertSee('@change="$el.form.requestSubmit()"', false)
            ->assertSee('name="service_type"', false)
            ->assertSee('name="line_code"', false)
            ->assertSee('aria-label="Open SDM type filter"', false)
            ->assertSee('aria-label="Open Line filter"', false)
            ->assertSee('aria-label="Open Station filter"', false)
            ->assertSee('aria-label="Open Incident date filter"', false)
            ->assertSee('aria-label="Open Submitted on filter"', false)
            ->assertSee('aria-label="Open Current status filter"', false)
            ->assertSee('data-column-filter="SDM type"', false)
            ->assertDontSee('@click.prevent.stop="openPicker($el)"', false)
            ->assertSee('x-ref="picker"', false)
            ->assertSee('aria-label="Submitted date range" class="grid gap-3"', false)
            ->assertDontSee('<tr class="border-t border-gray-200 align-top dark:border-gray-700">', false)
            ->assertDontSee('Submitted Till')
            ->assertDontSee('name="memo_ids[]"', false)
            ->assertDontSee('Select All')
            ->assertDontSee('id="bulk-cmc-form"', false)
            ->assertSeeText($expectedLine)
            ->assertDontSeeText('Yellow Line')
            ->assertSee('aria-label="Open SDM '.$assignmentMemo->serial_number.'"', false)
            ->assertSee('href="'.route('sdm-memos.show', $assignmentMemo).'"', false)
            ->assertDontSee('>Open</a>', false)
            ->assertSee($assignmentMemo->serial_number)
            ->assertSee($verificationMemo->serial_number);

        $this->assertDoesNotMatchRegularExpression('/>\s*Serial number\s*</', $response->getContent());
        $this->assertDoesNotMatchRegularExpression('/>\s*Action\s*<\/th>/', $response->getContent());
        $this->assertSame($expectedLine, CmcSdmTableRow::fromMemo($assignmentMemo)['line']);
    }

    public function test_submitted_on_calendar_filters_by_the_displayed_submission_date_without_suggestions(): void
    {
        $cmcSm = $this->user(UserRole::CmcTeamLead, 'CMC-SM-DATE');
        $matching = $this->memoAtStage('CMC-DATE-MATCH', $cmcSm, WorkflowStepType::CmcAssignment);
        $matching->update(['submitted_at' => '2026-12-01 23:59:00', 'incident_date' => '2026-11-30']);
        $other = $this->memoAtStage('CMC-DATE-OTHER', $cmcSm, WorkflowStepType::CmcAssignment);
        $other->update(['submitted_at' => '2026-12-02 00:00:00', 'incident_date' => '2026-12-01']);

        $this->actingAs($cmcSm)->get(route('sdm-memos.index', [
            'submitted_date_from' => '2026-12-01', 'submitted_date_to' => '2026-12-01',
        ]))->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->all() === [$matching->id])
            ->assertSee('name="submitted_date_from" type="date"', false)
            ->assertSee('name="submitted_date_to" type="date"', false)
            ->assertDontSee('aria-label="Suggested dates"', false);
    }

    public function test_am_line_and_cmc_workflow_roles_use_the_cmc_sm_header_filter_table(): void
    {
        $roles = [
            UserRole::AssistantManager,
            UserRole::ManagerOperations,
            UserRole::CmcStaff,
            UserRole::DeputyGeneralManager,
        ];

        foreach ($roles as $index => $role) {
            $response = $this->actingAs($this->user($role, 'HEADER-FILTER-'.$index))
                ->get(route('sdm-memos.index'));

            $response
                ->assertOk()
                ->assertSee('form="sdm-filter-form"', false)
                ->assertSee('aria-label="Open SDM type filter"', false)
                ->assertSee('aria-label="Open Line filter"', false)
                ->assertSee('aria-label="Open Station filter"', false)
                ->assertSee('aria-label="Open Incident date filter"', false)
                ->assertSee('aria-label="Open Submitted on filter"', false)
                ->assertSee('aria-label="Open Current status filter"', false)
                ->assertDontSee('id="service_type"', false);
        }
    }

    public function test_cmc_sm_can_filter_the_staff_assignment_queue_by_service_type(): void
    {
        $cmcSm = $this->user(UserRole::CmcTeamLead, 'TABS-SM');
        $otherCmcSm = $this->user(UserRole::CmcTeamLead, 'TABS-OTHER-SM');
        $firstStaff = $this->user(UserRole::CmcStaff, 'TABS-FIRST-STAFF');
        $secondStaff = $this->user(UserRole::CmcStaff, 'TABS-SECOND-STAFF');
        $disabledStaff = $this->user(UserRole::CmcStaff, 'TABS-DISABLED-STAFF');
        $disabledStaff->update(['is_enabled' => false]);

        $memosByType = collect(SdmType::cases())->mapWithKeys(function (SdmType $type) use ($cmcSm): array {
            $memo = $this->memoAtStage('TABS-ASSIGN-'.$type->value, $cmcSm, WorkflowStepType::CmcAssignment);
            $memo->update(['service_type' => $type]);

            return [$type->value => $memo->id];
        });
        $this->memoAtStage('TABS-ASSIGN-OTHER', $otherCmcSm, WorkflowStepType::CmcAssignment);
        $this->memoAtStage('TABS-ASSESS-STAFF', $cmcSm, WorkflowStepType::CmcAssessment, $firstStaff);
        $this->memoAtStage('TABS-VERIFY-ORDINARY', $cmcSm, WorkflowStepType::CmcVerification, $firstStaff);

        $this->actingAs($cmcSm)->get(route('sdm-memos.index', ['acknowledge_notifications' => 1]))
            ->assertOk()
            ->assertSeeInOrder(['All SDMs', 'SDMs Pending for CMC Staff Assignment', 'SDMs Processed by CMC Staff', 'SDMs Approved by Dy. HOD/CMC'])
            ->assertDontSee('Pending SDMs');

        $response = $this->get(route('sdm-memos.index', ['category' => 'pending_cmc_staff_assignment']))
            ->assertOk()
            ->assertSeeInOrder(['All types', 'CFA', 'TVS', 'W&amp;W', 'Marshal', 'BHS'], false)
            ->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->sort()->values()->all() === $memosByType->values()->all());
        $this->assertDoesNotMatchRegularExpression('/>\s*Action\s*<\/th>/', $response->getContent());

        foreach ($memosByType as $type => $memoId) {
            $this->get(route('sdm-memos.index', ['category' => 'pending_cmc_staff_assignment', 'service_type' => $type]))
                ->assertOk()
                ->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->all() === [$memoId])
                ->assertSee('name="service_type" value="'.$type.'"', false)
                ->assertSee('name="memo_ids[]"', false)
                ->assertSee('Select CMC staff')
                ->assertSee($firstStaff->employee_number)
                ->assertSee($secondStaff->employee_number)
                ->assertDontSee($disabledStaff->employee_number);
        }

        $this->actingAs($firstStaff)->from(route('sdm-memos.index'))
            ->get(route('sdm-memos.index', ['category' => 'pending_cmc_staff_assignment']))
            ->assertRedirect(route('sdm-memos.index'))
            ->assertSessionHasErrors('category');
    }

    #[TestWith(['/sdm-memos'])]
    #[TestWith(['/sdm-memos?category=pending_cmc_staff_assignment'])]
    #[TestWith(['/sdm-memos?category=received_from_lines&received_tab=pending'])]
    public function test_assigning_staff_from_a_memo_returns_to_the_pending_sdms_page(string $origin): void
    {
        $cmcSm = $this->user(UserRole::CmcTeamLead, 'ASSIGN-SM');
        $staff = $this->user(UserRole::CmcStaff, 'ASSIGN-STAFF');
        $memo = $this->memoAtStage('ASSIGN-RETURN', $cmcSm, WorkflowStepType::CmcAssignment);
        $memo->update(['created_by' => User::factory()->create()->id]);
        $remaining = $this->memoAtStage('ASSIGN-REMAINING', $cmcSm, WorkflowStepType::CmcAssignment);
        $otherCmcSm = $this->user(UserRole::CmcTeamLead, 'ASSIGN-OTHER-SM');
        $other = $this->memoAtStage('ASSIGN-OTHER', $otherCmcSm, WorkflowStepType::CmcAssignment);
        $pending = route('sdm-memos.index', ['category' => 'received_from_lines', 'received_tab' => 'pending']);
        $detail = route('sdm-memos.show', $memo);

        $this->actingAs($cmcSm)->get($origin)->assertOk()->assertSee($memo->serial_number);
        $this->from(url($origin))->get($detail)->assertOk()->assertSee('Assign for scrutiny');

        $this->from($detail)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'assign',
            'cmc_staff_id' => $staff->id,
        ])->assertSessionHasNoErrors()->assertRedirect($pending);

        $this->assertSame($staff->id, $memo->fresh()->cmc_staff_id);
        $this->get($pending)
            ->assertOk()
            ->assertSee($remaining->serial_number)
            ->assertDontSee($memo->serial_number)
            ->assertDontSee($other->serial_number);
    }

    public function test_cmc_staff_cannot_open_the_pending_sdms_page_for_cmc_team_leads(): void
    {
        $staff = $this->user(UserRole::CmcStaff, 'ASSIGN-STAFF');
        $index = route('sdm-memos.index');

        $this->actingAs($staff)->from($index)
            ->get(route('sdm-memos.index', ['category' => 'received_from_lines', 'received_tab' => 'pending']))
            ->assertRedirect($index)
            ->assertSessionHasErrors('category');
    }

    public function test_cmc_sm_can_filter_sdms_assigned_to_cmc_staff_by_service_type(): void
    {
        $cmcSm = $this->user(UserRole::CmcTeamLead, 'ASSIGNED-SM');
        $otherCmcSm = $this->user(UserRole::CmcTeamLead, 'ASSIGNED-OTHER-SM');
        $staff = $this->user(UserRole::CmcStaff, 'ASSIGNED-STAFF');
        $otherStaff = $this->user(UserRole::CmcStaff, 'ASSIGNED-OTHER-STAFF');
        $memosByType = [];

        foreach (SdmType::cases() as $type) {
            [$teamLead, $assignee] = $type === SdmType::BaggageHandling ? [$otherCmcSm, $otherStaff] : [$cmcSm, $staff];
            $memo = $this->memoAtStage('ASSIGNED-'.$type->value, $teamLead, WorkflowStepType::CmcAssessment, $assignee);
            $memo->update(['service_type' => $type]);
            $memosByType[$type->value] = $memo->id;
        }

        $this->memoAtStage('ASSIGNED-FUTURE', $cmcSm, WorkflowStepType::CmcAssignment, $staff);
        $this->memoAtStage('ASSIGNED-UNASSIGNED', $cmcSm, WorkflowStepType::CmcAssessment);
        $this->memoAtStage('ASSIGNED-FORWARDED', $cmcSm, WorkflowStepType::CmcVerification, $staff);
        $this->memoAtStage('ASSIGNED-DECIDED', $cmcSm, WorkflowStepType::CmcAssessment, $staff)
            ->currentWorkflowStep->update(['decision' => 'forwarded']);
        $this->memoAtStage('ASSIGNED-DIRECT', $cmcSm, WorkflowStepType::CmcAssessment)
            ->currentWorkflowStep->update(['assigned_to' => $cmcSm->id, 'role' => UserRole::CmcTeamLead->value]);

        $queue = ['category' => 'assigned_to_cmc_staff'];
        $this->actingAs($cmcSm)->get(route('sdm-memos.index', ['acknowledge_notifications' => 1]))
            ->assertOk()
            ->assertSee('href="'.route('sdm-memos.index', $queue).'"', false)
            ->assertSeeInOrder(['SDMs Pending for CMC Staff Assignment', 'SDMs assigned to CMC staff', 'SDMs Processed by CMC Staff']);

        $response = $this->get(route('sdm-memos.index', $queue))
            ->assertOk()
            ->assertSeeInOrder(['All types', 'CFA', 'TVS', 'W&amp;W', 'Marshal', 'BHS'], false)
            ->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->sort()->values()->all() === array_values($memosByType))
            ->assertDontSee('id="bulk-cmc-form"', false)
            ->assertDontSee('name="memo_ids[]"', false);

        foreach ($memosByType as $type => $memoId) {
            $typeUrl = route('sdm-memos.index', [...$queue, 'service_type' => $type]);
            $response->assertSee('href="'.e($typeUrl).'"', false);

            $this->get($typeUrl)
                ->assertOk()
                ->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->all() === [$memoId])
                ->assertSee('name="service_type" value="'.$type.'"', false)
                ->assertDontSee('aria-label="Open SDM type filter"', false);
        }

        $this->actingAs($staff)->from(route('sdm-memos.index'))
            ->get(route('sdm-memos.index', $queue))
            ->assertRedirect(route('sdm-memos.index'))
            ->assertSessionHasErrors('category');
    }

    public function test_cmc_sm_verification_tabs_show_pending_and_forwarded_sdms(): void
    {
        $cmcSm = $this->user(UserRole::CmcTeamLead, 'PROCESSED-SM');
        $otherCmcSm = $this->user(UserRole::CmcTeamLead, 'PROCESSED-OTHER-SM');
        $staff = $this->user(UserRole::CmcStaff, 'PROCESSED-STAFF');
        $this->memoAtStage('TABS-PENDING-ASSIGNMENT', $cmcSm, WorkflowStepType::CmcAssignment);
        $this->memoAtStage('TABS-PENDING-ASSESSMENT', $cmcSm, WorkflowStepType::CmcAssessment, $staff);
        $this->memoAtStage('TABS-VERIFY-OTHER', $otherCmcSm, WorkflowStepType::CmcVerification, $staff);
        $verification = $this->memoAtStage('TABS-VERIFY', $cmcSm, WorkflowStepType::CmcVerification, $staff);
        $directVerification = $this->memoAtStage('TABS-DIRECT', $cmcSm, WorkflowStepType::CmcVerification);
        $directVerification->workflowSteps()->where('stage', WorkflowStepType::CmcAssessment->value)
            ->update(['assigned_to' => $cmcSm->id, 'acted_by' => $cmcSm->id]);
        $managerReview = $this->memoAtStage('TABS-REVIEW-MANAGER', $cmcSm, WorkflowStepType::AmCmcToDgm, $staff);
        $dgmReview = $this->memoAtStage('TABS-REVIEW-DGM', $cmcSm, WorkflowStepType::DgmApproval, $staff);
        $approved = $this->memoAtStage('TABS-APPROVED', $cmcSm, WorkflowStepType::DgmApproval, $staff);
        $approved->currentWorkflowStep->update(['decision' => 'approved']);
        $approved->update(['status' => MemoStatus::PendingPenaltyLetter, 'current_workflow_step_id' => null]);
        $legacyApproved = $this->memoAtStage('TABS-LEGACY', $cmcSm, WorkflowStepType::DgmApproval, $staff);
        $legacyApproved->update(['workflow_version' => 1, 'status' => MemoStatus::Closed, 'current_workflow_step_id' => null]);
        $legacyApproved->approvals()->create([
            'role' => WorkflowStage::DeputyGeneralManager->value,
            'sequence' => WorkflowStage::DeputyGeneralManager->sequence(),
            'decision' => 'approved',
        ]);

        $queue = ['category' => 'processed_by_cmc_staff'];
        $this->actingAs($cmcSm);

        foreach ([$queue, [...$queue, 'verification_tab' => 'pending']] as $pendingQueue) {
            $response = $this->get(route('sdm-memos.index', $pendingQueue))
                ->assertOk()
                ->assertSeeInOrder(['Pending SDMs', 'Processed SDMs'])
                ->assertSee('href="'.e(route('sdm-memos.index', [...$queue, 'verification_tab' => 'processed'])).'"', false)
                ->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->sort()->values()->all() === [$verification->id, $directVerification->id])
                ->assertSee('name="memo_ids[]"', false)
                ->assertSee('data-initial-action="forward"', false)
                ->assertSee('Forward to AM/Manager CMC')
                ->assertSee('Revert for rechecking')
                ->assertDontSee('action="'.route('sdm-memos.workflow.store', $verification).'"', false)
                ->assertSee('href="'.route('sdm-memos.show', $verification).'"', false);

            $this->assertDoesNotMatchRegularExpression('/>\s*Action\s*<\/th>/', $response->getContent());
        }

        $this->get(route('sdm-memos.index', [...$queue, 'verification_tab' => 'processed']))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->sort()->values()->all() === [$managerReview->id, $dgmReview->id, $approved->id])
            ->assertSee('name="verification_tab" value="processed"', false)
            ->assertDontSee('name="memo_ids[]"', false)
            ->assertDontSee('id="bulk-cmc-form"', false);

        $this->get(route('sdm-memos.index', ['category' => 'approved_by_dgm_cmc']))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->sort()->values()->all() === [$approved->id, $legacyApproved->id]);
    }

    public function test_cmc_sm_manager_verified_tab_lists_only_staff_processed_sdms_awaiting_dgm_approval(): void
    {
        $sm = $this->user(UserRole::CmcTeamLead, 'MANAGER-VERIFIED-SM');
        $staff = $this->user(UserRole::CmcStaff, 'MANAGER-VERIFIED-STAFF');
        $pending = $this->memoAtStage('MANAGER-VERIFIED-PENDING', $sm, WorkflowStepType::DgmApproval, $staff);
        $pending->update(['status' => MemoStatus::DgmApproval]);
        $this->memoAtStage('MANAGER-VERIFIED-ASSESSMENT', $sm, WorkflowStepType::CmcAssessment, $staff);
        $this->memoAtStage('MANAGER-VERIFIED-VERIFICATION', $sm, WorkflowStepType::CmcVerification, $staff);
        $this->memoAtStage('MANAGER-VERIFIED-MANAGER', $sm, WorkflowStepType::AmCmcToDgm, $staff);
        $direct = $this->memoAtStage('MANAGER-VERIFIED-DIRECT', $sm, WorkflowStepType::DgmApproval);
        $direct->workflowSteps()->where('stage', WorkflowStepType::CmcAssessment)->update([
            'role' => UserRole::CmcTeamLead->value, 'assigned_to' => $sm->id,
        ]);
        $approved = $this->memoAtStage('MANAGER-VERIFIED-APPROVED', $sm, WorkflowStepType::DgmApproval, $staff);
        $approved->currentWorkflowStep->update(['decision' => 'approved']);
        $approved->update(['status' => MemoStatus::PendingPenaltyLetter, 'current_workflow_step_id' => null]);
        $returned = $this->memoAtStage('MANAGER-VERIFIED-RETURNED', $sm, WorkflowStepType::DgmApproval, $staff);
        $returned->currentWorkflowStep->update(['decision' => 'returned']);
        $returned->update([
            'status' => MemoStatus::AmCmcReview,
            'current_workflow_step_id' => $returned->workflowSteps()->where('stage', WorkflowStepType::AmCmcToDgm)->value('id'),
        ]);

        $response = $this->actingAs($sm)->get(route('sdm-memos.index', ['category' => 'verified_by_am_manager_cmc']));

        $response->assertOk()
            ->assertSeeInOrder(['SDMs Processed by CMC Staff', 'SDMs Verified By AM/Manager CMC', 'SDMs Approved by Dy. HOD/CMC'])
            ->assertSee('href="'.e(route('sdm-memos.index', ['category' => 'verified_by_am_manager_cmc'])).'"', false)
            ->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->all() === [$pending->id])
            ->assertSee('name="category" value="verified_by_am_manager_cmc"', false)
            ->assertDontSee('name="memo_ids[]"', false)
            ->assertDontSee('id="bulk-cmc-form"', false);

        $this->get(route('sdm-memos.index', [
            'category' => 'verified_by_am_manager_cmc', 'serial_number' => $pending->serial_number,
        ]))->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->all() === [$pending->id]);
        $this->get(route('sdm-memos.index', [
            'category' => 'verified_by_am_manager_cmc', 'service_type' => SdmType::Ticketing->value,
        ]))->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->isEmpty());
    }

    #[TestWith([WorkflowStepType::CmcAssessment, 'pending'])]
    #[TestWith([WorkflowStepType::CmcAssessment, 'returned'])]
    #[TestWith([WorkflowStepType::CmcVerification, 'pending'])]
    #[TestWith([WorkflowStepType::CmcVerification, 'returned'])]
    #[TestWith([WorkflowStepType::AmCmcToDgm, 'pending'])]
    #[TestWith([WorkflowStepType::AmCmcToDgm, 'returned'])]
    public function test_manager_verified_tab_requires_completed_staff_sm_and_manager_reviews(WorkflowStepType $stage, string $decision): void
    {
        $sm = $this->user(UserRole::CmcTeamLead, 'INCOMPLETE-REVIEW-SM');
        $staff = $this->user(UserRole::CmcStaff, 'INCOMPLETE-REVIEW-STAFF');
        $memo = $this->memoAtStage('INCOMPLETE-REVIEW', $sm, WorkflowStepType::DgmApproval, $staff);
        $memo->workflowSteps()->where('stage', $stage)->update(['decision' => $decision]);

        $this->actingAs($sm)->get(route('sdm-memos.index', ['category' => 'verified_by_am_manager_cmc']))
            ->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->isEmpty());
    }

    #[TestWith([UserRole::CmcStaff])]
    #[TestWith([UserRole::ManagerOperations])]
    #[TestWith([UserRole::DeputyGeneralManager])]
    public function test_manager_verified_tab_is_only_available_to_cmc_sm(UserRole $role): void
    {
        $user = $this->user($role, 'MANAGER-VERIFIED-OTHER-ROLE');

        $this->actingAs($user)->get(route('sdm-memos.index'))->assertOk()
            ->assertDontSee('SDMs Verified By AM/Manager CMC');
        $this->from(route('sdm-memos.index'))
            ->get(route('sdm-memos.index', ['category' => 'verified_by_am_manager_cmc']))
            ->assertRedirect(route('sdm-memos.index'))->assertSessionHasErrors('category');
    }

    public function test_cmc_sm_can_bulk_assign_selected_sdms_to_cmc_staff(): void
    {
        $cmcSm = $this->user(UserRole::CmcTeamLead, 'CMC-SM-02');
        $cmcStaff = $this->user(UserRole::CmcStaff, 'CMC-STAFF-02');
        $first = $this->memoAtStage('CMC-BULK-ASSIGN-1', $cmcSm, WorkflowStepType::CmcAssignment);
        $second = $this->memoAtStage('CMC-BULK-ASSIGN-2', $cmcSm, WorkflowStepType::CmcAssignment);
        $queue = ['category' => 'pending_cmc_staff_assignment', 'service_type' => SdmType::Cfs->value];

        $this->actingAs($cmcSm)->post(route('sdm-memos.bulk-cmc-action'), [
            ...$queue,
            'action' => 'assign',
            'memo_ids' => [$first->id, $second->id],
            'cmc_staff_id' => $cmcStaff->id,
        ])->assertRedirect(route('sdm-memos.index', $queue))
            ->assertSessionHasNoErrors();

        foreach ([$first, $second] as $memo) {
            $memo->refresh();
            $this->assertSame($cmcStaff->id, $memo->cmc_staff_id);
            $this->assertSame(WorkflowStepType::CmcAssessment, $memo->currentWorkflowStep->stage);
            $this->assertSame($cmcStaff->id, $memo->currentWorkflowStep->assigned_to);
            $this->assertTrue($memo->auditLogs()->where('event', 'memo.workflow.assign')->where('actor_id', $cmcSm->id)->exists());
        }

        $this->get(route('sdm-memos.index', $queue))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->isEmpty());
    }

    public function test_cmc_sm_can_bulk_forward_or_revert_sdms_at_the_verification_stage(): void
    {
        $cmcSm = $this->user(UserRole::CmcTeamLead, 'CMC-SM-03');
        $cmcStaff = $this->user(UserRole::CmcStaff, 'CMC-STAFF-03');
        $forward = $this->memoAtStage('CMC-BULK-FORWARD', $cmcSm, WorkflowStepType::CmcVerification, $cmcStaff);
        $secondForward = $this->memoAtStage('CMC-BULK-SECOND', $cmcSm, WorkflowStepType::CmcVerification);
        $revert = $this->memoAtStage('CMC-BULK-REVERT', $cmcSm, WorkflowStepType::CmcVerification, $cmcStaff);
        $queue = ['category' => 'processed_by_cmc_staff'];

        $this->actingAs($cmcSm)->post(route('sdm-memos.bulk-cmc-action'), [
            ...$queue,
            'action' => 'forward',
            'memo_ids' => [$forward->id, $secondForward->id],
        ])->assertRedirect(route('sdm-memos.index', $queue))->assertSessionHasNoErrors();

        foreach ([$forward, $secondForward] as $memo) {
            $memo->refresh();
            $this->assertSame(WorkflowStepType::AmCmcToDgm, $memo->currentWorkflowStep->stage);
            $this->assertTrue($memo->auditLogs()->where('event', 'memo.workflow.forward')->where('actor_id', $cmcSm->id)->exists());
        }

        $this->actingAs($cmcSm)->from(route('sdm-memos.index', $queue))->post(route('sdm-memos.bulk-cmc-action'), [
            ...$queue,
            'action' => 'return',
            'memo_ids' => [$revert->id],
            'remarks' => '   ',
        ])->assertRedirect(route('sdm-memos.index', $queue))->assertSessionHasErrors('remarks');

        $this->assertSame(WorkflowStepType::CmcVerification, $revert->fresh()->currentWorkflowStep->stage);

        $this->actingAs($cmcSm)->post(route('sdm-memos.bulk-cmc-action'), [
            ...$queue,
            'action' => 'return',
            'memo_ids' => [$revert->id],
            'remarks' => 'Penalty calculation needs another check.',
        ])->assertRedirect(route('sdm-memos.index', $queue))->assertSessionHasNoErrors();

        $revert->refresh();
        $this->assertSame(WorkflowStepType::CmcAssessment, $revert->currentWorkflowStep->stage);
        $this->assertSame($cmcStaff->id, $revert->currentWorkflowStep->assigned_to);
        $this->assertSame(2, $revert->currentWorkflowStep->round);
        $this->assertSame('Penalty calculation needs another check.', $revert->latestRevertedWorkflowStep->remarks);
        $this->get(route('sdm-memos.index', $queue))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->isEmpty());
        $this->get(route('sdm-memos.index', [...$queue, 'verification_tab' => 'processed']))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->sort()->values()->all() === [$forward->id, $secondForward->id]);

        $this->actingAs($forward->currentWorkflowStep->assignee)->post(route('sdm-memos.workflow.store', $forward), [
            'action' => 'return',
            'remarks' => 'AM/Manager CMC requests another review.',
        ])->assertSessionHasNoErrors();

        $this->actingAs($cmcSm)->get(route('sdm-memos.index', $queue))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->all() === [$forward->id]);
        $this->get(route('sdm-memos.index', [...$queue, 'verification_tab' => 'processed']))
            ->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->pluck('id')->all() === [$secondForward->id]);
    }

    public function test_reverting_to_cmc_staff_redirects_to_the_processed_by_staff_queue(): void
    {
        $cmcSm = $this->user(UserRole::CmcTeamLead, 'RECHECK-SM');
        $staff = $this->user(UserRole::CmcStaff, 'RECHECK-STAFF');
        $memo = $this->memoAtStage('RECHECK-REDIRECT', $cmcSm, WorkflowStepType::CmcVerification, $staff);
        $verificationStep = $memo->currentWorkflowStep;
        $queue = route('sdm-memos.index', ['category' => 'processed_by_cmc_staff']);

        $this->actingAs($cmcSm)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'return',
            'remarks' => 'Recheck the penalty calculation.',
        ])->assertSessionHasNoErrors()
            ->assertRedirect($queue)
            ->assertSessionHas('status', 'SDM workflow updated.');

        $memo->refresh();
        $this->assertSame(WorkflowStepType::CmcAssessment, $memo->currentWorkflowStep->stage);
        $this->assertSame($staff->id, $memo->currentWorkflowStep->assigned_to);
        $this->assertSame(2, $memo->currentWorkflowStep->round);
        $this->assertDatabaseHas('memo_workflow_steps', [
            'id' => $verificationStep->id,
            'decision' => 'returned',
            'acted_by' => $cmcSm->id,
            'remarks' => 'Recheck the penalty calculation.',
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'auditable_type' => ServiceDeficiencyMemo::class,
            'auditable_id' => $memo->id,
            'actor_id' => $cmcSm->id,
            'event' => 'memo.workflow.return',
        ]);
        $this->get($queue)->assertOk()->assertDontSee($memo->serial_number);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_cmc_sm_cannot_verify_while_the_sdm_is_assigned_to_cmc_staff(bool $rechecking): void
    {
        $cmcSm = $this->user(UserRole::CmcTeamLead, 'STAFF-ONLY-SM');
        $staff = $this->user(UserRole::CmcStaff, 'STAFF-ONLY-ASSIGNEE');
        $contract = ServiceContract::query()->create([
            'contract_group' => str()->ulid()->toString(),
            'contractor_id' => Contractor::factory()->create()->id,
            'service_type' => SdmType::Cfs->value,
            'contract_number' => 'CFA/STAFF-ONLY',
            'title' => 'Staff assessment contract',
            'effective_from' => '2026-01-01',
            'effective_to' => '2026-12-31',
        ]);
        $contract->seedPenaltyClauses();
        $memo = $this->memoAtStage(
            'STAFF-ONLY-VERIFY', $cmcSm,
            $rechecking ? WorkflowStepType::CmcVerification : WorkflowStepType::CmcAssignment,
            $staff,
        );
        $memo->update(['service_contract_id' => $contract->id]);
        $workflowUrl = route('sdm-memos.workflow.store', $memo);
        $this->actingAs($cmcSm)->post($workflowUrl, $rechecking
            ? ['action' => 'return', 'remarks' => 'Recheck the report.']
            : ['action' => 'assign', 'cmc_staff_id' => $staff->id])
            ->assertSessionHasNoErrors();
        $memo->refresh();
        $step = $memo->currentWorkflowStep;

        $this->get(route('sdm-memos.show', $memo))->assertOk()->assertDontSee('Verify and forward');
        $this->post($workflowUrl, ['action' => 'forward'])->assertForbidden();

        $this->assertDatabaseHas('memo_workflow_steps', [
            'id' => $step->id, 'assigned_to' => $staff->id, 'decision' => 'pending',
        ]);
        $this->assertDatabaseMissing('audit_logs', [
            'auditable_type' => ServiceDeficiencyMemo::class,
            'auditable_id' => $memo->id,
            'actor_id' => $cmcSm->id,
            'event' => 'memo.workflow.forward',
        ]);
        $this->actingAs($staff)->get(route('sdm-memos.show', $memo))
            ->assertOk()->assertSee('Verify and forward');
    }

    public function test_all_memos_table_marks_a_reverted_sdm_and_displays_its_latest_revert_remarks(): void
    {
        $cmcSm = $this->user(UserRole::CmcTeamLead, 'CMC-SM-REVERT-LABEL');
        $cmcStaff = $this->user(UserRole::CmcStaff, 'CMC-STAFF-REVERT-LABEL');
        $memo = $this->memoAtStage('CMC-REVERT-LABEL', $cmcSm, WorkflowStepType::CmcVerification, $cmcStaff);

        $this->actingAs($cmcSm)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'return',
            'remarks' => 'Recheck the attendance evidence before reassessment.',
        ])->assertSessionHasNoErrors();

        $this->actingAs($cmcSm)->get(route('sdm-memos.index'))
            ->assertOk()
            ->assertSee($memo->serial_number)
            ->assertSee('aria-label="Reverted SDM"', false)
            ->assertSee('Reason for reversion:')
            ->assertSee('Recheck the attendance evidence before reassessment.');
    }

    public function test_assigned_cmc_staff_can_revert_an_sdm_to_the_cmc_sm_who_sent_it(): void
    {
        $cmcSm = $this->user(UserRole::CmcTeamLead, 'CMC-SM-SENDER');
        $cmcStaff = $this->user(UserRole::CmcStaff, 'CMC-STAFF-RETURNING');
        $contract = ServiceContract::query()->create([
            'contract_group' => str()->ulid()->toString(),
            'contractor_id' => Contractor::factory()->create()->id,
            'service_type' => SdmType::Cfs->value,
            'contract_number' => 'CFA/CMC-RETURN',
            'title' => 'CMC return test contract',
            'effective_from' => '2026-01-01',
            'effective_to' => '2026-12-31',
        ]);
        $contract->seedPenaltyClauses();
        $memo = $this->memoAtStage('CMC-STAFF-RETURN', $cmcSm, WorkflowStepType::CmcAssignment);
        $memo->update(['service_contract_id' => $contract->id]);
        $workflowUrl = route('sdm-memos.workflow.store', $memo);
        $pendingUrl = route('sdm-memos.index', ['category' => 'pending']);
        $remarks = 'Please confirm the applicable contract clause.';

        $this->actingAs($cmcSm)->post($workflowUrl, [
            'action' => 'assign', 'cmc_staff_id' => $cmcStaff->id,
        ])->assertSessionHasNoErrors();
        $assessmentStep = $memo->fresh()->currentWorkflowStep;

        $this->actingAs($cmcStaff)->get(route('sdm-memos.show', $memo))
            ->assertOk()->assertSee('Revert to SM CMC')->assertSee('Revert remark (mandatory)');
        $this->post($workflowUrl, ['action' => 'return_to_cmc_sm', 'remarks' => $remarks])
            ->assertRedirect($pendingUrl)->assertSessionHas('status', 'SDM reverted to CMC SM.');
        $this->get($pendingUrl)->assertOk()->assertDontSee($memo->serial_number);

        $memo->refresh();
        $this->assertSame(MemoStatus::CmcAssignment, $memo->status);
        $this->assertSame(WorkflowStepType::CmcAssignment, $memo->currentWorkflowStep->stage);
        $this->assertSame($cmcSm->id, $memo->currentWorkflowStep->assigned_to);
        $this->assertNull($memo->cmc_staff_id);
        $this->assertDatabaseHas('memo_workflow_steps', [
            'id' => $assessmentStep->id, 'decision' => 'returned', 'acted_by' => $cmcStaff->id, 'remarks' => $remarks,
        ]);
        $this->assertSame($cmcSm->id, $memo->auditLogs()->where('event', 'memo.workflow.return')->sole()->after_values['returned_to']);

        $this->actingAs($cmcSm)->get(route('sdm-memos.index', ['category' => 'pending_cmc_staff_assignment']))
            ->assertOk()->assertSee($memo->serial_number);
        $this->get(route('sdm-memos.show', $memo))->assertOk()->assertSee($remarks);
        $this->post($workflowUrl, ['action' => 'assign', 'cmc_staff_id' => $cmcStaff->id])->assertSessionHasNoErrors();

        $this->actingAs($cmcStaff)->get(route('sdm-memos.index', ['category' => 'pending']))
            ->assertOk()->assertSee($memo->serial_number);
        $this->actingAs($cmcStaff)->post($workflowUrl, [
            'action' => 'forward',
            'items' => [['contract_penalty_clause_id' => $contract->penaltyClauses()->firstOrFail()->id, 'proposed_amount' => 100]],
            'proposed_total' => 100,
            'negative_points' => 1,
            'staff_action' => 'warning',
        ])->assertSessionHasNoErrors();

        $memo->refresh();
        $this->assertSame(WorkflowStepType::CmcVerification, $memo->currentWorkflowStep->stage);
        $this->assertSame($cmcSm->id, $memo->currentWorkflowStep->assigned_to);
        $verificationQueue = route('sdm-memos.index', ['category' => 'processed_by_cmc_staff']);
        $this->actingAs($cmcSm)->get($verificationQueue)->assertOk()->assertSee($memo->serial_number);
        $this->post($workflowUrl, ['action' => 'forward'])->assertSessionHasNoErrors();
        $this->get($verificationQueue)->assertOk()->assertDontSee($memo->serial_number);
        $this->actingAs($memo->fresh()->currentWorkflowStep->assignee)
            ->get(route('sdm-memos.index', ['category' => 'processed_by_cmc']))
            ->assertOk()->assertSee($memo->serial_number);
    }

    public function test_cmc_staff_reverts_to_the_cmc_sm_who_reassigned_the_sdm(): void
    {
        $originalCmcSm = $this->user(UserRole::CmcTeamLead, 'CMC-SM-ORIGINAL');
        $reassigningCmcSm = $this->user(UserRole::CmcTeamLead, 'CMC-SM-REASSIGNING');
        $originalStaff = $this->user(UserRole::CmcStaff, 'CMC-STAFF-ORIGINAL');
        $currentStaff = $this->user(UserRole::CmcStaff, 'CMC-STAFF-CURRENT');
        $memo = $this->memoAtStage('CMC-RETURN-REASSIGNED', $originalCmcSm, WorkflowStepType::CmcAssessment, $originalStaff);
        $workflowUrl = route('sdm-memos.workflow.store', $memo);

        $this->actingAs($reassigningCmcSm)->patch(route('sdm-memos.cmc-assignment.update', $memo), [
            'cmc_staff_id' => $currentStaff->id,
        ])->assertSessionHasNoErrors();

        $this->actingAs($currentStaff)->post($workflowUrl, [
            'action' => 'return_to_cmc_sm', 'remarks' => 'Please review the reassigned case.',
        ])->assertSessionHasNoErrors();

        $memo->refresh();
        $this->assertSame($reassigningCmcSm->id, $memo->currentWorkflowStep->assigned_to);
        $this->actingAs($originalCmcSm)->post($workflowUrl, ['action' => 'assign', 'cmc_staff_id' => $originalStaff->id])
            ->assertForbidden();
    }

    public function test_cmc_staff_can_revert_an_sdm_sent_back_for_rechecking(): void
    {
        $originalCmcSm = $this->user(UserRole::CmcTeamLead, 'CMC-SM-ASSIGNER');
        $verifyingCmcSm = $this->user(UserRole::CmcTeamLead, 'CMC-SM-VERIFYING');
        $cmcStaff = $this->user(UserRole::CmcStaff, 'CMC-STAFF-RECHECKING');
        $memo = $this->memoAtStage('CMC-RETURN-RECHECK', $verifyingCmcSm, WorkflowStepType::CmcVerification, $cmcStaff);
        $memo->workflowSteps()->where('stage', WorkflowStepType::CmcAssignment->value)->firstOrFail()
            ->update(['acted_by' => $originalCmcSm->id]);
        $workflowUrl = route('sdm-memos.workflow.store', $memo);

        $this->actingAs($verifyingCmcSm)->post($workflowUrl, [
            'action' => 'return', 'remarks' => 'Recheck the report.',
        ])->assertSessionHasNoErrors();

        $this->actingAs($cmcStaff)->post($workflowUrl, [
            'action' => 'return_to_cmc_sm', 'remarks' => 'Please clarify the requested changes.',
        ])->assertSessionHasNoErrors();

        $this->assertSame($verifyingCmcSm->id, $memo->fresh()->currentWorkflowStep->assigned_to);
    }

    public function test_only_the_assigned_cmc_staff_can_revert_and_must_provide_a_remark(): void
    {
        $cmcSm = $this->user(UserRole::CmcTeamLead, 'CMC-SM-RESTRICTED');
        $cmcStaff = $this->user(UserRole::CmcStaff, 'CMC-STAFF-ASSIGNEE');
        $otherStaff = $this->user(UserRole::CmcStaff, 'CMC-STAFF-OTHER');
        $memo = $this->memoAtStage('CMC-RETURN-RESTRICTED', $cmcSm, WorkflowStepType::CmcAssessment, $cmcStaff);
        $workflowUrl = route('sdm-memos.workflow.store', $memo);
        $payload = ['action' => 'return_to_cmc_sm', 'remarks' => 'Please review the evidence.'];

        $this->actingAs($otherStaff)->get(route('sdm-memos.show', $memo))->assertOk()->assertDontSee('Revert to SM CMC');
        $this->post($workflowUrl, $payload)->assertForbidden();
        $this->actingAs($cmcSm)->post($workflowUrl, $payload)->assertForbidden();
        $this->actingAs($cmcStaff)->post($workflowUrl, ['action' => 'return_to_cmc_sm', 'remarks' => '   '])
            ->assertSessionHasErrors(['remarks' => 'The remarks field is required.']);

        $this->assertSame($memo->current_workflow_step_id, $memo->fresh()->current_workflow_step_id);
        $this->assertSame('pending', $memo->currentWorkflowStep->fresh()->decision);
    }

    public function test_cmc_staff_cannot_revert_to_a_disabled_cmc_sm(): void
    {
        $cmcSm = $this->user(UserRole::CmcTeamLead, 'CMC-SM-DISABLED');
        $cmcStaff = $this->user(UserRole::CmcStaff, 'CMC-STAFF-NO-RETURN');
        $memo = $this->memoAtStage('CMC-RETURN-DISABLED', $cmcSm, WorkflowStepType::CmcAssessment, $cmcStaff);
        $cmcSm->update(['is_enabled' => false]);

        $this->actingAs($cmcStaff)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'return_to_cmc_sm', 'remarks' => 'Please confirm the applicable clause.',
        ])->assertSessionHasErrors(['action' => 'The CMC SM who sent this SDM must be enabled before it can be reverted.']);

        $this->assertSame($memo->current_workflow_step_id, $memo->fresh()->current_workflow_step_id);
    }

    public function test_workflow_upgrade_backfills_verification_for_an_existing_pending_cmc_assessment(): void
    {
        $cmcSm = $this->user(UserRole::CmcTeamLead, 'CMC-SM-04');
        $cmcStaff = $this->user(UserRole::CmcStaff, 'CMC-STAFF-04');
        $amCmc = $this->user(UserRole::ManagerOperations, 'AM-CMC-04');
        $memo = ServiceDeficiencyMemo::query()->create([
            'service_type' => SdmType::Cfs->value,
            'serial_number' => 'LEGACY-CMC-ASSESSMENT',
            'station_id' => $this->station->id,
            'station_name' => $this->station->name,
            'line_code' => 'YL',
            'line_name' => 'Yellow Line',
            'status' => MemoStatus::CmcScrutiny->value,
            'workflow_version' => 2,
            'cmc_staff_id' => $cmcStaff->id,
            'submitted_at' => now(),
        ]);
        $this->step($memo, $cmcSm, WorkflowStepType::CmcAssignment)->update(['decision' => 'forwarded']);
        $assessment = $this->step($memo, $cmcStaff, WorkflowStepType::CmcAssessment);
        $this->step($memo, $amCmc, WorkflowStepType::AmCmcToDgm);
        $memo->update(['current_workflow_step_id' => $assessment->id]);

        $migration = require database_path('migrations/2026_10_09_000000_add_cmc_verification_workflow_steps.php');
        $migration->up();

        $memo->refresh();
        $verification = $memo->workflowSteps()->where('stage', WorkflowStepType::CmcVerification->value)->sole();
        $this->assertSame($assessment->id, $memo->current_workflow_step_id);
        $this->assertSame($cmcSm->id, $verification->assigned_to);
        $this->assertSame('pending', $verification->decision);
        $this->assertSame(3, $verification->sequence);
        $this->assertSame(4, $memo->workflowSteps()->where('stage', WorkflowStepType::AmCmcToDgm->value)->value('sequence'));
    }

    public function test_bulk_cmc_actions_reject_other_roles_and_sdms_assigned_to_another_cmc_sm(): void
    {
        $assignedCmcSm = $this->user(UserRole::CmcTeamLead, 'CMC-SM-05');
        $otherCmcSm = $this->user(UserRole::CmcTeamLead, 'CMC-SM-06');
        $operationsManager = $this->user(UserRole::ManagerOperations, 'AM-CMC-05');
        $cmcStaff = $this->user(UserRole::CmcStaff, 'CMC-STAFF-05');
        $memo = $this->memoAtStage('CMC-NOT-ASSIGNED', $assignedCmcSm, WorkflowStepType::CmcAssignment);

        $this->actingAs($operationsManager)->post(route('sdm-memos.bulk-cmc-action'), [
            'action' => 'assign',
            'memo_ids' => [$memo->id],
            'cmc_staff_id' => $cmcStaff->id,
        ])->assertForbidden();

        $this->actingAs($otherCmcSm)->post(route('sdm-memos.bulk-cmc-action'), [
            'action' => 'assign',
            'memo_ids' => [$memo->id],
            'cmc_staff_id' => $cmcStaff->id,
        ])->assertSessionHasErrors('memo_ids');

        $this->assertNull($memo->fresh()->cmc_staff_id);
    }

    #[TestWith([WorkflowStepType::CmcAssignment])]
    #[TestWith([WorkflowStepType::CmcAssessment])]
    #[TestWith([WorkflowStepType::CmcVerification])]
    public function test_cmc_sm_can_revert_to_the_sending_cmc_manager_before_staff_verification(WorkflowStepType $stage): void
    {
        [$memo, $sm, $cmcManager] = $this->memoForCmcRevert($stage);
        $current = $memo->currentWorkflowStep;

        $this->actingAs($sm)->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertSee('Revert to AM/Manager CMC')->assertDontSee('Revert to CMC Staff');
        $this->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'return_to_cmc_manager', 'remarks' => 'Please clarify the original proposal.',
        ])->assertSessionHasNoErrors();

        $memo->refresh();
        $this->assertSame(WorkflowStepType::AmCmcToScrutiny, $memo->currentWorkflowStep->stage);
        $this->assertSame($cmcManager->id, $memo->currentWorkflowStep->assigned_to);
        $this->assertSame(MemoStatus::AmCmcReview, $memo->status);
        $this->assertDatabaseHas('memo_workflow_steps', ['id' => $current->id, 'decision' => 'returned', 'acted_by' => $sm->id]);
        $this->assertDatabaseHas('audit_logs', ['auditable_id' => $memo->id, 'event' => 'memo.workflow.return', 'actor_id' => $sm->id]);
        $this->actingAs($cmcManager)->post(route('sdm-memos.workflow.store', $memo), ['action' => 'forward'])
            ->assertSessionHasNoErrors();
        $this->assertSame(WorkflowStepType::CmcAssignment, $memo->fresh()->currentWorkflowStep->stage);
        $this->assertSame($cmcManager->id, $memo->auditLogs()->where('event', 'memo.workflow.return')->sole()->after_values['returned_to']);
    }

    public function test_cmc_sm_cannot_revert_to_staff_who_returned_without_verifying_the_sdm(): void
    {
        [$memo, $sm] = $this->memoForCmcRevert(WorkflowStepType::CmcAssignment);
        $staff = $this->user(UserRole::CmcStaff, 'CMC-HISTORY-STAFF');
        $url = route('sdm-memos.workflow.store', $memo);
        $this->actingAs($sm)->post($url, ['action' => 'assign', 'cmc_staff_id' => $staff->id])->assertSessionHasNoErrors();
        $this->actingAs($staff)->post($url, ['action' => 'return_to_cmc_sm', 'remarks' => 'Please clarify.'])->assertSessionHasNoErrors();
        $this->assertNull($memo->fresh()->cmc_staff_id);

        $this->actingAs($sm)->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertDontSee('Revert to CMC Staff')->assertSee('Revert to AM/Manager CMC');
        $currentId = $memo->fresh()->current_workflow_step_id;
        $this->post($url, ['action' => 'return', 'remarks' => 'Clarification provided; please recheck.'])->assertForbidden();

        $memo->refresh();
        $this->assertSame($currentId, $memo->current_workflow_step_id);
        $this->assertSame(WorkflowStepType::CmcAssignment, $memo->currentWorkflowStep->stage);
        $this->assertNull($memo->cmc_staff_id);
        $this->assertSame(1, $memo->workflowSteps()->where('stage', WorkflowStepType::CmcAssessment)->where('decision', 'pending')->count());
        $this->assertSame(1, $memo->auditLogs()->where('event', 'memo.workflow.return')->count());
    }

    public function test_staff_revert_returns_to_the_sm_who_sent_the_sdm_back_after_reassignment(): void
    {
        [$memo, $sm, $am] = $this->memoForCmcRevert(WorkflowStepType::CmcAssignment);
        $staff = $this->user(UserRole::CmcStaff, 'CMC-HANDOFF-STAFF');
        $newSm = $this->user(UserRole::CmcTeamLead, 'CMC-HANDOFF-SM');
        $url = route('sdm-memos.workflow.store', $memo);
        $this->actingAs($sm)->post($url, ['action' => 'assign', 'cmc_staff_id' => $staff->id])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($staff)->post($url, ['action' => 'return_to_cmc_sm', 'remarks' => 'Please clarify.'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($am)->patch(route('sdm-memos.cmc-team-lead.update', $memo), ['cmc_team_lead_id' => $newSm->id])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->actingAs($newSm)->post($url, ['action' => 'assign', 'cmc_staff_id' => $staff->id])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->actingAs($staff)->post($url, ['action' => 'return_to_cmc_sm', 'remarks' => 'Further clarification needed.'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame($newSm->id, $memo->fresh()->currentWorkflowStep->assigned_to);
    }

    public function test_cmc_sm_revert_destination_is_staff_after_staff_verification(): void
    {
        $sm = $this->user(UserRole::CmcTeamLead, 'CMC-VERIFIED-SM');
        $staff = $this->user(UserRole::CmcStaff, 'CMC-VERIFIED-STAFF');
        $memo = $this->memoAtStage('CMC-VERIFIED-REVERT', $sm, WorkflowStepType::CmcVerification, $staff);

        $this->actingAs($sm)->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertSee('Revert to CMC Staff')->assertSee('Revert to AM/Manager CMC');
        $this->post(route('sdm-memos.workflow.store', $memo), ['action' => 'return', 'remarks' => 'Recheck.'])
            ->assertSessionHasNoErrors();

        $this->assertSame($staff->id, $memo->fresh()->currentWorkflowStep->assigned_to);
        $this->assertSame(WorkflowStepType::CmcAssessment, $memo->fresh()->currentWorkflowStep->stage);
    }

    #[TestWith([WorkflowStepType::CmcAssignment])]
    #[TestWith([WorkflowStepType::CmcAssessment])]
    #[TestWith([WorkflowStepType::CmcVerification])]
    public function test_cmc_sm_can_choose_cmc_manager_even_after_staff_verification(WorkflowStepType $stage): void
    {
        [$memo, $sm, $cmcManager] = $this->memoForCmcRevert($stage);
        $staff = $this->user(UserRole::CmcStaff, 'STAFF-VERIFIED-LINE-CHOICE');
        $memo->workflowSteps()->create([
            'round' => 1, 'sequence' => 0, 'stage' => WorkflowStepType::CmcAssessment->value,
            'role' => UserRole::CmcStaff->value, 'assigned_to' => $staff->id,
            'assigned_name' => $staff->name, 'decision' => 'forwarded', 'acted_by' => $staff->id,
            'acted_at' => now(),
        ]);

        $this->actingAs($sm)->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertSee('Revert to CMC Staff')->assertSee('Revert to AM/Manager CMC');
        $this->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'return_to_cmc_manager', 'remarks' => 'CMC manager to correct the details.',
        ])->assertSessionHasNoErrors();

        $memo->refresh();
        $this->assertSame(WorkflowStepType::AmCmcToScrutiny, $memo->currentWorkflowStep->stage);
        $this->assertSame($cmcManager->id, $memo->currentWorkflowStep->assigned_to);
        $this->assertSame('pending', $memo->currentWorkflowStep->decision);
        $this->assertNull($memo->cmc_staff_id);
    }

    public function test_cmc_sm_cannot_use_the_removed_line_manager_revert_action(): void
    {
        [$memo, $sm] = $this->memoForCmcRevert(WorkflowStepType::CmcAssignment);

        $this->actingAs($sm)->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertSee('Revert to AM/Manager CMC')->assertDontSee('Revert to AM/Manager (Line)');
        $this->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'return_to_line', 'remarks' => 'Removed action.',
        ])->assertForbidden();

        $this->assertSame($memo->current_workflow_step_id, $memo->fresh()->current_workflow_step_id);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.workflow.return']);
    }

    public function test_staff_revert_uses_the_verifier_even_if_a_different_staff_member_is_assigned(): void
    {
        $sm = $this->user(UserRole::CmcTeamLead, 'VERIFIER-SM');
        $assigned = $this->user(UserRole::CmcStaff, 'VERIFIER-ASSIGNEE');
        $verifier = $this->user(UserRole::CmcStaff, 'ACTUAL-VERIFIER');
        $memo = $this->memoAtStage('ACTUAL-VERIFIER-DESTINATION', $sm, WorkflowStepType::CmcVerification, $assigned);
        $memo->workflowSteps()->where('stage', WorkflowStepType::CmcAssessment)->update(['acted_by' => $verifier->id]);

        $this->actingAs($sm)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'return', 'remarks' => 'Verifier to recheck.',
        ])->assertSessionHasNoErrors();

        $this->assertSame($verifier->id, $memo->fresh()->currentWorkflowStep->assigned_to);
        $this->assertSame($verifier->id, $memo->fresh()->cmc_staff_id);
        $this->assertSame($verifier->id, $memo->auditLogs()->where('event', 'memo.workflow.return')->sole()->after_values['returned_to']);
    }

    #[TestWith([MemoStatus::Closed, 'return_to_cmc_manager'])]
    #[TestWith([MemoStatus::Cancelled, 'return_to_cmc_manager'])]
    #[TestWith([MemoStatus::Closed, 'return'])]
    #[TestWith([MemoStatus::Cancelled, 'return'])]
    public function test_cmc_sm_cannot_revert_a_finalized_sdm(MemoStatus $status, string $action): void
    {
        [$memo, $sm] = $this->memoForCmcRevert(WorkflowStepType::CmcVerification);
        $staff = $this->user(UserRole::CmcStaff, 'FINALIZED-VERIFIER');
        $memo->workflowSteps()->where('stage', WorkflowStepType::CmcAssessment)->update([
            'role' => UserRole::CmcStaff->value, 'assigned_to' => $staff->id,
            'decision' => 'forwarded', 'acted_by' => $staff->id,
        ]);
        $memo->update(['status' => $status->value]);

        $this->actingAs($sm)->post(route('sdm-memos.workflow.store', $memo), [
            'action' => $action, 'remarks' => 'Already finalized.',
        ])->assertForbidden();

        $this->assertSame($status, $memo->fresh()->status);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.workflow.return']);
    }

    #[TestWith(['return_to_cmc_manager'])]
    #[TestWith(['return'])]
    public function test_cmc_sm_revert_requires_the_assigned_enabled_user_and_remarks(string $action): void
    {
        [$memo, $sm] = $this->memoForCmcRevert(WorkflowStepType::CmcVerification);
        $staff = $this->user(UserRole::CmcStaff, 'AUTHORIZATION-VERIFIER');
        $memo->workflowSteps()->where('stage', WorkflowStepType::CmcAssessment)->update([
            'role' => UserRole::CmcStaff->value, 'assigned_to' => $staff->id,
            'decision' => 'forwarded', 'acted_by' => $staff->id,
        ]);
        $url = route('sdm-memos.workflow.store', $memo);
        $payload = ['action' => $action, 'remarks' => 'Please review.'];
        $otherSm = $this->user(UserRole::CmcTeamLead, 'CMC-OTHER-REVERT');

        $this->actingAs($otherSm)->post($url, $payload)->assertForbidden();
        $this->actingAs($sm)->post($url, ['action' => $action, 'remarks' => '   '])
            ->assertSessionHasErrors(['remarks' => 'The remarks field is required.']);
        $sm->update(['is_enabled' => false]);
        $this->assertFalse($sm->can($action === 'return' ? 'returnFromCmc' : 'returnToCmcManager', $memo->fresh()));
        $this->post($url, $payload)->assertRedirect(route('login'));

        $this->assertSame($memo->current_workflow_step_id, $memo->fresh()->current_workflow_step_id);
        $this->assertSame('pending', $memo->currentWorkflowStep->fresh()->decision);
        $this->assertSame(0, $memo->auditLogs()->where('event', 'memo.workflow.return')->count());
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_cmc_sm_cannot_revert_to_a_disabled_recipient(bool $staffRecipient): void
    {
        [$memo, $sm, $cmcManager] = $this->memoForCmcRevert(WorkflowStepType::CmcVerification);
        $recipient = $cmcManager;
        if ($staffRecipient) {
            $recipient = $this->user(UserRole::CmcStaff, 'DISABLED-RECIPIENT');
            $memo->workflowSteps()->where('stage', WorkflowStepType::CmcAssessment)->update([
                'role' => UserRole::CmcStaff->value, 'assigned_to' => $recipient->id, 'decision' => 'forwarded', 'acted_by' => $recipient->id, 'acted_at' => now(),
            ]);
        }
        $recipient->update(['is_enabled' => false]);

        $this->actingAs($sm)->post(route('sdm-memos.workflow.store', $memo), ['action' => $staffRecipient ? 'return' : 'return_to_cmc_manager', 'remarks' => 'Please review.'])
            ->assertSessionHasErrors('action');

        $this->assertSame($memo->current_workflow_step_id, $memo->fresh()->current_workflow_step_id);
        $this->assertSame('pending', $memo->currentWorkflowStep->fresh()->decision);
        $this->assertSame(0, $memo->auditLogs()->where('event', 'memo.workflow.return')->count());
    }

    public function test_bulk_staff_revert_rejects_unverified_sdms_without_changing_any_memo(): void
    {
        [$direct, $sm] = $this->memoForCmcRevert(WorkflowStepType::CmcVerification);
        $staff = $this->user(UserRole::CmcStaff, 'BULK-HISTORY-STAFF');
        $verified = $this->memoAtStage('BULK-HISTORY-VERIFIED', $sm, WorkflowStepType::CmcVerification, $staff);

        $this->actingAs($sm)->post(route('sdm-memos.bulk-cmc-action'), [
            'category' => 'processed_by_cmc_staff', 'action' => 'return',
            'memo_ids' => [$direct->id, $verified->id], 'remarks' => 'Please recheck.',
        ])->assertForbidden();

        $this->assertSame(WorkflowStepType::CmcVerification, $direct->fresh()->currentWorkflowStep->stage);
        $this->assertSame(WorkflowStepType::CmcVerification, $verified->fresh()->currentWorkflowStep->stage);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.workflow.return']);
    }

    private function memoForCmcRevert(WorkflowStepType $stage): array
    {
        $sm = $this->user(UserRole::CmcTeamLead, 'CMC-REVERT-SM');
        $memo = $this->memoAtStage('CMC-REVERT-DESTINATION', $sm, $stage);
        $contract = ServiceContract::query()->create([
            'contract_group' => str()->ulid()->toString(), 'contractor_id' => Contractor::factory()->create()->id,
            'service_type' => SdmType::Cfs->value, 'contract_number' => 'CMC-REVERT-CONTRACT',
            'title' => 'CMC revert contract', 'effective_from' => '2026-01-01', 'effective_to' => '2026-12-31',
        ]);
        $contract->seedPenaltyClauses();
        $memo->update(['service_contract_id' => $contract->id]);
        $am = $memo->creator;
        $memo->workflowSteps()->create([
            'round' => 1, 'sequence' => 0, 'stage' => WorkflowStepType::AmCmcToScrutiny->value,
            'role' => UserRole::ManagerOperations->value, 'assigned_to' => $am->id,
            'assigned_name' => $am->name, 'assigned_employee_number' => $am->employee_number,
            'decision' => 'forwarded', 'acted_by' => $am->id, 'acted_at' => now(),
        ]);
        if ($stage !== WorkflowStepType::CmcAssignment) {
            $memo->workflowSteps()->where('stage', WorkflowStepType::CmcAssessment)->update([
                'role' => UserRole::CmcTeamLead->value, 'assigned_to' => $sm->id,
                'assigned_name' => $sm->name, 'assigned_employee_number' => $sm->employee_number,
            ]);
        }

        foreach ($memo->workflowSteps()->reorder('sequence', 'desc')->get() as $step) {
            $step->increment('sequence', 2);
        }
        $lineManager = $this->user(UserRole::AssistantManager, 'CMC-REVERT-LINE');
        $originalAssignee = $this->user(UserRole::AssistantManager, 'CMC-ORIGINAL-LINE');
        $memo->workflowSteps()->create([
            'round' => 1, 'sequence' => 1, 'stage' => WorkflowStepType::LineReview->value,
            'role' => UserRole::AssistantManager->value, 'assigned_to' => $originalAssignee->id,
            'assigned_name' => $originalAssignee->name, 'assigned_employee_number' => $originalAssignee->employee_number,
            'decision' => 'forwarded', 'acted_by' => $lineManager->id, 'acted_at' => now(),
        ]);

        return [$memo->refresh(), $sm, $am, $lineManager];
    }

    private function user(UserRole $role, string $employeeNumber): User
    {
        $user = User::factory()->create(['employee_number' => $employeeNumber]);
        $user->assignRole($role->value);

        return $user;
    }

    private function memoAtStage(
        string $serialNumber,
        User $cmcSm,
        WorkflowStepType $currentStage,
        ?User $cmcStaff = null,
    ): ServiceDeficiencyMemo {
        $amCmc = $this->user(UserRole::ManagerOperations, 'AM-'.str($serialNumber)->afterLast('-'));
        $dgm = $this->user(UserRole::DeputyGeneralManager, 'DGM-'.str($serialNumber)->afterLast('-'));
        $memo = ServiceDeficiencyMemo::query()->create([
            'service_type' => SdmType::Cfs->value,
            'serial_number' => $serialNumber,
            'created_by' => $amCmc->id,
            'station_id' => $this->station->id,
            'station_name' => $this->station->name,
            'line_code' => 'YL',
            'line_name' => 'Yellow Line',
            'incident_date' => '2026-10-01',
            'status' => $currentStage === WorkflowStepType::CmcAssignment
                ? MemoStatus::CmcAssignment->value
                : MemoStatus::CmcScrutiny->value,
            'workflow_version' => 2,
            'cmc_staff_id' => $cmcStaff?->id,
            'submitted_at' => now(),
        ]);

        $assignments = [
            WorkflowStepType::CmcAssignment->value => $cmcSm,
            WorkflowStepType::CmcAssessment->value => $cmcStaff,
            WorkflowStepType::CmcVerification->value => $cmcSm,
            WorkflowStepType::AmCmcToDgm->value => $amCmc,
            WorkflowStepType::DgmApproval->value => $dgm,
        ];
        $current = null;

        foreach ($assignments as $stageValue => $assignee) {
            $stage = WorkflowStepType::from($stageValue);
            $step = $this->step($memo, $assignee, $stage);
            if ($stage === $currentStage) {
                $current = $step;
            } elseif ($current === null) {
                $step->update(['decision' => 'forwarded', 'acted_at' => now()]);
            }
        }

        $memo->update(['current_workflow_step_id' => $current?->id]);

        return $memo->refresh();
    }

    private function step(ServiceDeficiencyMemo $memo, ?User $assignee, WorkflowStepType $stage): MemoWorkflowStep
    {
        return $memo->workflowSteps()->create([
            'round' => 1,
            'sequence' => $memo->workflowSteps()->count() + 1,
            'stage' => $stage->value,
            'role' => $stage->role()->value,
            'assigned_to' => $assignee?->id,
            'assigned_name' => $assignee?->name ?? 'Awaiting assignment',
            'assigned_employee_number' => $assignee?->employee_number,
            'decision' => 'pending',
        ]);
    }
}
