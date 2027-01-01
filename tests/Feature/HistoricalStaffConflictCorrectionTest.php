<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Contractor;
use App\Models\HistoricalSdm;
use App\Models\HistoricalSdmImport;
use App\Models\OutsourcedStaff;
use App\Services\EmployeeHistoryService;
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

    public function test_accepts_csv_rounded_decimal_memo_numbers_without_changing_the_original_values(): void
    {
        $import = $this->historicalImport(Contractor::factory()->create());
        $record = $this->historicalRecord($import, 2, '30388/KSJ');
        $record->update(['memo_number' => '94455.66667']);
        $this->writeReport([$record]);
        $record->update(['memo_number' => '94455.666666666701']);

        $correction = new HistoricalStaffConflictCorrection;
        $this->assertSame(1, $correction->run($this->report)['updated']);
        $this->assertSame(1, $correction->run($this->report, true)['updated']);
        $this->assertSame('94455.666666666701', $record->fresh()->memo_number);
        $this->assertSame([], $record->fresh()->import_issues);

        $output = fopen('php://memory', 'w+');
        $this->assertSame(1, $correction->verify($this->report, $output)['verified_records']);
        fclose($output);
    }

    public function test_rejects_a_decimal_memo_number_that_does_not_round_to_the_report_value(): void
    {
        $import = $this->historicalImport(Contractor::factory()->create());
        $record = $this->historicalRecord($import, 2, '30388/KSJ');
        $record->update(['memo_number' => '94455.66667']);
        $this->writeReport([$record]);
        $record->update(['memo_number' => '94455.666654321']);

        $this->expectExceptionMessage('Report does not match this database');
        (new HistoricalStaffConflictCorrection)->run($this->report, true);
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

    public function test_identifies_blank_employee_numbers_from_agency_history_and_staff_by_aadhaar_or_name(): void
    {
        $agency = Contractor::factory()->create();
        $import = $this->historicalImport($agency);
        $known = $this->historicalRecord($import, 2, 'OLD001', []);
        $known->update(['employee_name' => 'Amit Kumar', 'aadhaar_number' => '111122223333', 'incident_date' => '2025-01-01']);
        $byAadhaar = $this->historicalRecord($import, 3, null);
        $byAadhaar->update(['employee_name' => 'Amit', 'aadhaar_number' => '1111 2222 3333', 'incident_date' => '2025-01-02']);
        $byName = $this->historicalRecord($import, 4, null, []);
        $byName->update(['employee_name' => '  AMIT   KUMAR ', 'incident_date' => '2025-01-03']);
        $staff = OutsourcedStaff::factory()->for($agency)->create(['employee_id' => 'STAFF01', 'name' => 'Sunita Devi', 'aadhaar_number' => '444455556666']);
        $byStaff = $this->historicalRecord($import, 5, null);
        $byStaff->update(['employee_name' => 'Sunita Devi', 'aadhaar_number' => '444455556666']);
        $this->writeReport([$byAadhaar, $byName, $byStaff]);

        $correction = new HistoricalStaffConflictCorrection;
        $preview = $correction->run($this->report);
        $this->assertSame(2, $preview['identified_by_aadhaar']);
        $this->assertSame(1, $preview['identified_by_name']);
        $this->assertNull($byAadhaar->fresh()->employee_number);

        $result = $correction->run($this->report, true);
        $this->assertSame(3, $result['updated']);
        $this->assertSame('OLD001', $byAadhaar->fresh()->employee_number);
        $this->assertSame('OLD001', $byName->fresh()->employee_number);
        $this->assertNull($byAadhaar->fresh()->outsourced_staff_id);
        $this->assertSame('STAFF01', $byStaff->fresh()->employee_number);
        $this->assertSame($staff->id, $byStaff->fresh()->outsourced_staff_id);

        $workingRecord = app(EmployeeHistoryService::class)->workingRecord($agency->id, 'OLD001');
        $this->assertCount(3, $workingRecord->rows);
        $this->assertSame(15.0, $workingRecord->rows->last()['cumulative']);
        $history = app(EmployeeHistoryService::class)->search(['contractor_id' => $agency->id, 'employee_number' => 'OLD001']);
        $this->assertSame(3, $history['historicalRecords']->total());
        $this->assertSame(10.0, (float) $history['historicalRecords']->first()->cumulative_negative_points);

        $rerun = $correction->run($this->report, true);
        $this->assertSame(0, $rerun['updated']);
        $this->assertSame(3, $rerun['already_identified']);
        $this->assertDatabaseCount('audit_logs', 1);
    }

    public function test_leaves_blank_numbers_unidentified_when_aadhaar_conflicts_or_names_are_ambiguous_or_belong_to_another_agency(): void
    {
        $agency = Contractor::factory()->create();
        $import = $this->historicalImport($agency);
        $first = $this->historicalRecord($import, 2, 'EMP1', []);
        $first->update(['employee_name' => 'Rahul Kumar', 'aadhaar_number' => '111122223333']);
        $second = $this->historicalRecord($import, 3, 'EMP2', []);
        $second->update(['employee_name' => 'Rahul Kumar', 'aadhaar_number' => '444455556666']);
        $another = $this->historicalRecord($import, 4, 'EMP3', []);
        $another->update(['employee_name' => 'Neha Singh', 'aadhaar_number' => '777788889999']);
        OutsourcedStaff::factory()->for(Contractor::factory())->create(['employee_id' => 'OTHER', 'name' => 'Ravi Singh', 'aadhaar_number' => '999988887777']);
        $ambiguous = $this->historicalRecord($import, 5, null);
        $ambiguous->update(['employee_name' => 'Rahul Kumar']);
        $conflict = $this->historicalRecord($import, 6, null);
        $conflict->update(['employee_name' => 'Neha Singh', 'aadhaar_number' => '222233334444']);
        $differentAgency = $this->historicalRecord($import, 7, null);
        $differentAgency->update(['employee_name' => 'Ravi Singh', 'aadhaar_number' => '999988887777']);
        $duplicateAadhaar = $this->historicalRecord($import, 8, 'EMP4', []);
        $duplicateAadhaar->update(['employee_name' => 'Other Name', 'aadhaar_number' => '111122223333']);
        $ambiguousAadhaar = $this->historicalRecord($import, 9, null);
        $ambiguousAadhaar->update(['aadhaar_number' => '111122223333']);
        $this->writeReport([$ambiguous, $conflict, $differentAgency, $ambiguousAadhaar]);

        $result = (new HistoricalStaffConflictCorrection)->run($this->report, true);

        $this->assertSame(4, $result['blank_unresolved']);
        $this->assertSame(2, $result['ambiguous']);
        $this->assertSame(1, $result['identity_conflicts']);
        $this->assertNull($ambiguous->fresh()->employee_number);
        $this->assertSame(['staff_ambiguous'], $ambiguous->fresh()->import_issues);
        $this->assertNull($conflict->fresh()->employee_number);
        $this->assertSame(['staff_identity_conflict'], $conflict->fresh()->import_issues);
        $this->assertNull($differentAgency->fresh()->employee_number);
        $this->assertNull($ambiguousAadhaar->fresh()->employee_number);
        $this->assertSame(['staff_ambiguous'], $ambiguousAadhaar->fresh()->import_issues);
    }

    public function test_verification_exports_the_actual_cumulative_points_and_all_history_for_employees_outside_the_staff_master(): void
    {
        $agency = Contractor::factory()->create();
        $import = $this->historicalImport($agency);
        $prior = $this->historicalRecord($import, 2, 'EMP1', []);
        $prior->update(['incident_date' => '2025-01-01', 'negative_points' => 3.5]);
        $current = $this->historicalRecord($import, 3, 'EMP1');
        $current->update(['incident_date' => '2025-01-02']);
        $later = $this->historicalRecord($import, 4, 'EMP1', []);
        $later->update(['incident_date' => '2025-01-03', 'negative_points' => 2]);
        $blank = $this->historicalRecord($import, 5, null);
        $blank->update(['incident_date' => '2025-01-04']);
        $this->writeReport([$current, $blank]);

        $correction = new HistoricalStaffConflictCorrection;
        $before = fopen('php://memory', 'w+');
        $summary = $correction->verify($this->report, $before);
        $this->assertSame(2, $summary['verified_records']);
        $this->assertSame(2, $summary['staff_unmatched_remaining']);
        $this->assertSame(1, $summary['blank_employee_numbers']);
        $this->assertSame(10.0, $summary['target_negative_points']);
        $this->assertSame(['staff_unmatched'], $current->fresh()->import_issues);
        $this->assertDatabaseCount('audit_logs', 0);
        fclose($before);

        $correction->run($this->report, true);
        $after = fopen('php://memory', 'w+');
        $summary = $correction->verify($this->report, $after);
        $this->assertSame(0, $summary['staff_unmatched_remaining']);
        $this->assertSame(1, $summary['identified_without_staff_master']);
        $this->assertSame(10.0, $summary['target_negative_points']);
        rewind($after);
        $header = fgetcsv($after, escape: '');
        $rows = [];
        while (($row = fgetcsv($after, escape: '')) !== false) {
            $row = array_combine($header, $row);
            $rows[$row['record_id']] = $row;
        }
        fclose($after);

        $this->assertSame('no', $rows[$current->id]['staff_master_available']);
        $this->assertSame('3.50', $rows[$current->id]['prior_cumulative_negative_points']);
        $this->assertSame('8.50', $rows[$current->id]['cumulative_through_record']);
        $this->assertSame('3', $rows[$current->id]['historical_record_count']);
        $this->assertSame('10.50', $rows[$current->id]['total_historical_negative_points']);
        $this->assertSame('', $rows[$blank->id]['prior_cumulative_negative_points']);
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
