<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Contractor;
use App\Models\HistoricalSdm;
use App\Models\HistoricalSdmImport;
use App\Models\OutsourcedStaff;
use HistoricalStaffConflictCorrection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class HistoricalStaffConflictCorrectionTest extends TestCase
{
    use RefreshDatabase;

    private string $report;

    protected function setUp(): void
    {
        parent::setUp();
        require_once base_path('tools/reconcile-historical-staff-conflicts.php');
        $this->report = tempnam(sys_get_temp_dir(), 'historical-conflicts-');
    }

    protected function tearDown(): void
    {
        unlink($this->report);
        parent::tearDown();
    }

    public function test_accepts_history_with_or_without_staff_and_preserves_other_issues(): void
    {
        $agency = Contractor::factory()->create();
        $import = $this->historicalImport($agency);
        $staff = OutsourcedStaff::factory()->for($agency)->create(['employee_id' => '00123', 'aadhaar_number' => '123456789012']);
        OutsourcedStaff::factory()->for(Contractor::factory())->create(['employee_id' => 'MISSING']);
        $linked = $this->historicalRecord($import, 2, '00123');
        $missing = $this->historicalRecord($import, 3, 'MISSING', ['staff_unmatched', 'station_unmatched']);
        $blank = $this->historicalRecord($import, 4, null);
        $unlisted = $this->historicalRecord($import, 5, 'UNLISTED');
        $this->writeReport([$linked, $missing, $blank], $unlisted);

        $correction = new HistoricalStaffConflictCorrection;
        $preview = $correction->run($this->report);

        $this->assertSame(3, $preview['updated']);
        $this->assertSame(1, $preview['linked']);
        $this->assertSame(2, $preview['accepted_without_staff']);
        $this->assertSame(['staff_unmatched'], $linked->fresh()->import_issues);
        $this->assertDatabaseCount('audit_logs', 0);

        $result = $correction->run($this->report, true);

        $this->assertSame($preview['updated'], $result['updated']);
        $this->assertSame($staff->id, $linked->fresh()->outsourced_staff_id);
        $this->assertSame([], $linked->fresh()->import_issues);
        $this->assertNull($missing->fresh()->outsourced_staff_id);
        $this->assertSame(['station_unmatched'], $missing->fresh()->import_issues);
        $this->assertSame('MISSING', $missing->fresh()->employee_number);
        $this->assertNull($blank->fresh()->employee_number);
        $this->assertSame([], $blank->fresh()->import_issues);
        $this->assertSame(['staff_unmatched'], $unlisted->fresh()->import_issues);
        $this->assertSame(1, $import->fresh()->summary['staff_unmatched']);
        $this->assertSame(1, $import->fresh()->summary['station_unmatched']);
        $this->assertDatabaseCount('historical_sdms', 4);
        $this->assertDatabaseCount('outsourced_staff', 2);

        $audit = AuditLog::query()->where('event', 'historical_sdm.staff_match_reconciled')->sole();
        $this->assertSame($import->id, $audit->auditable_id);
        $this->assertStringNotContainsString('123456789012', json_encode([$audit->before_values, $audit->after_values]));

        $rerun = $correction->run($this->report, true);
        $this->assertSame(0, $rerun['updated']);
        $this->assertSame(3, $rerun['already_resolved']);
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_rejects_report_from_another_database_without_partial_writes(): void
    {
        $import = $this->historicalImport(Contractor::factory()->create());
        $valid = $this->historicalRecord($import, 2, 'EMP1');
        $mismatched = $this->historicalRecord($import, 3, 'EMP2');
        $this->writeReport([$valid, $mismatched]);
        $mismatched->update(['employee_number' => 'OTHER']);

        try {
            (new HistoricalStaffConflictCorrection)->run($this->report, true);
            $this->fail('Expected a report identity mismatch.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('does not match', $exception->getMessage());
        }

        $this->assertSame(['staff_unmatched'], $valid->fresh()->import_issues);
        $this->assertDatabaseCount('audit_logs', 0);
    }

    public function test_preserves_identity_conflicts_when_a_staff_number_now_exists(): void
    {
        $agency = Contractor::factory()->create();
        $import = $this->historicalImport($agency);
        OutsourcedStaff::factory()->for($agency)->create(['employee_id' => 'EMP1', 'aadhaar_number' => '123456789012']);
        $record = $this->historicalRecord($import, 2, 'EMP1');
        $record->update(['aadhaar_number' => '987654321098']);
        $this->writeReport([$record]);

        $result = (new HistoricalStaffConflictCorrection)->run($this->report, true);

        $this->assertSame(1, $result['identity_conflicts']);
        $this->assertNull($record->fresh()->outsourced_staff_id);
        $this->assertSame(['staff_identity_conflict'], $record->fresh()->import_issues);
        $this->assertSame(1, $import->fresh()->summary['staff_identity_conflict']);
    }

    private function historicalImport(Contractor $agency): HistoricalSdmImport
    {
        return HistoricalSdmImport::query()->create([
            'contractor_id' => $agency->id, 'source_file' => 'History.xlsx', 'source_sha256' => str_repeat('a', 64),
            'source_sheet' => 'Records', 'row_count' => 4, 'summary' => ['staff_unmatched' => 4, 'station_unmatched' => 1],
        ]);
    }

    private function historicalRecord(HistoricalSdmImport $import, int $row, ?string $number, array $issues = ['staff_unmatched']): HistoricalSdm
    {
        return HistoricalSdm::query()->create([
            'import_id' => $import->id, 'contractor_id' => $import->contractor_id, 'source_row' => $row,
            'employee_number' => $number, 'memo_number' => 'MEMO-'.$row, 'source_station' => 'STN',
            'negative_points' => 5, 'import_issues' => $issues,
        ]);
    }

    private function writeReport(array $records, ?HistoricalSdm $unlisted = null): void
    {
        $handle = fopen($this->report, 'w');
        fputcsv($handle, ['timestamp', 'source', 'record_id', 'import_id', 'contractor', 'employee_number', 'memo_number', 'station', 'source_file', 'worksheet', 'source_row', 'reason', 'affected_sql', 'count'], escape: '');
        foreach ([...$records, ...($unlisted ? [$unlisted] : [])] as $record) {
            fputcsv($handle, [
                '2026-12-31', 'Historical SDM', $record->id, $record->import_id, $record->import->contractor->name,
                $record->employee_number, $record->memo_number, $record->source_station, $record->import->source_file,
                $record->import->source_sheet, $record->source_row, $record === $unlisted ? 'station unmatched' : 'staff unmatched', '', 1,
            ], escape: '');
        }
        fclose($handle);
    }
}
