<?php

namespace Tests\Feature;

use App\Contracts\Repositories\AuditLogRepositoryInterface;
use App\Contracts\Repositories\ServiceDeficiencyMemoRepositoryInterface;
use App\Enums\DeficiencyType;
use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Enums\WorkflowStepType;
use App\Models\Contractor;
use App\Models\HistoricalSdmImport;
use App\Models\OutsourcedStaff;
use App\Models\RecallLetter;
use App\Models\SdmSerialSequence;
use App\Models\ServiceContract;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use App\Services\AuditService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class PurgeTestSdmsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['app.maintenance.driver' => 'array']);
        Storage::fake('local');
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_dry_run_preserves_test_records_files_and_sequences(): void
    {
        $memo = ServiceDeficiencyMemo::factory()->create();
        Storage::disk('local')->put("sdm-memos/{$memo->id}/test.pdf", 'test');
        SdmSerialSequence::query()->create(['period' => '2026-12', 'last_number' => 30]);

        $this->artisan('sdm:purge-test-data', ['--dry-run' => true, '--force' => true])
            ->expectsOutputToContain('Dry run')
            ->assertSuccessful();

        $this->assertModelExists($memo);
        $this->assertDatabaseHas('sdm_serial_sequences', ['period' => '2026-12', 'last_number' => 30]);
        Storage::disk('local')->assertExists("sdm-memos/{$memo->id}/test.pdf");
        $this->assertDatabaseMissing('audit_logs', ['event' => 'sdm.test_data.purged']);
    }

    public function test_purge_removes_all_application_sdms_and_related_data_and_restarts_serial_numbering(): void
    {
        $actor = $this->administrator();
        $agency = Contractor::factory()->create();
        $staff = OutsourcedStaff::factory()->for($agency)->create();
        $contract = ServiceContract::query()->create([
            'contract_group' => (string) Str::ulid(), 'contractor_id' => $agency->id,
            'service_type' => SdmType::Ticketing, 'contract_number' => 'TVS-1',
            'title' => 'Ticketing contract', 'effective_from' => '2024-01-01', 'effective_to' => '2028-01-01', 'status' => 'published',
        ]);
        $memo = ServiceDeficiencyMemo::factory()->create([
            'contractor_id' => $agency->id, 'service_contract_id' => $contract->id,
            'created_by' => $actor->id, 'serial_number' => 'TEST/01', 'status' => MemoStatus::Closed,
        ]);
        ServiceDeficiencyMemo::factory()->create(['status' => MemoStatus::Draft]);
        ServiceDeficiencyMemo::factory()->create()->delete();
        $step = $memo->workflowSteps()->create([
            'round' => 1, 'sequence' => 1, 'stage' => WorkflowStepType::CmcAssessment,
            'role' => UserRole::CmcStaff->value, 'assigned_name' => 'Tester',
        ]);
        $memo->update(['current_workflow_step_id' => $step->id]);
        $memo->deficiencies()->create(['type' => DeficiencyType::Other]);
        $assessment = $memo->assessments()->create([
            'round' => 1, 'version' => 1, 'source_stage' => WorkflowStepType::CmcAssessment->value,
        ]);
        $path = "sdm-memos/{$memo->id}/penalty-letters/example.pdf";
        $penalty = $memo->penaltyLetters()->create([
            'memo_assessment_id' => $assessment->id, 'revision' => 1, 'issued_at' => '2026-12-01',
            'objection_due_at' => '2026-12-10', 'delivery_details' => 'Test only',
            'original_name' => 'example.pdf', 'storage_path' => $path, 'mime_type' => 'application/pdf',
        ]);
        $memo->objections()->create(['memo_penalty_letter_id' => $penalty->id, 'received_at' => '2026-12-08', 'remarks' => 'Test objection']);
        $memo->deduction()->create(['bill_month' => '2026-12-01', 'bill_reference' => 'TEST', 'deducted_at' => '2026-12-20', 'amount' => 100]);
        $letter = RecallLetter::query()->create([
            'contractor_id' => $agency->id, 'contract_group' => $contract->contract_group,
            'sequence' => 1, 'letter_number' => 'RECALL/01', 'letter_date' => '2026-12-01',
            'agency_name' => $agency->name, 'contract_number' => $contract->contract_number, 'employees' => [],
        ]);
        $letter->memos()->attach($memo);
        SdmSerialSequence::query()->create(['period' => '2026-11', 'last_number' => 10]);
        SdmSerialSequence::query()->create(['period' => '2026-12', 'last_number' => 99]);
        $import = HistoricalSdmImport::query()->create([
            'contractor_id' => $agency->id, 'source_file' => 'history.xlsx', 'source_sha256' => str_repeat('a', 64),
            'source_sheet' => 'History', 'row_count' => 1, 'summary' => [], 'imported_by' => $actor->id,
        ]);
        $historical = $import->records()->create([
            'contractor_id' => $agency->id, 'outsourced_staff_id' => $staff->id, 'station_id' => $memo->station_id,
            'source_row' => 2, 'memo_number' => 'HIST/01', 'import_issues' => [],
        ]);
        $originalAudit = app(AuditService::class)->record($memo, $actor, 'memo.created');
        $attachmentPath = "sdm-memos/{$memo->id}/attachment.pdf";
        $memo->attachments()->create(['original_name' => 'attachment.pdf', 'storage_path' => $attachmentPath]);
        Storage::disk('local')->put($path, 'test penalty');
        Storage::disk('local')->put($attachmentPath, 'test attachment');
        Storage::disk('local')->put('sdm-memos/999/orphan.pdf', 'orphan');
        Storage::disk('local')->put('seed-data/history.xlsx', 'history');
        Storage::disk('local')->put('contracts/master.pdf', 'contract');
        $this->app->maintenanceMode()->activate([]);

        $this->artisan('sdm:purge-test-data', ['--actor' => $actor->id, '--force' => true])
            ->assertSuccessful();

        foreach (['service_deficiency_memos', 'memo_workflow_steps', 'memo_deficiencies', 'memo_assessments', 'memo_penalty_letters', 'memo_objections', 'memo_deductions', 'memo_attachments', 'recall_letters', 'recall_letter_memos', 'sdm_serial_sequences'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        foreach ([$actor, $agency, $staff, $contract, $memo->station, $historical, $import, $originalAudit] as $record) {
            $this->assertModelExists($record);
        }
        $this->assertTrue($actor->fresh()->hasRole(UserRole::Administrator));
        $this->assertDatabaseHas('audit_logs', ['event' => 'sdm.test_data.purged', 'actor_id' => $actor->id]);
        Storage::disk('local')->assertMissing([$path, $attachmentPath, 'sdm-memos/999/orphan.pdf']);
        Storage::disk('local')->assertExists(['seed-data/history.xlsx', 'contracts/master.pdf']);

        $this->artisan('sdm:purge-test-data', ['--actor' => $actor->id, '--force' => true])->assertSuccessful();
        $repository = app(ServiceDeficiencyMemoRepositoryInterface::class);
        $this->assertSame(1, $repository->nextSerialSequence('2026-12'));
        $this->assertSame(1, $repository->nextSerialSequence('2026-11'));
    }

    public function test_purge_requires_maintenance_mode_and_an_enabled_administrator(): void
    {
        $memo = ServiceDeficiencyMemo::factory()->create();
        $actor = $this->administrator();

        $this->artisan('sdm:purge-test-data', ['--actor' => $actor->id, '--force' => true])->assertFailed();

        $this->app->maintenanceMode()->activate([]);
        $this->artisan('sdm:purge-test-data', ['--force' => true])->assertFailed();
        $this->artisan('sdm:purge-test-data', ['--actor' => User::factory()->create()->id, '--force' => true])->assertFailed();
        $actor->update(['is_enabled' => false]);
        $this->artisan('sdm:purge-test-data', ['--actor' => $actor->id, '--force' => true])->assertFailed();

        $this->assertModelExists($memo);
        $this->assertDatabaseMissing('audit_logs', ['event' => 'sdm.test_data.purged']);
    }

    public function test_declining_confirmation_preserves_records(): void
    {
        $memo = ServiceDeficiencyMemo::factory()->create();
        $actor = $this->administrator();
        $this->app->maintenanceMode()->activate([]);

        $this->artisan('sdm:purge-test-data', ['--actor' => $actor->id])
            ->expectsConfirmation('Permanently delete all application-created SDMs and reset their serial sequences?', 'no')
            ->assertFailed();

        $this->assertModelExists($memo);
    }

    public function test_database_cleanup_rolls_back_and_files_remain_if_auditing_fails(): void
    {
        $memo = ServiceDeficiencyMemo::factory()->create();
        $actor = $this->administrator();
        SdmSerialSequence::query()->create(['period' => '2026-12', 'last_number' => 5]);
        $path = "sdm-memos/{$memo->id}/test.pdf";
        Storage::disk('local')->put($path, 'test');
        $this->app->maintenanceMode()->activate([]);
        $this->mock(AuditLogRepositoryInterface::class)
            ->shouldReceive('create')->once()->andThrow(new RuntimeException('Audit insert failed.'));

        try {
            $this->artisan('sdm:purge-test-data', ['--actor' => $actor->id, '--force' => true])->run();
            $this->fail('The failed audit insert should stop the cleanup.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Audit insert failed.', $exception->getMessage());
        }

        $this->assertModelExists($memo);
        $this->assertDatabaseHas('sdm_serial_sequences', ['period' => '2026-12', 'last_number' => 5]);
        Storage::disk('local')->assertExists($path);
    }

    public function test_failed_file_cleanup_can_be_retried_after_database_cleanup(): void
    {
        $memo = ServiceDeficiencyMemo::factory()->create();
        $actor = $this->administrator();
        $path = "sdm-memos/{$memo->id}/test.pdf";
        $disk = Storage::disk('local');
        $disk->put($path, 'test');
        $this->app->maintenanceMode()->activate([]);
        $failingDisk = Mockery::mock($disk);
        $failingDisk->shouldReceive('deleteDirectory')->with('sdm-memos')->once()->andReturnFalse();
        Storage::set('local', $failingDisk);

        $this->artisan('sdm:purge-test-data', ['--actor' => $actor->id, '--force' => true])
            ->expectsOutputToContain('Database cleanup committed, but SDM file cleanup failed.')
            ->assertFailed();

        $this->assertModelMissing($memo);
        $this->assertDatabaseHas('audit_logs', ['event' => 'sdm.test_data.purged', 'actor_id' => $actor->id]);
        $disk->assertExists($path);

        Storage::set('local', $disk);
        $this->artisan('sdm:purge-test-data', ['--actor' => $actor->id, '--force' => true])->assertSuccessful();
        $disk->assertMissing($path);
    }

    private function administrator(): User
    {
        return User::factory()->create()->assignRole(UserRole::Administrator);
    }
}
