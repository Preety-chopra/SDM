<?php

namespace Tests\Feature;

use App\Enums\MemoCancellationType;
use App\Enums\MemoStatus;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Models\AuditLog;
use App\Models\Contractor;
use App\Models\ServiceContract;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class LineManagerStatusVisibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_line_manager_statuses_are_capped_and_filters_group_all_later_progress(int $version): void
    {
        $manager = User::factory()->create();
        $manager->assignRole(UserRole::AssistantManager->value);
        $pending = $this->memo($manager, $version, MemoStatus::LineReview);
        $reverted = $this->memo($manager, $version, MemoStatus::AwaitingStationManager);
        $cancelled = $this->memo($manager, $version, MemoStatus::Cancelled);
        $forwarded = collect([
            MemoStatus::AmCmcReview, MemoStatus::CmcAssignment, MemoStatus::CmcScrutiny,
            MemoStatus::DgmApproval, MemoStatus::PendingPenaltyLetter,
            MemoStatus::ObjectionWindow, MemoStatus::ObjectionReview,
            MemoStatus::PendingDeduction, MemoStatus::Closed,
        ])->map(fn (MemoStatus $status) => $this->memo($manager, $version, $status));
        $downstreamCancellation = $this->memo($manager, $version, MemoStatus::Cancelled, true);
        $forwarded->push($downstreamCancellation);

        $this->actingAs($manager);
        foreach ([
            'line_review' => [$pending->id],
            'awaiting_station_manager' => [$reverted->id],
            'cancelled' => [$cancelled->id],
            'am_cmc_review' => $forwarded->pluck('id')->all(),
        ] as $status => $expectedIds) {
            $list = $this->get(route('sdm-memos.index', ['status' => $status]))->assertOk()->assertSessionHasNoErrors();
            $this->assertEqualsCanonicalizing($expectedIds, $list->viewData('memos')->getCollection()->modelKeys());
            $dashboard = $this->get(route('dashboard', ['status' => $status]))->assertOk()->assertSessionHasNoErrors();
            $this->assertSame(count($expectedIds), $dashboard->viewData('lineManagerDashboard')['total_received']);
            $popup = $this->getJson(route('dashboard.line-sdms', ['line_code' => 'TEST-LINE', 'status' => $status]))->assertOk();
            $this->assertEqualsCanonicalizing($expectedIds, array_column($popup->json('memos'), 'id'));
        }

        $expectedStatuses = [];
        foreach ([$pending, $reverted, $cancelled, ...$forwarded] as $memo) {
            $label = match ($memo->id) {
                $pending->id => 'Pending (at current user level)',
                $reverted->id => $version === 2 ? 'Station Manager (Line) – Review (Reverted)' : 'Reverted to SM',
                $cancelled->id => 'Cancelled After Counselling',
                default => 'Forwarded to AM/AM/Manager CMC',
            };
            $expectedStatuses[$memo->id] = $label;
            $this->get(route('sdm-memos.show', $memo))->assertOk()
                ->assertSeeText($label)
                ->assertDontSeeText('Dy. HOD/CMC – Final Approval')
                ->assertDontSeeText('DGM/O')
                ->assertDontSeeText('DOWNSTREAM-ONLY-REMARKS')
                ->assertDontSeeText('CMC Staff – Review and Assessment');
        }
        $this->get(route('sdm-memos.index'))->assertOk()
            ->assertSeeText('Forwarded to AM/AM/Manager CMC')
            ->assertDontSeeText('With DGM')
            ->assertDontSeeText('With CMC');
        $this->get(route('dashboard'))->assertOk()->assertSeeText('Forwarded to AM/AM/Manager CMC')
            ->assertDontSeeText('Pending Deduction')->assertDontSeeText('CMC Scrutiny');
        $popup = $this->getJson(route('dashboard.line-sdms', ['line_code' => 'TEST-LINE']))->assertOk();
        $this->assertCount(count($expectedStatuses), $popup->json('memos'));
        foreach ($popup->json('memos') as $row) {
            $this->assertSame($expectedStatuses[$row['id']], $row['status']);
        }
    }

    #[TestWith(['cmc_scrutiny'])]
    #[TestWith(['closed'])]
    #[TestWith(['dgm_approval'])]
    public function test_line_managers_cannot_query_downstream_statuses(string $status): void
    {
        $manager = User::factory()->create();
        $manager->assignRole(UserRole::AssistantManager->value);
        $this->actingAs($manager)->get(route('sdm-memos.index', ['status' => $status]))
            ->assertRedirect()->assertSessionHasErrors(['status' => 'The selected status is invalid.']);
        $this->get(route('dashboard', ['status' => $status]))
            ->assertRedirect()->assertSessionHasErrors(['status' => 'The selected status is invalid.']);
        $this->getJson(route('dashboard.line-sdms', ['line_code' => 'TEST-LINE', 'status' => $status]))
            ->assertRedirect()->assertSessionHasErrors(['status' => 'The selected status is invalid.']);
    }

    public function test_line_manager_cannot_see_cmc_assessment_approval_or_deduction_but_cmc_can(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole(UserRole::AssistantManager->value);
        $memo = $this->memo($manager, 2, MemoStatus::Closed);
        $lineAssessment = $memo->assessments()->create([
            'round' => 1, 'version' => 1, 'source_stage' => WorkflowStepType::LineReview->value,
            'proposed_by' => $manager->id, 'status' => 'proposed', 'proposed_total' => 100,
        ]);
        $memo->assessments()->create([
            'round' => 1, 'version' => 2, 'source_stage' => WorkflowStepType::CmcAssessment->value,
            'proposed_by' => $manager->id, 'status' => 'approved', 'approved_at' => now(), 'proposed_total' => 200,
        ]);
        $memo->deduction()->create([
            'bill_month' => now()->startOfMonth(), 'bill_reference' => 'PRIVATE-DEDUCTION',
            'deducted_at' => now(), 'amount' => 200, 'recorded_by' => $manager->id,
        ]);

        $this->actingAs($manager)->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertViewHas('visibleAssessments', fn ($assessments): bool => $assessments->modelKeys() === [$lineAssessment->id])
            ->assertSeeText('AM/Manager (Line) Review 1')
            ->assertDontSeeText('CMC Review 1')
            ->assertDontSeeText('Approved Penalty Amount')
            ->assertDontSeeText('Penalty letter, objection, and deduction')
            ->assertDontSeeText('PRIVATE-DEDUCTION')
            ->assertDontSeeText('Case closed.');

        $cmc = User::factory()->create();
        $cmc->assignRole(UserRole::ManagerOperations->value);
        $this->actingAs($cmc)->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertSeeText('CMC Review 1')->assertSeeText('PRIVATE-DEDUCTION')->assertSeeText('Case closed.');
    }

    public function test_line_manager_cannot_see_internal_cmc_returns(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole(UserRole::AssistantManager->value);
        $memo = $this->memo($manager, 2, MemoStatus::CmcAssignment);
        $memo->workflowSteps()->create([
            'round' => 1, 'sequence' => 4, 'stage' => WorkflowStepType::AmCmcToDgm,
            'role' => UserRole::ManagerOperations->value, 'assigned_name' => 'CMC Manager',
            'decision' => 'returned', 'acted_at' => now(), 'remarks' => 'INTERNAL-CMC-RETURN',
        ]);
        $step = $memo->workflowSteps()->create([
            'round' => 2, 'sequence' => 5, 'stage' => WorkflowStepType::CmcAssignment,
            'role' => UserRole::CmcTeamLead->value, 'assigned_name' => 'CMC SM', 'decision' => 'pending',
        ]);
        $memo->update(['current_workflow_step_id' => $step->id]);

        $response = $this->actingAs($manager)->get(route('sdm-memos.show', $memo))->assertOk();
        $this->assertStringNotContainsString('INTERNAL-CMC-RETURN', $response->getContent());
        $response->assertSeeText('Forwarded to AM/AM/Manager CMC');
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_line_manager_sees_cmc_return_actions_and_remarks_when_returned_to_them(int $version): void
    {
        $manager = User::factory()->create();
        $manager->assignRole(UserRole::AssistantManager->value);
        $memo = $this->memo($manager, $version, MemoStatus::LineReview);
        $memo->update(['serial_number' => 'LM-RETURN-TEST']);
        if ($version === 2) {
            $memo->workflowSteps()->where('sequence', 3)->update([
                'stage' => WorkflowStepType::AmCmcToScrutiny->value,
                'decision' => 'returned', 'acted_at' => now(), 'remarks' => 'PRIVATE-CMC-RETURN',
            ]);
            $step = $memo->workflowSteps()->create([
                'sequence' => 4, 'round' => 2, 'stage' => WorkflowStepType::LineReview,
                'role' => UserRole::AssistantManager->value, 'assigned_to' => $manager->id,
                'assigned_name' => $manager->name, 'decision' => 'pending',
            ]);
            $memo->update(['current_workflow_step_id' => $step->id]);
        } else {
            AuditLog::query()->create([
                'auditable_type' => $memo->getMorphClass(), 'auditable_id' => $memo->id,
                'actor_id' => User::factory()->create()->id, 'event' => 'memo.workflow.return',
                'before_values' => ['line_manager_action' => [
                    'decision' => 'approved', 'signer_name' => $manager->name,
                    'acted_at' => now()->subMinute()->toIso8601String(), 'remarks' => 'Own previous forwarding',
                ]],
                'after_values' => ['stage' => WorkflowStage::OperationsManager->value,
                    'returned_to' => $manager->id, 'remarks' => 'PRIVATE-CMC-RETURN'],
            ]);
        }

        $response = $this->actingAs($manager)->get(route('sdm-memos.show', $memo));

        $response->assertOk()->assertSee('PRIVATE-CMC-RETURN');
        $this->get(route('sdm-memos.index'))->assertOk()->assertSee('LM-RETURN-TEST')->assertSee('PRIVATE-CMC-RETURN');
        if ($version === 1) {
            $response->assertSee('Own previous forwarding');
        }
    }

    public function test_line_manager_downloads_only_visible_approval_evidence(): void
    {
        Storage::fake('local');
        $manager = User::factory()->create();
        $manager->assignRole(UserRole::AssistantManager->value);
        $memo = $this->memo($manager, 1, MemoStatus::Closed);
        $evidence = [];
        foreach ([2, 3] as $sequence) {
            $path = "evidence/approval-{$sequence}.pdf";
            Storage::disk('local')->put($path, 'Test evidence');
            $evidence[$sequence] = $memo->approvals()->where('sequence', $sequence)->first()->attachments()->create([
                'original_name' => "approval-{$sequence}.pdf", 'storage_path' => $path,
                'mime_type' => 'application/pdf', 'size_bytes' => 13, 'uploaded_by' => $manager->id,
            ]);
        }

        $this->actingAs($manager)->get(route('sdm-memos.workflow-evidence.download', [$memo, $evidence[2]]))
            ->assertDownload('approval-2.pdf');
        $this->get(route('sdm-memos.workflow-evidence.download', [$memo, $evidence[3]]))->assertNotFound();

        $cmc = User::factory()->create();
        $cmc->assignRole(UserRole::ManagerOperations->value);
        $this->actingAs($cmc)->get(route('sdm-memos.workflow-evidence.download', [$memo, $evidence[3]]))
            ->assertDownload('approval-3.pdf');
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_line_manager_cannot_act_on_downstream_stage_assigned_to_them(int $version): void
    {
        $manager = User::factory()->create();
        $manager->assignRole(UserRole::AssistantManager->value);
        $memo = $this->memo($manager, $version, MemoStatus::DgmApproval);
        $relation = $version === 2 ? $memo->workflowSteps() : $memo->approvals();
        $relation->where('sequence', 3)->update(['assigned_to' => $manager->id]);
        if ($version === 1) {
            $memo->update(['status' => MemoStatus::UnderReview]);
        }

        $this->actingAs($manager)->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertDontSee('Action required:');
        $this->post(route('sdm-memos.workflow.store', $memo), ['action' => 'approve'])->assertForbidden();
        $this->assertSame('pending', $relation->where('sequence', 3)->first()->decision);
    }

    public function test_line_manager_cannot_see_or_download_cmc_documents(): void
    {
        Storage::fake('local');
        $manager = User::factory()->create();
        $manager->assignRole(UserRole::AssistantManager->value);
        $memo = $this->memo($manager, 2, MemoStatus::Closed);
        $assessment = $memo->assessments()->create([
            'round' => 1, 'version' => 1, 'source_stage' => WorkflowStepType::CmcAssessment->value,
            'proposed_by' => $manager->id, 'status' => 'approved', 'proposed_total' => 200,
        ]);
        $original = $memo->attachments()->create([
            'original_name' => 'original-incident.pdf', 'storage_path' => "sdm-memos/{$memo->id}/incident.pdf",
            'mime_type' => 'application/pdf', 'size_bytes' => 13, 'uploaded_by' => $manager->id,
        ]);
        $cmcAttachment = $memo->attachments()->create([
            'original_name' => 'private-cmc-assessment.pdf',
            'storage_path' => "sdm-memos/{$memo->id}/assessments/{$assessment->id}/assessment.pdf",
            'mime_type' => 'application/pdf', 'size_bytes' => 13, 'uploaded_by' => $manager->id,
        ]);
        $letter = $memo->penaltyLetters()->create([
            'memo_assessment_id' => $assessment->id, 'revision' => 1,
            'issued_at' => now(), 'objection_due_at' => now()->addDays(15), 'delivery_details' => 'Private delivery',
            'original_name' => 'private-letter.pdf', 'storage_path' => "sdm-memos/{$memo->id}/letter.pdf",
            'mime_type' => 'application/pdf', 'size_bytes' => 13, 'uploaded_by' => $manager->id,
        ]);
        $objection = $memo->objections()->create([
            'memo_penalty_letter_id' => $letter->id, 'received_at' => now(), 'remarks' => 'Private objection',
            'original_name' => 'private-objection.pdf', 'storage_path' => "sdm-memos/{$memo->id}/objection.pdf",
            'mime_type' => 'application/pdf', 'recorded_by' => $manager->id,
        ]);
        foreach ([$original, $cmcAttachment, $letter, $objection] as $file) {
            Storage::disk('local')->put($file->storage_path, 'Test document');
        }

        $this->actingAs($manager)->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertSee('original-incident.pdf')->assertDontSee('private-cmc-assessment.pdf');
        $this->get(route('sdm-memos.attachments.download', [$memo, $original]))->assertDownload('original-incident.pdf');
        $this->get(route('sdm-memos.attachments.download', [$memo, $cmcAttachment]))->assertNotFound();
        $this->get(route('sdm-memos.penalty-letter.download', [$memo, $letter]))->assertForbidden();
        $this->get(route('sdm-memos.objection.download', [$memo, $objection]))->assertForbidden();

        $cmc = User::factory()->create();
        $cmc->assignRole(UserRole::ManagerOperations->value);
        $this->actingAs($cmc)->get(route('sdm-memos.show', $memo))->assertOk()->assertSee('private-cmc-assessment.pdf');
        $this->get(route('sdm-memos.attachments.download', [$memo, $cmcAttachment]))->assertDownload('private-cmc-assessment.pdf');
        $this->get(route('sdm-memos.penalty-letter.download', [$memo, $letter]))->assertDownload('private-letter.pdf');
        $this->get(route('sdm-memos.objection.download', [$memo, $objection]))->assertDownload('private-objection.pdf');
    }

    public function test_returned_line_review_prefills_only_the_line_managers_own_assessment(): void
    {
        $manager = User::factory()->create();
        $manager->assignRole(UserRole::AssistantManager->value);
        $memo = $this->memo($manager, 2, MemoStatus::LineReview);
        $memo->assessments()->create([
            'round' => 1, 'version' => 1, 'source_stage' => WorkflowStepType::LineReview->value,
            'proposed_by' => $manager->id, 'status' => 'proposed', 'proposed_total' => 100, 'negative_points' => 2,
        ]);
        $memo->assessments()->create([
            'round' => 1, 'version' => 2, 'source_stage' => WorkflowStepType::CmcAssessment->value,
            'proposed_by' => $manager->id, 'status' => 'proposed', 'proposed_total' => 200, 'negative_points' => 987,
        ]);

        $this->actingAs($manager)->get(route('sdm-memos.show', $memo))->assertOk()
            ->assertSee('data-current-negative-points="2"', false)
            ->assertDontSee('987');
    }

    private function memo(User $manager, int $version, MemoStatus $status, bool $downstreamCancellation = false): ServiceDeficiencyMemo
    {
        $pending = $status === MemoStatus::LineReview;
        $reverted = $status === MemoStatus::AwaitingStationManager;
        $lineCancelled = $status === MemoStatus::Cancelled && ! $downstreamCancellation;
        $downstreamUser = User::factory()->create();
        $memo = ServiceDeficiencyMemo::factory()->create([
            'created_by' => User::factory(), 'workflow_version' => $version,
            'line_code' => 'TEST-LINE',
            'status' => $version === 1 && ($pending || $reverted) ? MemoStatus::UnderReview : $status,
            'current_stage' => $reverted ? WorkflowStage::StationManager : ($pending ? WorkflowStage::LineManager : WorkflowStage::DeputyGeneralManager),
            'cancellation_type' => $lineCancelled ? MemoCancellationType::AfterCounselling : null,
        ]);
        if ($version === 2 && $pending) {
            $contract = ServiceContract::query()->create([
                'contract_group' => str()->ulid()->toString(), 'contractor_id' => Contractor::factory()->create()->id,
                'service_type' => $memo->service_type, 'contract_number' => 'STATUS-TEST', 'title' => 'Status test contract',
                'effective_from' => now()->startOfYear(), 'effective_to' => now()->endOfYear(),
            ]);
            $memo->update(['service_contract_id' => $contract->id]);
        }
        foreach ([
            [WorkflowStepType::StationManager, WorkflowStage::StationManager, $reverted ? 'pending' : 'forwarded'],
            [WorkflowStepType::LineReview, WorkflowStage::LineManager, $pending ? 'pending' : ($reverted ? 'returned' : ($lineCancelled ? 'cancelled' : 'forwarded'))],
            [WorkflowStepType::DgmApproval, WorkflowStage::DeputyGeneralManager, $downstreamCancellation ? 'cancelled' : 'pending'],
        ] as $index => [$stage, $legacyStage, $decision]) {
            $attributes = [
                'sequence' => $index + 1, 'assigned_to' => $index === 1 ? $manager->id : $downstreamUser->id,
                'assigned_name' => $index === 1 ? $manager->name : $downstreamUser->name, 'decision' => $version === 1 && $decision === 'cancelled' ? 'rejected' : $decision,
                'acted_at' => $decision === 'pending' ? null : now(),
                'remarks' => $index === 2 ? 'DOWNSTREAM-ONLY-REMARKS' : null,
            ];
            if ($version === 1) {
                $memo->approvals()->create([...$attributes, 'role' => $legacyStage]);
            } else {
                $step = $memo->workflowSteps()->create([...$attributes, 'round' => 1, 'stage' => $stage, 'role' => $stage->role()->value]);
                if (($pending && $index === 1) || ($reverted && $index === 0) || (! $pending && ! $reverted && $index === 2)) {
                    $memo->update(['current_workflow_step_id' => $step->id]);
                }
            }
        }

        return $memo;
    }
}
