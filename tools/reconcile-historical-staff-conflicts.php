<?php

use App\Models\HistoricalSdm;
use App\Models\HistoricalSdmImport;
use App\Models\OutsourcedStaff;
use App\Services\AuditService;
use App\Support\OutsourcedStaffIdentifier;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

/** One-time correction for the historical SDM database conflict CSV. */
final class HistoricalStaffConflictCorrection
{
    private const STAFF_ISSUES = ['staff_unmatched', 'staff_ambiguous', 'staff_identity_conflict'];

    public function run(string $path, bool $apply = false): array
    {
        $report = $this->readReport($path);
        $reportHash = hash_file('sha256', $path);

        return DB::transaction(function () use ($report, $reportHash, $apply): array {
            $totals = $this->emptyTotals();
            $totals['agency_breakdown'] = [];

            foreach ($report as $importId => $entries) {
                $import = HistoricalSdmImport::query()->with('contractor')->lockForUpdate()->find($importId);
                if ($import === null) {
                    throw new RuntimeException("Report does not match this database: import {$importId} is missing.");
                }

                $records = HistoricalSdm::query()->where('import_id', $importId)->whereKey(array_keys($entries))
                    ->lockForUpdate()->get()->keyBy('id');
                $staff = OutsourcedStaff::query()->where('contractor_id', $import->contractor_id)
                    ->sharedLock()->get(['id', 'employee_id', 'aadhaar_lookup_hash']);
                $employees = $staff->groupBy(fn (OutsourcedStaff $person) => mb_strtoupper($person->employee_id));
                $aadhaarMatches = $staff->whereNotNull('aadhaar_lookup_hash')->groupBy('aadhaar_lookup_hash');
                $staffById = $staff->keyBy('id');

                $counts = $this->emptyTotals();
                $before = [];
                $after = [];
                foreach ($entries as $id => $entry) {
                    $record = $records->get($id);
                    $this->verifyRecord($record, $import, $entry);
                    $counts['rows']++;
                    if (blank($record->employee_number)) {
                        $counts['blank_employee_number']++;
                    }
                    if (! in_array('staff_unmatched', $record->import_issues, true)) {
                        $counts['already_resolved']++;

                        continue;
                    }

                    $issues = array_values(array_diff($record->import_issues, ['staff_unmatched']));
                    $staffId = $record->outsourced_staff_id;
                    $number = $record->employee_number;
                    $hash = OutsourcedStaffIdentifier::hash(OutsourcedStaffIdentifier::aadhaar($record->aadhaar_number ?? ''));
                    $candidates = filled($number) ? $employees->get(mb_strtoupper($number), collect()) : $aadhaarMatches->get($hash ?? '', collect());

                    if ($staffId !== null) {
                        if (! $staffById->has($staffId) || ! $candidates->contains('id', $staffId)) {
                            throw new RuntimeException("Report does not match the existing staff association on historical record {$id}.");
                        }
                        $counts['already_linked']++;
                    } elseif (in_array('staff_identity_conflict', $issues, true) || ($candidates->count() === 1 && $hash !== null
                        && $candidates->first()->aadhaar_lookup_hash !== null && ! hash_equals($candidates->first()->aadhaar_lookup_hash, $hash))) {
                        $issues[] = 'staff_identity_conflict';
                        $counts['identity_conflicts']++;
                    } elseif (in_array('staff_ambiguous', $issues, true) || $candidates->count() > 1) {
                        $issues[] = 'staff_ambiguous';
                        $counts['ambiguous']++;
                    } elseif ($candidates->count() === 1) {
                        $staffId = $candidates->first()->id;
                        $counts['linked']++;
                    } else {
                        // The source agency and employee number are sufficient for historical reporting.
                        $counts['accepted_without_staff']++;
                    }

                    $issues = array_values(array_unique($issues));
                    $counts['updated']++;
                    $before[] = ['id' => $id, 'outsourced_staff_id' => $record->outsourced_staff_id, 'import_issues' => $record->import_issues];
                    $after[] = ['id' => $id, 'outsourced_staff_id' => $staffId, 'import_issues' => $issues];
                    if ($apply) {
                        $record->update(['outsourced_staff_id' => $staffId, 'import_issues' => $issues]);
                    }
                }

                if ($apply && $counts['updated'] > 0) {
                    $oldSummary = $import->summary;
                    $summary = $oldSummary;
                    foreach (self::STAFF_ISSUES as $issue) {
                        $count = $import->records()->whereJsonContains('import_issues', $issue)->count();
                        if ($count > 0) {
                            $summary[$issue] = $count;
                        } else {
                            unset($summary[$issue]);
                        }
                    }
                    $import->update(['summary' => $summary]);
                    app(AuditService::class)->record($import, null, 'historical_sdm.staff_match_reconciled', [
                        'summary' => $oldSummary,
                        'records' => $before,
                    ], [
                        'report_sha256' => $reportHash,
                        'summary' => $summary,
                        'counts' => $counts,
                        'records' => $after,
                    ]);
                }

                foreach ($counts as $key => $count) {
                    $totals[$key] += $count;
                }
                $totals['agency_breakdown'][] = ['agency' => $import->contractor->name, 'import_id' => $importId, ...$counts];
            }

            return $totals;
        });
    }

    private function emptyTotals(): array
    {
        return array_fill_keys(['rows', 'updated', 'linked', 'already_linked', 'accepted_without_staff', 'blank_employee_number', 'identity_conflicts', 'ambiguous', 'already_resolved'], 0);
    }

    private function verifyRecord(?HistoricalSdm $record, HistoricalSdmImport $import, array $entry): void
    {
        if ($record === null || $record->contractor_id !== $import->contractor_id
            || $import->contractor?->name !== $entry['contractor']
            || $import->source_file !== $entry['source_file'] || $import->source_sheet !== $entry['worksheet']
            || (string) $record->source_row !== $entry['source_row']
            || (string) $record->employee_number !== $entry['employee_number']
            || (string) $record->memo_number !== $entry['memo_number']
            || (string) $record->source_station !== $entry['station']) {
            throw new RuntimeException('Report does not match this database: historical record '.$entry['record_id'].' (import '.$entry['import_id'].'). Corrections aborted.');
        }
    }

    private function readReport(string $path): array
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new RuntimeException('The report file is missing or unreadable.');
        }

        $handle = fopen($path, 'r');
        try {
            $header = fgetcsv($handle, escape: '');
            if ($header !== false) {
                $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', $header[0]);
            }
            $required = ['source', 'record_id', 'import_id', 'contractor', 'employee_number', 'memo_number', 'station', 'source_file', 'worksheet', 'source_row', 'reason'];
            if ($header === false || array_diff($required, $header) || count(array_unique($header)) !== count($header)) {
                throw new RuntimeException('Unexpected conflict report headers.');
            }

            $report = [];
            $seen = [];
            $line = 1;
            while (($values = fgetcsv($handle, escape: '')) !== false) {
                $line++;
                if ($values === [null]) {
                    continue;
                }
                if (count($header) !== count($values)) {
                    throw new RuntimeException("Malformed report row {$line}.");
                }
                $entry = array_combine($header, $values);
                if ($entry['reason'] !== 'staff unmatched' || $entry['source'] !== 'Historical SDM') {
                    continue;
                }
                foreach (['record_id', 'import_id', 'source_row'] as $field) {
                    if (! ctype_digit($entry[$field]) || (int) $entry[$field] <= 0) {
                        throw new RuntimeException("Invalid historical record identifier on report row {$line}.");
                    }
                }
                $id = (int) $entry['record_id'];
                if (isset($seen[$id])) {
                    throw new RuntimeException("Repeated staff-unmatched report record {$id}.");
                }
                $seen[$id] = true;
                $report[(int) $entry['import_id']][$id] = $entry;
            }
            if ($report === []) {
                throw new RuntimeException('No historical staff-unmatched entries found in the report.');
            }

            ksort($report);

            return $report;
        } finally {
            fclose($handle);
        }
    }
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    if ($argc < 2 || $argc > 3 || ($argc === 3 && $argv[2] !== '--apply')) {
        fwrite(STDERR, "Usage: php tools/reconcile-historical-staff-conflicts.php <report.csv> [--apply]\n");
        exit(1);
    }

    try {
        require dirname(__DIR__).'/vendor/autoload.php';
        $app = require dirname(__DIR__).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        $apply = ($argv[2] ?? '') === '--apply';
        $result = (new HistoricalStaffConflictCorrection)->run($argv[1], $apply);
        echo $apply ? "Correction committed.\n" : "Preview complete. No changes made.\n";
        echo json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL;
    } catch (Throwable $exception) {
        fwrite(STDERR, 'Correction aborted: '.$exception->getMessage().PHP_EOL);
        exit(1);
    }
}
