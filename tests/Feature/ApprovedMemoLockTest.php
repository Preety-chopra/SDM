<?php

namespace Tests\Feature;

use App\Enums\DeficiencyType;
use App\Enums\MemoStatus;
use App\Enums\UserRole;
use App\Enums\WorkflowStepType;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use App\Services\MemoWorkflowService;
use App\Services\ServiceDeficiencyMemoService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ApprovedMemoLockTest extends TestCase
{
    use RefreshDatabase;

    public static function approvedStatuses(): array
    {
        return [
            'awaiting penalty letter' => [MemoStatus::PendingPenaltyLetter],
            'objection window' => [MemoStatus::ObjectionWindow],
            'awaiting deduction' => [MemoStatus::PendingDeduction],
            'closed' => [MemoStatus::Closed],
        ];
    }

    #[DataProvider('approvedStatuses')]
    public function test_approved_memos_deny_changes_for_every_role(MemoStatus $status): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $memo = ServiceDeficiencyMemo::factory()->create(['status' => $status]);

        foreach (UserRole::cases() as $role) {
            $user = $this->user($role);
            $memo->update(['created_by' => $user->id, 'cmc_staff_id' => $user->id]);

            foreach ([
                'update', 'updateRemarks', 'submit', 'delete', 'markUrgent', 'act',
                'assignCmcStaff', 'reassignCmcTeamLead', 'reassignStationManager',
                'handoverLineManager', 'uploadAttachments', 'returnToLineManager',
                'returnToCmcManager', 'returnFromCmc', 'returnToCmcTeamLead',
            ] as $ability) {
                $this->assertFalse(Gate::forUser($user)->allows($ability, $memo), "{$role->value} may not {$ability} an approved SDM.");
            }
        }
    }

    #[DataProvider('approvedStatuses')]
    public function test_cmc_reassignment_request_cannot_change_an_approved_memo(MemoStatus $status): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $teamLead = $this->user(UserRole::CmcTeamLead);
        $staff = $this->user(UserRole::CmcStaff);
        $replacement = $this->user(UserRole::CmcStaff);
        $memo = ServiceDeficiencyMemo::factory()->create(['status' => $status, 'cmc_staff_id' => $staff->id]);

        $this->actingAs($teamLead)->patch(route('sdm-memos.cmc-assignment.update', $memo), [
            'cmc_staff_id' => $replacement->id,
        ])->assertForbidden();

        $this->assertSame($staff->id, $memo->fresh()->cmc_staff_id);
        $this->assertDatabaseMissing('audit_logs', ['auditable_id' => $memo->id, 'event' => 'memo.cmc_staff.reassigned']);
    }

    public function test_dgm_approval_locks_edits_attachments_and_deficiencies_but_keeps_penalty_processing_available(): void
    {
        Storage::fake('local');
        $this->seed(RolesAndPermissionsSeeder::class);
        $dgm = $this->user(UserRole::DeputyGeneralManager);
        $staff = $this->user(UserRole::CmcStaff);
        $teamLead = $this->user(UserRole::CmcTeamLead);
        $memo = ServiceDeficiencyMemo::factory()->create([
            'status' => MemoStatus::DgmApproval, 'created_by' => $staff->id, 'cmc_staff_id' => $staff->id,
        ]);
        $step = $memo->workflowSteps()->create([
            'round' => 1, 'sequence' => 1, 'stage' => WorkflowStepType::DgmApproval,
            'role' => UserRole::DeputyGeneralManager->value, 'assigned_to' => $dgm->id,
            'assigned_name' => $dgm->name, 'decision' => 'pending',
        ]);
        $memo->update(['current_workflow_step_id' => $step->id]);
        $memo->assessments()->create([
            'round' => 1, 'version' => 1, 'source_stage' => WorkflowStepType::CmcAssessment,
            'proposed_by' => $staff->id, 'proposed_total' => 200,
        ]);
        $this->assertTrue(Gate::forUser($teamLead)->allows('assignCmcStaff', $memo));

        $this->actingAs($dgm)->post(route('sdm-memos.workflow.store', $memo), ['action' => 'approve'])
            ->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(MemoStatus::PendingPenaltyLetter, $memo->fresh()->status);
        $this->assertDatabaseHas('memo_workflow_steps', ['id' => $step->id, 'decision' => 'approved']);
        $this->actingAs($staff)->get(route('sdm-memos.edit', $memo))->assertForbidden();
        $this->post(route('sdm-memos.update', $memo), ['staff_name' => 'Changed after approval'])->assertForbidden();
        $this->post(route('sdm-memos.attachments.store', $memo), [
            'attachments' => [UploadedFile::fake()->create('late-evidence.pdf', 10, 'application/pdf')],
        ])->assertForbidden();
        $this->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'forward',
            'additional_deficiencies' => [['type' => DeficiencyType::DressCode->value]],
        ])->assertForbidden();
        $this->assertSame(0, $memo->attachments()->count());
        $this->assertSame(0, $memo->deficiencies()->count());
        $this->assertSame(1, $memo->assessments()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertDatabaseHas('audit_logs', ['auditable_id' => $memo->id, 'event' => 'memo.workflow.approve']);

        $this->post(route('sdm-memos.penalty-letter.store', $memo), [
            'issued_at' => now()->toDateString(), 'delivery_details' => 'Delivered to the contractor.',
            'letter' => UploadedFile::fake()->create('penalty-letter.pdf', 10, 'application/pdf'),
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(MemoStatus::ObjectionWindow, $memo->fresh()->status);
        $this->assertSame(1, $memo->penaltyLetters()->count());
    }

    public function test_reassignment_rechecks_approval_after_loading_the_memo(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $teamLead = $this->user(UserRole::CmcTeamLead);
        $staff = $this->user(UserRole::CmcStaff);
        $replacement = $this->user(UserRole::CmcStaff);
        $memo = ServiceDeficiencyMemo::factory()->create(['status' => MemoStatus::DgmApproval, 'cmc_staff_id' => $staff->id]);
        ServiceDeficiencyMemo::query()->whereKey($memo->id)->update(['status' => MemoStatus::PendingPenaltyLetter]);

        try {
            app(MemoWorkflowService::class)->reassignCmcStaff($memo, $teamLead, $replacement->id);
            $this->fail('A request started before approval must not reassign approved SDMs.');
        } catch (AuthorizationException) {
            $this->assertSame($staff->id, $memo->fresh()->cmc_staff_id);
            $this->assertSame(0, $memo->auditLogs()->count());
        }
    }

    public function test_workflow_rechecks_approval_after_loading_the_memo(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $staff = $this->user(UserRole::CmcStaff);
        $memo = ServiceDeficiencyMemo::factory()->create(['status' => MemoStatus::CmcScrutiny]);
        ServiceDeficiencyMemo::query()->whereKey($memo->id)->update(['status' => MemoStatus::PendingPenaltyLetter]);

        $this->expectException(AuthorizationException::class);

        app(MemoWorkflowService::class)->act($memo, $staff, ['action' => 'forward']);
    }

    public function test_cmc_sm_cannot_see_the_reassignment_option_after_approval(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $teamLead = $this->user(UserRole::CmcTeamLead);
        $staff = $this->user(UserRole::CmcStaff);
        $memo = ServiceDeficiencyMemo::factory()->create([
            'status' => MemoStatus::PendingPenaltyLetter, 'created_by' => $staff->id, 'cmc_staff_id' => $staff->id,
        ]);

        $this->actingAs($teamLead)->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertDontSee('open-reassign-cmc-modal')
            ->assertDontSee('reassign-cmc-modal-title')
            ->assertDontSee(route('sdm-memos.cmc-assignment.update', $memo));
    }

    public function test_attachment_deletion_rechecks_approval_and_preserves_the_file(): void
    {
        Storage::fake('local');
        $this->seed(RolesAndPermissionsSeeder::class);
        $staff = $this->user(UserRole::CmcStaff);
        $memo = ServiceDeficiencyMemo::factory()->create(['status' => MemoStatus::PendingPenaltyLetter]);
        Storage::disk('local')->put('approved-evidence.pdf', 'Approved evidence');
        $attachment = $memo->attachments()->create([
            'original_name' => 'approved-evidence.pdf', 'storage_path' => 'approved-evidence.pdf',
            'mime_type' => 'application/pdf', 'size_bytes' => 17, 'uploaded_by' => $staff->id,
        ]);

        try {
            app(ServiceDeficiencyMemoService::class)->deleteAttachment($attachment, $staff);
            $this->fail('Approved SDM attachments must not be deleted.');
        } catch (AuthorizationException) {
            $this->assertModelExists($attachment);
            Storage::disk('local')->assertExists('approved-evidence.pdf');
        }
    }

    private function user(UserRole $role): User
    {
        $user = User::factory()->create();
        $user->assignRole($role->value);

        return $user;
    }
}
