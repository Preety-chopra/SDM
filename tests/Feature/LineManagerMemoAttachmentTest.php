<?php

namespace Tests\Feature;

use App\Contracts\Repositories\AuditLogRepositoryInterface;
use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserPermission;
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
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class LineManagerMemoAttachmentTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_attachments_appear_inside_line_manager_action_before_remarks_with_a_separate_upload_form(int $version): void
    {
        [$memo, $manager] = $this->pendingMemo($version);

        $response = $this->actingAs($manager)->get(route('sdm-memos.show', $memo));

        $response->assertOk()->assertSeeInOrder([
            'Action required:',
            ...($version === 2 ? ['Total proposed amount'] : []),
            '>Attachments</h3>',
            'Upload documents',
            'Remarks (mandatory for cancellation)',
        ], false);
        $document = new \DOMDocument;
        @$document->loadHTML($response->getContent());
        $xpath = new \DOMXPath($document);
        $input = $xpath->query('//input[@id="review-attachments"]')->item(0);
        $uploadFormId = $input->getAttribute('form');
        $this->assertNotSame('', $uploadFormId);
        $uploadForm = $document->getElementById($uploadFormId);
        $this->assertSame(route('sdm-memos.attachments.store', $memo), $uploadForm->getAttribute('action'));
        $this->assertSame('multipart/form-data', $uploadForm->getAttribute('enctype'));
        $this->assertCount(1, $xpath->query('//button[@form="'.$uploadFormId.'"]'));
        $this->assertCount(1, $xpath->query('//form[@id="'.$uploadFormId.'"]/input[@name="_token"]'));
        $this->assertCount(0, $xpath->query('//form//form'));
        $this->assertCount(1, $xpath->query('//form[@action="'.route('sdm-memos.workflow.store', $memo).'"]//input[@id="review-attachments"]'));
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_assigned_line_manager_uploads_documents_to_one_sdm_without_advancing_review(int $version): void
    {
        Storage::fake('local');
        [$memo, $manager] = $this->pendingMemo($version);
        $otherMemo = ServiceDeficiencyMemo::factory()->create();
        $originalStatus = $memo->status;
        $file = UploadedFile::fake()->create('review-note.pdf', 50, 'application/pdf');

        $this->actingAs($manager)->get(route('sdm-memos.show', $memo))
            ->assertOk()->assertSee('Upload supporting documents');
        $this->post('/sdm-memos/'.$memo->id.'/attachments', [
            'attachments' => [$file, UploadedFile::fake()->image('site-photo.png')],
            'memo_id' => $otherMemo->id,
            'uploaded_by' => $otherMemo->created_by,
        ])->assertRedirectToRoute('sdm-memos.show', $memo)->assertSessionHasNoErrors();

        $this->assertSame(2, $memo->attachments()->count());
        $this->assertSame(0, $otherMemo->attachments()->count());
        $attachment = $memo->attachments()->where('original_name', 'review-note.pdf')->sole();
        $this->assertSame($manager->id, $attachment->uploaded_by);
        Storage::disk('local')->assertExists($attachment->storage_path);
        $this->assertSame($originalStatus, $memo->fresh()->status);
        $step = $version === 2 ? $memo->fresh()->currentWorkflowStep : $memo->fresh()->lineManagerApproval;
        $this->assertSame('pending', $step->decision);
        $audit = $memo->auditLogs()->where('event', 'memo.attachments.uploaded')->sole();
        $this->assertSame($manager->id, $audit->actor_id);
        $this->assertCount(2, $audit->after_values['attachment_ids']);
        $this->assertContains($attachment->id, $audit->after_values['attachment_ids']);
        $this->get(route('sdm-memos.show', $memo))->assertOk()->assertSee('review-note.pdf');
        $this->get(route('sdm-memos.attachments.download', [$memo, $attachment]))
            ->assertOk()->assertDownload('review-note.pdf');
        $this->get(route('sdm-memos.attachments.download', [$otherMemo, $attachment]))->assertNotFound();
    }

    public function test_upload_requires_authentication_and_the_assigned_line_manager(): void
    {
        Storage::fake('local');
        [$memo, $manager] = $this->pendingMemo();
        $url = '/sdm-memos/'.$memo->id.'/attachments';
        $payload = ['attachments' => [UploadedFile::fake()->create('note.pdf', 10, 'application/pdf')]];

        $this->post($url, $payload)->assertRedirectToRoute('login');
        $otherManager = User::factory()->create();
        $otherManager->assignRole(UserRole::AssistantManager);
        $this->actingAs($otherManager)->get(route('sdm-memos.show', $memo))
            ->assertOk()->assertDontSee('Upload supporting documents');
        $this->post($url, $payload)->assertForbidden();
        $manager->update(['is_enabled' => false]);
        $this->assertFalse($manager->can('uploadAttachments', $memo->fresh()));
        $this->assertSame(0, $memo->attachments()->count());
        Storage::disk('local')->assertDirectoryEmpty('sdm-memos');
    }

    #[TestWith([1])]
    #[TestWith([2])]
    public function test_line_manager_cannot_upload_after_review_ends(int $version): void
    {
        Storage::fake('local');
        [$memo, $manager] = $this->pendingMemo($version);
        $memo->update(['status' => MemoStatus::Cancelled]);

        $this->actingAs($manager)->post('/sdm-memos/'.$memo->id.'/attachments', [
            'attachments' => [UploadedFile::fake()->create('late.pdf', 10, 'application/pdf')],
        ])->assertForbidden();

        $this->assertSame(0, $memo->attachments()->count());
        Storage::disk('local')->assertDirectoryEmpty('sdm-memos');
    }

    #[TestWith(['missing', 'attachments'])]
    #[TestWith(['type', 'attachments.0'])]
    #[TestWith(['size', 'attachments.0'])]
    #[TestWith(['count', 'attachments'])]
    public function test_invalid_documents_are_rejected_without_persisting_files(string $invalid, string $error): void
    {
        Storage::fake('local');
        [$memo, $manager] = $this->pendingMemo();
        $files = match ($invalid) {
            'missing' => [],
            'type' => [UploadedFile::fake()->create('script.php', 1, 'text/x-php')],
            'size' => [UploadedFile::fake()->create('large.pdf', 10241, 'application/pdf')],
            'count' => array_map(fn () => UploadedFile::fake()->create('note.pdf', 1, 'application/pdf'), range(1, 6)),
        };

        $this->actingAs($manager)->post('/sdm-memos/'.$memo->id.'/attachments', ['attachments' => $files])
            ->assertSessionHasErrors($error);

        $this->assertSame(0, $memo->attachments()->count());
        $this->assertDatabaseMissing('audit_logs', ['event' => 'memo.attachments.uploaded']);
        Storage::disk('local')->assertDirectoryEmpty('sdm-memos');
    }

    public function test_existing_attachments_count_towards_the_memo_limit(): void
    {
        Storage::fake('local');
        [$memo, $manager] = $this->pendingMemo();
        for ($index = 1; $index <= 4; $index++) {
            $memo->attachments()->create([
                'original_name' => "existing-$index.pdf", 'storage_path' => "existing-$index.pdf",
                'mime_type' => 'application/pdf', 'size_bytes' => 10, 'uploaded_by' => $memo->created_by,
            ]);
        }

        $this->actingAs($manager)->post('/sdm-memos/'.$memo->id.'/attachments', [
            'attachments' => [UploadedFile::fake()->create('one.pdf', 1, 'application/pdf'), UploadedFile::fake()->create('two.pdf', 1, 'application/pdf')],
        ])->assertSessionHasErrors(['attachments' => 'A memo can contain no more than five attachments.']);

        $this->assertSame(4, $memo->attachments()->count());
        Storage::disk('local')->assertDirectoryEmpty('sdm-memos');
    }

    public function test_audit_failure_rolls_back_attachment_records_and_removes_stored_files(): void
    {
        Storage::fake('local');
        [$memo, $manager] = $this->pendingMemo();
        $this->mock(AuditLogRepositoryInterface::class)->shouldReceive('create')
            ->once()->andThrow(new \RuntimeException('Audit unavailable'));
        $this->expectException(\RuntimeException::class);

        try {
            app(ServiceDeficiencyMemoService::class)->uploadAttachments($memo, $manager, [
                UploadedFile::fake()->create('note.pdf', 10, 'application/pdf'),
            ]);
        } finally {
            $this->assertSame(0, $memo->attachments()->count());
            Storage::disk('local')->assertDirectoryEmpty('sdm-memos');
        }
    }

    public function test_upload_permission_is_limited_to_enabled_line_reviewers_with_action_permission(): void
    {
        [$memo, $manager] = $this->pendingMemo();
        foreach (UserRole::cases() as $role) {
            $manager->syncRoles($role);
            $this->assertSame($role === UserRole::AssistantManager, $manager->can('uploadAttachments', $memo), $role->value);
        }
        $manager->syncRoles(UserRole::AssistantManager);
        $manager->roles()->first()->revokePermissionTo(UserPermission::ActOnRoutedMemos->value);
        $manager->unsetRelation('roles');
        $this->assertFalse($manager->can('uploadAttachments', $memo));
    }

    public function test_upload_rechecks_assignment_when_the_review_page_is_stale(): void
    {
        Storage::fake('local');
        [$memo, $manager] = $this->pendingMemo();
        $replacement = User::factory()->create();
        $memo->currentWorkflowStep()->update(['assigned_to' => $replacement->id]);
        $this->expectException(AuthorizationException::class);

        try {
            app(ServiceDeficiencyMemoService::class)->uploadAttachments($memo, $manager, [
                UploadedFile::fake()->create('stale.pdf', 1, 'application/pdf'),
            ]);
        } finally {
            $this->assertSame(0, $memo->attachments()->count());
            Storage::disk('local')->assertDirectoryEmpty('sdm-memos');
        }
    }

    private function pendingMemo(int $version = 2): array
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $manager = User::factory()->create();
        $manager->assignRole(UserRole::AssistantManager);
        $creator = User::factory()->create();
        $creator->assignRole(UserRole::Station);
        $contract = ServiceContract::query()->create([
            'contract_group' => str()->ulid()->toString(),
            'contractor_id' => Contractor::query()->create(['name' => 'Review Contractor', 'is_active' => true])->id,
            'service_type' => SdmType::Cfs, 'contract_number' => 'REVIEW-CONTRACT',
            'title' => 'Review Contract', 'effective_from' => now()->startOfYear(),
            'effective_to' => now()->endOfYear(),
        ]);
        $contract->seedPenaltyClauses();
        $memo = ServiceDeficiencyMemo::factory()->create([
            'service_type' => SdmType::Cfs, 'service_contract_id' => $contract->id,
            'contractor_id' => $contract->contractor_id,
            'created_by' => $creator->id, 'serial_number' => 'REVIEW-DOCUMENTS',
            'workflow_version' => $version, 'incident_date' => now()->toDateString(),
            'status' => $version === 2 ? MemoStatus::LineReview : MemoStatus::UnderReview,
            'current_stage' => WorkflowStage::LineManager,
        ]);
        $attributes = [
            'sequence' => 2, 'assigned_to' => $manager->id, 'assigned_name' => $manager->name,
            'assigned_employee_number' => $manager->employee_number, 'decision' => 'pending',
        ];
        if ($version === 2) {
            $step = $memo->workflowSteps()->create([
                ...$attributes, 'round' => 1, 'stage' => WorkflowStepType::LineReview,
                'role' => UserRole::AssistantManager->value,
            ]);
            $memo->update(['current_workflow_step_id' => $step->id]);
        } else {
            $memo->approvals()->create([...$attributes, 'role' => WorkflowStage::LineManager]);
        }

        return [$memo->refresh(), $manager];
    }
}
