<?php

namespace Tests\Feature;

use App\Contracts\Repositories\AuditLogRepositoryInterface;
use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Models\Contractor;
use App\Models\MemoAttachment;
use App\Models\ServiceContract;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use App\Services\MemoWorkflowService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class SdmRevertVisibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    #[TestWith([UserRole::Station, false])]
    #[TestWith([UserRole::StationManager, false])]
    #[TestWith([UserRole::AssistantManager, false])]
    #[TestWith([UserRole::Station, true])]
    #[TestWith([UserRole::StationManager, true])]
    #[TestWith([UserRole::AssistantManager, true])]
    public function test_internal_cmc_returns_are_hidden_in_lists_details_and_history(UserRole $role, bool $cancelled): void
    {
        [$memo, $users] = $this->memo();
        $memo->workflowSteps()->where('stage', WorkflowStepType::CmcVerification)->update([
            'decision' => 'returned', 'remarks' => 'INTERNAL-CMC-REVERT', 'acted_at' => now(),
        ]);
        $pending = $memo->workflowSteps()->create([
            'round' => 2, 'sequence' => 9, 'stage' => WorkflowStepType::CmcAssessment,
            'role' => UserRole::CmcStaff->value, 'assigned_to' => $users[UserRole::CmcStaff->value]->id,
            'assigned_name' => 'CMC Staff', 'decision' => $cancelled ? 'cancelled' : 'pending',
            'remarks' => $cancelled ? 'PRIVATE-CMC-CANCELLATION' : null,
            'acted_at' => $cancelled ? now() : null,
        ]);
        $memo->update(['current_workflow_step_id' => $cancelled ? null : $pending->id,
            'status' => $cancelled ? MemoStatus::Cancelled : MemoStatus::CmcScrutiny]);

        $this->actingAs($users[$role->value])->get(route('sdm-memos.index'))->assertOk()
            ->assertDontSee('INTERNAL-CMC-REVERT')->assertDontSee('PRIVATE-CMC-CANCELLATION');
        $this->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertDontSee('INTERNAL-CMC-REVERT')->assertDontSee('PRIVATE-CMC-CANCELLATION')
            ->assertDontSee('CMC Staff – Review and Assessment')
            ->assertDontSee('SM CMC – Assessment Verification');
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_cmc_return_to_line_is_visible_only_to_line_and_cmc_and_survives_resending(int $version): void
    {
        [$memo, $users] = $this->memo($version);
        $this->actingAs($users[UserRole::ManagerOperations->value])->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'return_to_line', 'remarks' => 'CMC-RETURN-FOR-LINE',
        ])->assertSessionHasNoErrors();

        foreach ([UserRole::Station, UserRole::StationManager, UserRole::AssistantManager] as $role) {
            $response = $this->actingAs($users[$role->value])->get(route('sdm-memos.show', $memo))->assertOk();
            $list = $this->get(route('sdm-memos.index'))->assertOk();
            if ($role === UserRole::AssistantManager) {
                $response->assertSee('CMC-RETURN-FOR-LINE');
                $list->assertSee('CMC-RETURN-FOR-LINE');
            } else {
                $response->assertDontSee('CMC-RETURN-FOR-LINE')->assertDontSee('(Reverted)');
                $list->assertDontSee('CMC-RETURN-FOR-LINE');
            }
        }
        $data = ['action' => 'forward', 'remarks' => 'LINE-RESUBMITTED'];
        if ($version === 2) {
            $data['items'] = [['contract_penalty_clause_id' => $memo->serviceContract->penaltyClauses->first()->id, 'proposed_amount' => 100]];
        }
        $this->actingAs($users[UserRole::AssistantManager->value])->post(route('sdm-memos.workflow.store', $memo), $data)
            ->assertSessionHasNoErrors();
        $this->get(route('sdm-memos.show', $memo))->assertOk()->assertSee('CMC-RETURN-FOR-LINE');
        $this->actingAs($users[UserRole::StationManager->value])->get(route('sdm-memos.show', $memo))
            ->assertOk()->assertDontSee('CMC-RETURN-FOR-LINE');
    }

    #[TestWith([0])]
    #[TestWith([1])]
    public function test_cmc_attachment_sharing_is_explicit_audited_and_limited_to_line(int $include): void
    {
        Storage::fake('local');
        [$memo, $users] = $this->memo();
        $file = $this->attachment($memo, $users[UserRole::CmcStaff->value], 'cmc-evidence.pdf');
        $cmc = $users[UserRole::ManagerOperations->value];
        $this->actingAs($cmc)->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertSee('Include CMC attachments in this revert?');
        $this->get(route('sdm-memos.index'))->assertOk()->assertSee('Include CMC attachments in this revert?');
        $this->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'return_to_line', 'remarks' => 'CHECK-SHARED-EVIDENCE', 'include_cmc_attachments' => $include,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $audit = $memo->auditLogs()->where('event', 'memo.workflow.return')->sole();
        $this->assertSame((bool) $include, $audit->after_values['include_cmc_attachments']);
        $this->assertSame($include ? [$file->id] : [], $audit->after_values['shared_attachment_ids']);

        foreach ([UserRole::Station, UserRole::StationManager, UserRole::AssistantManager, UserRole::ManagerOperations] as $role) {
            $canSee = $role === UserRole::ManagerOperations || ($role === UserRole::AssistantManager && $include);
            $response = $this->actingAs($users[$role->value])->get(route('sdm-memos.show', $memo))->assertOk();
            $download = $this->get(route('sdm-memos.attachments.download', [$memo, $file]));
            if ($canSee) {
                $response->assertSee('cmc-evidence.pdf');
                $download->assertOk()->assertDownload('cmc-evidence.pdf');
            } else {
                $response->assertDontSee('cmc-evidence.pdf');
                $download->assertNotFound();
            }
        }
        $later = $this->attachment($memo, $users[UserRole::CmcStaff->value], 'later-private.pdf');
        $this->actingAs($users[UserRole::AssistantManager->value])
            ->get(route('sdm-memos.attachments.download', [$memo, $later]))->assertNotFound();
    }

    public function test_return_with_cmc_attachments_requires_a_choice_before_any_workflow_change(): void
    {
        Storage::fake('local');
        [$memo, $users] = $this->memo();
        $this->attachment($memo, $users[UserRole::CmcStaff->value], 'private.pdf');
        $stepId = $memo->current_workflow_step_id;
        foreach ([null, 'invalid'] as $choice) {
            $this->actingAs($users[UserRole::ManagerOperations->value])->post(route('sdm-memos.workflow.store', $memo), [
                'action' => 'return_to_line', 'remarks' => 'Check this.', 'include_cmc_attachments' => $choice,
            ])->assertSessionHasErrors('include_cmc_attachments');
            $this->assertSame($stepId, $memo->fresh()->current_workflow_step_id);
            $this->assertSame(0, $memo->auditLogs()->where('event', 'memo.workflow.return')->count());
        }
    }

    public function test_station_and_line_documents_follow_the_same_hierarchy_as_remarks(): void
    {
        Storage::fake('local');
        [$memo, $users] = $this->memo();
        $station = $this->attachment($memo, $users[UserRole::StationManager->value], 'station.pdf');
        $line = $this->attachment($memo, $users[UserRole::AssistantManager->value], 'line.pdf');
        $this->actingAs($users[UserRole::Station->value])->get(route('sdm-memos.attachments.download', [$memo, $station]))->assertOk();
        $this->get(route('sdm-memos.attachments.download', [$memo, $line]))->assertNotFound();
        $this->actingAs($users[UserRole::StationManager->value])->get(route('sdm-memos.attachments.download', [$memo, $line]))->assertOk();
    }

    public function test_legacy_cmc_evidence_is_shared_only_when_included_in_a_return_to_line(): void
    {
        Storage::fake('local');
        [$memo, $users] = $this->memo(1);
        $approval = $memo->approvals()->where('role', WorkflowStage::OperationsManager)->sole();
        $evidence = $approval->attachments()->create([
            'original_name' => 'legacy-cmc.pdf', 'storage_path' => 'legacy-cmc.pdf',
            'mime_type' => 'application/pdf', 'size_bytes' => 8,
            'uploaded_by' => $users[UserRole::ManagerOperations->value]->id,
        ]);
        Storage::disk('local')->put('legacy-cmc.pdf', 'evidence');
        $this->actingAs($users[UserRole::AssistantManager->value])
            ->get(route('sdm-memos.workflow-evidence.download', [$memo, $evidence]))->assertNotFound();
        $this->actingAs($users[UserRole::ManagerOperations->value])->get(route('sdm-memos.show', $memo))
            ->assertOk()->assertSee('Include CMC attachments in this revert?');
        $this->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'return_to_line', 'remarks' => 'Check the evidence.', 'include_cmc_attachments' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([$evidence->id], $memo->auditLogs()->where('event', 'memo.workflow.return')->sole()->after_values['shared_approval_attachment_ids']);
        $this->actingAs($users[UserRole::AssistantManager->value])->get(route('sdm-memos.show', $memo))
            ->assertOk()->assertSee('legacy-cmc.pdf');
        $this->get(route('sdm-memos.workflow-evidence.download', [$memo, $evidence]))->assertOk();
        $this->actingAs($users[UserRole::StationManager->value])
            ->get(route('sdm-memos.workflow-evidence.download', [$memo, $evidence]))->assertNotFound();
    }

    public function test_audit_failure_rolls_back_the_return_and_attachment_sharing(): void
    {
        Storage::fake('local');
        [$memo, $users] = $this->memo();
        $file = $this->attachment($memo, $users[UserRole::CmcStaff->value], 'private.pdf');
        $stepId = $memo->current_workflow_step_id;
        $this->mock(AuditLogRepositoryInterface::class)->shouldReceive('create')->once()
            ->andThrow(new \RuntimeException('Audit unavailable'));
        $this->expectException(\RuntimeException::class);

        try {
            app(MemoWorkflowService::class)->act($memo, $users[UserRole::ManagerOperations->value], [
                'action' => 'return_to_line', 'remarks' => 'Check the file.', 'include_cmc_attachments' => 1,
            ]);
        } finally {
            $this->assertNull($file->fresh()->shared_with_line_at);
            $this->assertSame($stepId, $memo->fresh()->current_workflow_step_id);
            $this->assertSame('pending', $memo->fresh()->currentWorkflowStep->decision);
        }
    }

    public function test_attachment_visibility_migration_rolls_back_and_reapplies_without_deleting_files(): void
    {
        Storage::fake('local');
        [$memo, $users] = $this->memo();
        $file = $this->attachment($memo, $users[UserRole::CmcStaff->value], 'retained.pdf');
        $migration = require database_path('migrations/2026_12_16_124237_add_visibility_fields_to_memo_attachments.php');
        $migration->down();
        $migration->up();
        $this->assertSame($file->original_name, $file->fresh()->original_name);
        Storage::disk('local')->assertExists($file->storage_path);
        $this->actingAs($users[UserRole::ManagerOperations->value])->post(route('sdm-memos.workflow.store', $memo), [
            'action' => 'return_to_line', 'remarks' => 'Check the retained file.', 'include_cmc_attachments' => 1,
        ])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNotNull($file->fresh()->shared_with_line_at);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_station_manager_cannot_read_line_comments_forwarded_onward_to_cmc(int $version): void
    {
        [$memo, $users] = $this->memo($version);
        if ($version === 2) {
            $memo->workflowSteps()->where('stage', WorkflowStepType::StationManager)->update(['remarks' => 'SM-COMMENT']);
            $memo->workflowSteps()->where('stage', WorkflowStepType::LineReview)->update(['remarks' => 'LINE-TO-CMC-ONLY']);
        } else {
            $memo->approvals()->where('role', WorkflowStage::StationManager)->update(['remarks' => 'SM-COMMENT']);
            $memo->approvals()->where('role', WorkflowStage::LineManager)->update(['remarks' => 'LINE-TO-CMC-ONLY']);
        }
        $this->actingAs($users[UserRole::StationManager->value])->get(route('sdm-memos.show', $memo))
            ->assertOk()->assertSee('SM-COMMENT')->assertDontSee('LINE-TO-CMC-ONLY');
        $this->actingAs($users[UserRole::AssistantManager->value])->get(route('sdm-memos.show', $memo))
            ->assertOk()->assertSee('LINE-TO-CMC-ONLY');
    }

    public function test_cmc_files_stay_hidden_and_cannot_be_deleted_when_an_sdm_is_returned_to_sm_for_editing(): void
    {
        Storage::fake('local');
        [$memo, $users] = $this->memo();
        $file = $this->attachment($memo, $users[UserRole::CmcStaff->value], 'private-cmc-edit.pdf');
        $sm = $users[UserRole::StationManager->value];
        $step = $memo->workflowSteps()->create([
            'round' => 2, 'sequence' => 9, 'stage' => WorkflowStepType::StationManager,
            'role' => UserRole::StationManager->value, 'assigned_to' => $sm->id,
            'assigned_name' => $sm->name, 'decision' => 'pending',
        ]);
        $memo->update(['status' => MemoStatus::AwaitingStationManager, 'current_workflow_step_id' => $step->id, 'line_manager_opened_at' => null]);
        $this->actingAs($sm)->get(route('sdm-memos.edit', $memo))->assertOk()->assertDontSee('private-cmc-edit.pdf');
        $this->delete(route('sdm-memos.attachments.destroy', [$memo, $file]))->assertNotFound();
        $this->assertDatabaseHas('memo_attachments', ['id' => $file->id]);
        Storage::disk('local')->assertExists($file->storage_path);
    }

    private function attachment(ServiceDeficiencyMemo $memo, User $uploader, string $name): MemoAttachment
    {
        $path = "sdm-memos/{$memo->id}/{$name}";
        Storage::disk('local')->put($path, 'evidence');

        return $memo->attachments()->create([
            'original_name' => $name, 'storage_path' => $path, 'mime_type' => 'application/pdf',
            'size_bytes' => 8, 'uploaded_by' => $uploader->id,
        ]);
    }

    private function memo(int $version = 2): array
    {
        $users = [];
        foreach ([UserRole::Station, UserRole::StationManager, UserRole::AssistantManager, ...UserRole::cmcRoles()] as $role) {
            $users[$role->value] = User::factory()->create();
            $users[$role->value]->assignRole($role);
        }
        $contract = ServiceContract::query()->create([
            'contract_group' => str()->ulid()->toString(), 'contractor_id' => Contractor::factory()->create()->id,
            'service_type' => SdmType::Cfs, 'contract_number' => 'REVERT-VISIBILITY', 'title' => 'Visibility contract',
            'effective_from' => now()->startOfYear(), 'effective_to' => now()->endOfYear(),
        ]);
        $contract->seedPenaltyClauses();
        $memo = ServiceDeficiencyMemo::factory()->create([
            'workflow_version' => $version, 'status' => $version === 2 ? MemoStatus::AmCmcReview : MemoStatus::UnderReview,
            'current_stage' => WorkflowStage::OperationsManager, 'created_by' => $users[UserRole::Station->value]->id,
            'service_contract_id' => $contract->id, 'service_type' => SdmType::Cfs,
            'contractor_id' => $contract->contractor_id, 'serial_number' => 'VISIBILITY-TEST', 'submitted_at' => now(),
        ]);
        $stages = $version === 2 ? WorkflowStepType::generalRoute() : WorkflowStage::cases();
        foreach ($stages as $index => $stage) {
            $actor = $users[$stage->role()->value];
            $current = $version === 2 ? $stage === WorkflowStepType::AmCmcToDgm : $stage === WorkflowStage::OperationsManager;
            $pending = $current || $index === count($stages) - 1;
            $attributes = ['sequence' => $index + 1, 'role' => $version === 2 ? $stage->role()->value : $stage->value,
                'assigned_to' => $actor->id, 'assigned_name' => $actor->name,
                'decision' => $pending ? 'pending' : ($version === 2 ? 'forwarded' : 'approved'),
                'acted_by' => $pending ? null : $actor->id, 'acted_at' => $pending ? null : now()];
            if ($version === 2) {
                $step = $memo->workflowSteps()->create([...$attributes, 'round' => 1, 'stage' => $stage,
                    'actor_name' => $pending ? null : $actor->name]);
                if ($current) {
                    $memo->update(['current_workflow_step_id' => $step->id]);
                }
            } else {
                $memo->approvals()->create([...$attributes, 'signer_name' => $pending ? null : $actor->name]);
            }
        }

        return [$memo->refresh(), $users];
    }
}
