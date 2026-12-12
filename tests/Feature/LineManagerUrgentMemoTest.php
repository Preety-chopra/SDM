<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Models\Contractor;
use App\Models\ServiceContract;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use App\Services\ServiceDeficiencyMemoService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class LineManagerUrgentMemoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_assigned_line_manager_can_mark_a_pending_sdm_urgent_from_the_list_and_detail(int $version): void
    {
        [$memo, $manager] = $this->pendingMemo($version);
        $status = $memo->status;
        $action = route('sdm-memos.mark-urgent', $memo);
        $detail = route('sdm-memos.show', $memo);
        $list = route('sdm-memos.index', ['category' => 'pending_action']);

        $this->actingAs($manager)->get($list)->assertOk()
            ->assertSeeText('Mark as urgent')->assertSee('action="'.$action.'"', false);
        $this->get($detail)->assertOk()
            ->assertSeeText('Mark as urgent')->assertSee('action="'.$action.'"', false);
        $this->assertNotNull($memo->refresh()->line_manager_opened_at);

        $this->from($detail)->patch($action)->assertRedirect($detail)
            ->assertSessionHas('status', 'SDM marked as urgent.');
        $this->patch($action)->assertRedirect($detail);

        $this->assertDatabaseHas('service_deficiency_memos', [
            'id' => $memo->id, 'is_urgent' => true, 'updated_by' => $manager->id, 'status' => $status->value,
        ]);
        $audit = $memo->auditLogs()->where('event', 'memo.marked_urgent')->sole();
        $this->assertSame($manager->id, $audit->actor_id);
        $this->assertSame(['is_urgent' => false], $audit->before_values);
        $this->assertSame(['is_urgent' => true], $audit->after_values);
        $this->get($detail)->assertOk()->assertSeeText('Urgent')->assertDontSee($action, false);
        $this->get($list)->assertOk()->assertSeeText('Urgent');
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_another_line_manager_cannot_mark_a_visible_pending_sdm_urgent(int $version): void
    {
        [$memo] = $this->pendingMemo($version);
        $otherManager = User::factory()->create();
        $otherManager->assignRole(UserRole::AssistantManager->value);
        $action = route('sdm-memos.mark-urgent', $memo);

        $this->actingAs($otherManager)->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertDontSee($action, false);
        $this->patch($action)->assertForbidden();

        $this->assertDatabaseHas('service_deficiency_memos', ['id' => $memo->id, 'is_urgent' => false]);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.marked_urgent']);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_urgent_authorization_does_not_query_assignments_for_each_listed_sdm(int $version): void
    {
        [$memo, $manager] = $this->pendingMemo($version);
        $this->assertTrue($manager->can('markUrgent', $memo));
        $memos = app(ServiceDeficiencyMemoService::class)->paginateFor($manager, category: 'pending_action');
        $this->assertCount(1, $memos);

        DB::enableQueryLog();
        DB::flushQueryLog();
        try {
            foreach ($memos as $listedMemo) {
                $this->assertTrue($manager->can('markUrgent', $listedMemo));
            }
            $this->assertCount(0, DB::getQueryLog());
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }
    }

    #[TestWith([1, MemoStatus::UnderReview, 'approved'])]
    #[TestWith([2, MemoStatus::LineReview, 'forwarded'])]
    #[TestWith([1, MemoStatus::Cancelled, 'pending'])]
    #[TestWith([2, MemoStatus::Cancelled, 'pending'])]
    #[TestWith([1, MemoStatus::Closed, 'pending'])]
    #[TestWith([2, MemoStatus::Closed, 'pending'])]
    #[TestWith([1, MemoStatus::UnderReview, 'pending'])]
    #[TestWith([2, MemoStatus::AmCmcReview, 'pending'])]
    public function test_line_manager_cannot_mark_an_sdm_urgent_when_it_is_no_longer_pending_at_their_level(
        int $version, MemoStatus $status, string $decision,
    ): void {
        [$memo, $manager] = $this->pendingMemo($version);
        $memo->update(['status' => $status]);
        if ($version === 2) {
            $memo->currentWorkflowStep->update(['decision' => $decision]);
        } else {
            $memo->lineManagerApproval->update(['decision' => $decision]);
            if ($status === MemoStatus::UnderReview && $decision === 'pending') {
                $memo->update(['current_stage' => WorkflowStage::OperationsManager]);
            }
        }
        $action = route('sdm-memos.mark-urgent', $memo);

        $this->actingAs($manager)->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertDontSee($action, false);
        $this->patch($action)->assertForbidden();

        $this->assertDatabaseHas('service_deficiency_memos', ['id' => $memo->id, 'is_urgent' => false]);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.marked_urgent']);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_line_manager_cannot_use_a_stale_model_to_mark_an_sdm_urgent_after_handover(int $version): void
    {
        [$memo, $manager] = $this->pendingMemo($version);
        $memo->load(['currentWorkflowStep', 'lineManagerApproval']);
        $assignment = $version === 2 ? $memo->currentWorkflowStep : $memo->lineManagerApproval;
        $assignment->fresh()->update(['assigned_to' => User::factory()->create()->id]);

        try {
            app(ServiceDeficiencyMemoService::class)->markUrgent($memo, $manager);
            $this->fail('A previous assignee must not be able to mark a handed-over SDM urgent.');
        } catch (AuthorizationException) {
            $this->assertDatabaseHas('service_deficiency_memos', ['id' => $memo->id, 'is_urgent' => false]);
            $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.marked_urgent']);
        }
    }

    /** @return array{ServiceDeficiencyMemo, User} */
    private function pendingMemo(int $version): array
    {
        $manager = User::factory()->create();
        $manager->assignRole(UserRole::AssistantManager->value);
        $contract = ServiceContract::query()->create([
            'contract_group' => (string) str()->ulid(),
            'contractor_id' => Contractor::factory()->create()->id,
            'service_type' => SdmType::Ticketing,
            'contract_number' => 'LINE-URGENT-CONTRACT',
            'title' => 'Line urgent test contract',
            'effective_from' => now()->startOfYear(),
            'effective_to' => now()->endOfYear(),
        ]);
        $memo = ServiceDeficiencyMemo::factory()->create([
            'serial_number' => 'LINE-URGENT-001',
            'workflow_version' => $version,
            'status' => $version === 2 ? MemoStatus::LineReview : MemoStatus::UnderReview,
            'current_stage' => $version === 1 ? WorkflowStage::LineManager : null,
            'created_by' => User::factory()->create()->id,
            'service_contract_id' => $contract->id,
            'contractor_id' => $contract->contractor_id,
        ]);
        $assignment = [
            'sequence' => 2,
            'assigned_to' => $manager->id,
            'assigned_name' => $manager->name,
            'assigned_employee_number' => $manager->employee_number,
            'decision' => 'pending',
        ];
        if ($version === 2) {
            $step = $memo->workflowSteps()->create([
                ...$assignment, 'round' => 1,
                'stage' => WorkflowStepType::LineReview, 'role' => UserRole::AssistantManager->value,
            ]);
            $memo->update(['current_workflow_step_id' => $step->id]);
        } else {
            $memo->approvals()->create([...$assignment, 'role' => WorkflowStage::LineManager]);
        }

        return [$memo, $manager];
    }
}
