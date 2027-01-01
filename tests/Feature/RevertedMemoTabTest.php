<?php

namespace Tests\Feature;

use App\Enums\MemoStatus;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Models\AuditLog;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class RevertedMemoTabTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_line_manager_pending_lists_show_a_revert_tag_even_without_remarks(int $version): void
    {
        $manager = $this->user(UserRole::AssistantManager);
        $memo = $this->returnedMemo($manager, WorkflowStepType::LineReview, $version, null);

        foreach (['pending', 'pending_action'] as $category) {
            $this->actingAs($manager)->get(route('sdm-memos.index', ['category' => $category]))
                ->assertOk()->assertSee($memo->serial_number)
                ->assertSee('AM/Manager (Line) – Review (Reverted)')
                ->assertSee('aria-label="Reverted SDM"', false);
        }
    }

    #[TestWith([UserRole::Administrator, WorkflowStepType::LineReview])]
    #[TestWith([UserRole::StationManager, WorkflowStepType::StationManager])]
    #[TestWith([UserRole::AssistantManager, WorkflowStepType::LineReview])]
    #[TestWith([UserRole::ManagerOperations, WorkflowStepType::AmCmcToDgm])]
    #[TestWith([UserRole::CmcTeamLead, WorkflowStepType::CmcVerification])]
    #[TestWith([UserRole::CmcStaff, WorkflowStepType::CmcAssessment])]
    #[TestWith([UserRole::Aft, WorkflowStepType::DgmCmcToReview])]
    public function test_users_can_list_active_reverted_sdms_with_tags(UserRole $role, WorkflowStepType $stage): void
    {
        $viewer = $this->user($role);
        $memo = $this->returnedMemo($viewer, $stage);
        ServiceDeficiencyMemo::factory()->create(['serial_number' => 'NEVER-REVERTED']);

        $this->actingAs($viewer)->get(route('sdm-memos.index'))->assertOk()->assertSee('Reverted SDMs');
        $this->get(route('sdm-memos.index', ['category' => 'reverted']))
            ->assertOk()->assertViewHas('category', 'reverted')
            ->assertViewHas('memos', fn ($memos): bool => $memos->getCollection()->modelKeys() === [$memo->id])
            ->assertSee('Reverted SDMs')->assertSee('(Reverted)')
            ->assertSee('aria-label="Reverted SDM"', false)
            ->assertSee('Check <evidence>.')->assertDontSee('Check <evidence>.', false);
    }

    public function test_dgm_cmc_has_no_reverted_sdm_tab_or_submenu(): void
    {
        $viewer = $this->user(UserRole::DeputyGeneralManager);
        $memo = $this->returnedMemo($viewer, WorkflowStepType::DgmApproval);

        $this->actingAs($viewer)->get(route('sdm-memos.index'))
            ->assertOk()
            ->assertSee('All SDMs')
            ->assertSee('Pending SDMs')
            ->assertDontSee('Reverted SDMs')
            ->assertDontSee(route('sdm-memos.index', ['category' => 'reverted']), false);

        $this->get(route('sdm-memos.index', ['category' => 'reverted']))
            ->assertOk()->assertViewHas('category', 'reverted')
            ->assertViewHas('memos', fn ($memos): bool => $memos->getCollection()->modelKeys() === [$memo->id])
            ->assertSee('(Reverted)')
            ->assertSee('aria-label="Reverted SDM"', false)
            ->assertSee('Check <evidence>.')->assertDontSee('Check <evidence>.', false);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_station_users_see_only_their_own_sdms_returned_to_sm_without_private_revert_details(int $version): void
    {
        $station = $this->user(UserRole::Station);
        $sm = $this->user(UserRole::StationManager);
        $own = $this->returnedMemo($sm, WorkflowStepType::StationManager, $version);
        $own->update(['created_by' => $station->id]);
        $this->returnedMemo($sm, WorkflowStepType::StationManager, $version);
        $internal = $this->returnedMemo($sm, WorkflowStepType::CmcAssessment);
        $internal->update(['created_by' => $station->id]);

        $this->actingAs($station)->get(route('sdm-memos.index'))->assertOk()->assertSee('Reverted SDMs');
        $this->get(route('sdm-memos.index', ['category' => 'reverted']))
            ->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->getCollection()->modelKeys() === [$own->id])
            ->assertSee('(Reverted)')->assertDontSee('Check &lt;evidence&gt;.', false)
            ->assertDontSee('Reverted by:');
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_internal_cmc_returns_are_excluded_from_line_and_station_manager_reverted_tabs(int $version): void
    {
        $line = $this->user(UserRole::AssistantManager);
        $sm = $this->user(UserRole::StationManager);
        $memo = $this->returnedMemo($sm, WorkflowStepType::StationManager, $version);
        $internal = $this->returnedMemo($sm, WorkflowStepType::CmcAssessment);
        $internal->workflowSteps()->where('decision', 'returned')->update(['stage' => WorkflowStepType::CmcVerification]);

        foreach ([$sm, $line] as $viewer) {
            $this->actingAs($viewer)->get(route('sdm-memos.index', ['category' => 'reverted']))
                ->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->getCollection()->modelKeys() === [$memo->id]);
        }
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_forwarded_and_finalized_sdms_leave_the_reverted_tab(int $version): void
    {
        $viewer = $this->user(UserRole::Administrator);
        foreach ([MemoStatus::Closed, MemoStatus::Cancelled, MemoStatus::Draft] as $status) {
            $memo = $this->returnedMemo($viewer, WorkflowStepType::LineReview, $version);
            $memo->update(['status' => $status]);
        }
        $forwarded = $this->returnedMemo($viewer, WorkflowStepType::LineReview, $version);
        if ($version === 2) {
            $forwarded->currentWorkflowStep->update(['decision' => 'forwarded']);
            $next = $forwarded->workflowSteps()->create([
                'round' => 2, 'sequence' => 3, 'stage' => WorkflowStepType::AmCmcToScrutiny,
                'role' => UserRole::ManagerOperations->value, 'decision' => 'pending', 'assigned_to' => $viewer->id, 'assigned_name' => $viewer->name,
            ]);
            $forwarded->update(['current_workflow_step_id' => $next->id]);
        } else {
            $forwarded->update(['current_stage' => WorkflowStage::OperationsManager]);
        }

        $this->actingAs($viewer)->get(route('sdm-memos.index', ['category' => 'reverted']))
            ->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->isEmpty());
    }

    public function test_reverted_tab_preserves_filters_and_pagination(): void
    {
        $viewer = $this->user(UserRole::Administrator);
        $memo = $this->returnedMemo($viewer, WorkflowStepType::LineReview);
        $this->returnedMemo($viewer, WorkflowStepType::LineReview);

        $this->actingAs($viewer)->get(route('sdm-memos.index', [
            'category' => 'reverted', 'serial_number' => $memo->serial_number, 'per_page' => 10,
        ]))->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->total() === 1 && $memos->getCollection()->modelKeys() === [$memo->id]);

        for ($index = 0; $index < 10; $index++) {
            $this->returnedMemo($viewer, WorkflowStepType::LineReview);
        }

        $response = $this->get(route('sdm-memos.index', ['category' => 'reverted', 'per_page' => 10]))
            ->assertOk()->assertViewHas('memos', fn ($memos): bool => $memos->total() === 12 && $memos->count() === 10);
        $this->assertStringContainsString('category=reverted', $response->viewData('memos')->nextPageUrl());
        $this->get($response->viewData('memos')->nextPageUrl())->assertOk()
            ->assertViewHas('memos', fn ($memos): bool => $memos->currentPage() === 2 && $memos->count() === 2);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_line_manager_dashboard_lists_include_the_revert_tag(int $version): void
    {
        $manager = $this->user(UserRole::AssistantManager);
        $memo = $this->returnedMemo($manager, WorkflowStepType::LineReview, $version);
        $memo->update(['line_code' => 'YL']);

        $this->actingAs($manager)->getJson(route('dashboard.line-sdms', [
            'line_code' => 'YL', 'date_from' => now()->startOfMonth()->toDateString(), 'date_to' => now()->endOfMonth()->toDateString(),
        ]))->assertOk()->assertJsonPath('memos.0.id', $memo->id)
            ->assertJsonPath('memos.0.status', 'AM/Manager (Line) – Review (Reverted)');
    }

    public function test_reverted_tab_keeps_existing_access_restrictions(): void
    {
        $this->get(route('sdm-memos.index', ['category' => 'reverted']))->assertRedirectToRoute('login');
        $this->actingAs($this->user(UserRole::DgmAft))
            ->get(route('sdm-memos.index', ['category' => 'reverted']))->assertForbidden();
    }

    private function user(UserRole $role): User
    {
        return User::factory()->create()->assignRole($role);
    }

    private function returnedMemo(User $recipient, WorkflowStepType $stage, int $version = 2, ?string $remarks = 'Check <evidence>.'): ServiceDeficiencyMemo
    {
        $senderStage = $stage === WorkflowStepType::StationManager ? WorkflowStepType::LineReview : WorkflowStepType::AmCmcToDgm;
        $memo = ServiceDeficiencyMemo::factory()->create([
            'workflow_version' => $version, 'status' => $version === 2 ? MemoStatus::UnderReview : MemoStatus::Submitted,
            'current_stage' => $stage === WorkflowStepType::StationManager ? WorkflowStage::StationManager : WorkflowStage::LineManager,
            'created_by' => $recipient->id, 'serial_number' => 'RETURN-'.str()->ulid(),
        ]);
        if ($version === 2) {
            $memo->workflowSteps()->create([
                'round' => 1, 'sequence' => 1, 'stage' => $senderStage,
                'role' => $senderStage->role()->value, 'decision' => 'returned',
                'assigned_name' => 'Reviewer', 'actor_name' => 'Reviewer', 'remarks' => $remarks, 'acted_at' => now(),
            ]);
            $step = $memo->workflowSteps()->create([
                'round' => 2, 'sequence' => 2, 'stage' => $stage, 'role' => $stage->role()->value,
                'assigned_to' => $recipient->id, 'assigned_name' => $recipient->name, 'decision' => 'pending',
            ]);
            $memo->update(['current_workflow_step_id' => $step->id]);
        } else {
            $memo->approvals()->create([
                'sequence' => 1, 'role' => $memo->current_stage, 'decision' => 'pending',
                'assigned_to' => $recipient->id, 'assigned_name' => $recipient->name,
            ]);
            AuditLog::query()->create([
                'auditable_type' => $memo->getMorphClass(), 'auditable_id' => $memo->id,
                'event' => 'memo.workflow.return', 'actor_id' => $recipient->id,
                'after_values' => [
                    'stage' => $stage === WorkflowStepType::StationManager ? WorkflowStage::LineManager->value : WorkflowStage::OperationsManager->value,
                    'returned_to' => $recipient->id, 'remarks' => $remarks,
                ],
            ]);
        }

        return $memo->refresh();
    }
}
