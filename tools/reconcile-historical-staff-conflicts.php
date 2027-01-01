<?php

use App\Models\AuditLog;
use App\Models\HistoricalSdm;
use App\Models\HistoricalSdmImport;
use App\Models\OutsourcedStaff;
use App\Repositories\Eloquent\CmcSdmTableQuery;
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
        $blankReportIds = [];
        foreach ($report as $entries) {
            foreach ($entries as $id => $entry) {
                if (blank($entry['employee_number'])) {
                    $blankReportIds[$id] = true;
                }
            }
        }

        return DB::transaction(function () use ($report, $reportHash, $blankReportIds, $apply): array {
            $totals = $this->emptyTotals();
            $totals['agency_breakdown'] = [];
            $totals['employee_number_matches'] = [];
            $totals['unidentified_record_ids'] = [];

            foreach ($report as $importId => $entries) {
                $import = HistoricalSdmImport::query()->with('contractor')->lockForUpdate()->find($importId);
                if ($import === null) {
                    throw new RuntimeException("Report does not match this database: import {$importId} is missing.");
                }

                $records = HistoricalSdm::query()->where('import_id', $importId)->whereKey(array_keys($entries))
                    ->lockForUpdate()->get()->keyBy('id');
                $staff = OutsourcedStaff::query()->where('contractor_id', $import->contractor_id)
                    ->sharedLock()->get(['id', 'employee_id', 'name', 'aadhaar_lookup_hash']);
                $employees = $staff->groupBy(fn (OutsourcedStaff $person) => mb_strtoupper($person->employee_id));
                $aadhaarMatches = $staff->whereNotNull('aadhaar_lookup_hash')->groupBy('aadhaar_lookup_hash');
                $staffById = $staff->keyBy('id');
                $evidence = array_intersect_key($entries, $blankReportIds) === [] ? [] : $this->identityEvidence($import->contractor_id, $staff, $blankReportIds);

                $counts = $this->emptyTotals();
                $before = [];
                $after = [];
                foreach ($entries as $id => $entry) {
                    $record = $records->get($id);
                    $this->verifyRecord($record, $import, $entry);
                    $counts['rows']++;
                    $number = $record->employee_number;
                    $hash = OutsourcedStaffIdentifier::hash(OutsourcedStaffIdentifier::aadhaar($record->aadhaar_number ?? ''));
                    $identificationMethod = null;
                    $identificationIssue = null;
                    if (isset($blankReportIds[$id])) {
                        $counts['blank_employee_number']++;
                        if (filled($number)) {
                            $counts['already_identified']++;
                        } else {
                            [$number, $identificationMethod, $identificationIssue] = $this->identify($record->employee_name, $hash, $evidence);
                            if ($identificationMethod !== null) {
                                $counts['identified_by_'.$identificationMethod]++;
                                $totals['employee_number_matches'][] = ['record_id' => $id, 'employee_number' => $number, 'method' => $identificationMethod];
                            } else {
                                $counts['blank_unresolved']++;
                                $totals['unidentified_record_ids'][] = $id;
                            }
                        }
                    }
                    if (! in_array('staff_unmatched', $record->import_issues, true) && $identificationMethod === null) {
                        $counts['already_resolved']++;

                        continue;
                    }

                    $issues = array_values(array_diff($record->import_issues, ['staff_unmatched']));
                    $staffId = $record->outsourced_staff_id;
                    $candidates = filled($number) ? $employees->get(mb_strtoupper($number), collect()) : $aadhaarMatches->get($hash ?? '', collect());

                    if ($identificationIssue !== null && $staffId === null) {
                        $issues[] = $identificationIssue;
                        $counts[$identificationIssue === 'staff_ambiguous' ? 'ambiguous' : 'identity_conflicts']++;
                    } elseif ($staffId !== null) {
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
                    $previous = ['id' => $id, 'outsourced_staff_id' => $record->outsourced_staff_id, 'import_issues' => $record->import_issues];
                    $changes = ['outsourced_staff_id' => $staffId, 'import_issues' => $issues];
                    $identityAudit = [];
                    if ($identificationMethod !== null) {
                        $previous['employee_number'] = $record->employee_number;
                        $changes['employee_number'] = $number;
                        $identityAudit['identification_method'] = $identificationMethod;
                    }
                    $before[] = $previous;
                    $after[] = ['id' => $id, ...$changes, ...$identityAudit];
                    if ($apply) {
                        $record->update($changes);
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

    /** Export the actual SDM cumulative-point calculation for each report record. */
    public function verify(string $path, $output): array
    {
        $report = $this->readReport($path);
        $ids = [];
        foreach ($report as $entries) {
            $ids = [...$ids, ...array_keys($entries)];
        }

        $imports = HistoricalSdmImport::query()->with('contractor')->whereKey(array_keys($report))->get()->keyBy('id');
        $employeeHistory = DB::table('historical_sdms as employee_history')
            ->whereColumn('employee_history.contractor_id', 'historical_sdms.contractor_id')
            ->whereColumn('employee_history.employee_number', 'historical_sdms.employee_number');
        $employeeStaff = DB::table('outsourced_staff as employee_staff')
            ->whereColumn('employee_staff.contractor_id', 'historical_sdms.contractor_id')
            ->whereColumn('employee_staff.employee_id', 'historical_sdms.employee_number');

        $records = HistoricalSdm::query()->whereKey($ids)
            ->select(['id', 'import_id', 'contractor_id', 'source_row', 'source_station', 'employee_number', 'memo_number', 'incident_date', 'negative_points', 'outsourced_staff_id', 'import_issues'])
            ->addSelect([
                'historical_record_count' => (clone $employeeHistory)->selectRaw('COUNT(*)'),
                'total_historical_negative_points' => (clone $employeeHistory)->selectRaw('COALESCE(SUM(employee_history.negative_points), 0)'),
                'staff_master_count' => $employeeStaff->selectRaw('COUNT(*)'),
            ])->tap(CmcSdmTableQuery::forImportedMemos(...))
            ->orderBy('contractor_id')->orderBy('employee_number')->orderBy('incident_date')->orderBy('id')->get();
        $recordsById = $records->keyBy('id');
        foreach ($report as $importId => $entries) {
            $import = $imports->get($importId);
            if ($import === null) {
                throw new RuntimeException("Report does not match this database: import {$importId} is missing.");
            }
            foreach ($entries as $id => $entry) {
                $this->verifyRecord($recordsById->get($id), $import, $entry);
            }
        }

        $summary = [
            'report_records' => count($ids), 'verified_records' => $records->count(), 'staff_unmatched_remaining' => 0,
            'blank_employee_numbers' => 0, 'blank_source_records_identified' => 0, 'identified_without_staff_master' => 0,
            'missing_incident_dates' => 0, 'target_negative_points' => 0.0, 'unassigned_negative_points' => 0.0,
            'audit_events_for_report' => AuditLog::query()->where('event', 'historical_sdm.staff_match_reconciled')
                ->where('after_values->report_sha256', hash_file('sha256', $path))->count(),
        ];

        fputcsv($output, ['record_id', 'import_id', 'contractor_id', 'agency', 'source_employee_number', 'employee_number', 'memo_number', 'incident_date',
            'staff_master_available', 'staff_linked', 'negative_points', 'prior_cumulative_negative_points', 'cumulative_through_record',
            'historical_record_count', 'total_historical_negative_points', 'import_issues'], escape: '');

        foreach ($records as $record) {
            $entry = $report[$record->import_id][$record->id];
            $identified = filled($record->employee_number);
            $staffExists = (int) $record->staff_master_count > 0;
            $dated = $record->incident_date !== null;
            $points = $record->negative_points;
            $priorPoints = $identified && $dated ? (float) $record->cumulative_negative_points : null;
            $throughRecord = $priorPoints === null ? null : $priorPoints + (float) $points;
            $summary['staff_unmatched_remaining'] += (int) in_array('staff_unmatched', $record->import_issues, true);
            $summary['blank_employee_numbers'] += (int) ! $identified;
            $summary['blank_source_records_identified'] += (int) (blank($entry['employee_number']) && $identified);
            $summary['identified_without_staff_master'] += (int) ($identified && ! $staffExists);
            $summary['missing_incident_dates'] += (int) ! $dated;
            $summary['target_negative_points'] += (float) $points;
            if (! $identified) {
                $summary['unassigned_negative_points'] += (float) $points;
            }

            fputcsv($output, [
                $record->id, $record->import_id, $record->contractor_id, $imports->get($record->import_id)->contractor->name,
                $entry['employee_number'], $record->employee_number, $record->memo_number, $record->incident_date?->toDateString(),
                $staffExists ? 'yes' : 'no', $record->outsourced_staff_id !== null ? 'yes' : 'no', $points,
                $priorPoints === null ? null : number_format($priorPoints, 2, '.', ''),
                $throughRecord === null ? null : number_format($throughRecord, 2, '.', ''),
                $identified ? $record->historical_record_count : null,
                $identified ? number_format((float) $record->total_historical_negative_points, 2, '.', '') : null,
                implode(';', $record->import_issues),
            ], escape: '');
        }

        $summary['target_negative_points'] = round($summary['target_negative_points'], 2);
        $summary['unassigned_negative_points'] = round($summary['unassigned_negative_points'], 2);

        return $summary;
    }

    private function emptyTotals(): array
    {
        return array_fill_keys(['rows', 'updated', 'linked', 'already_linked', 'accepted_without_staff', 'blank_employee_number', 'identified_by_aadhaar', 'identified_by_name', 'already_identified', 'blank_unresolved', 'identity_conflicts', 'ambiguous', 'already_resolved'], 0);
    }

    private function identityEvidence(int $contractorId, iterable $staff, array $blankReportIds): array
    {
        $evidence = [];
        foreach ($staff as $person) {
            $this->addEvidence($evidence, $person->employee_id, $person->name, $person->aadhaar_lookup_hash);
        }

        $history = HistoricalSdm::query()->where('contractor_id', $contractorId)
            ->select(['id', 'employee_number', 'employee_name', 'aadhaar_number'])->sharedLock()->lazyById(500);
        foreach ($history as $record) {
            $hash = OutsourcedStaffIdentifier::hash(OutsourcedStaffIdentifier::aadhaar($record->aadhaar_number ?? ''));
            // Do not use previously inferred employee numbers as independent matching evidence.
            $number = isset($blankReportIds[$record->id]) ? null : $record->employee_number;
            $this->addEvidence($evidence, $number, $record->employee_name, $hash);
        }

        return $evidence;
    }

    private function addEvidence(array &$evidence, ?string $number, ?string $name, ?string $hash): void
    {
        $normalizedName = $this->normalizeName($name);
        if ($normalizedName !== null && $hash !== null) {
            $evidence['name_hashes'][$normalizedName][$hash] = true;
        }
        if (blank($number)) {
            return;
        }

        $key = mb_strtoupper(trim($number));
        $evidence['numbers'][$key] ??= $number;
        if ($hash !== null) {
            $evidence['hash_numbers'][$hash][$key] = true;
            $evidence['number_hashes'][$key][$hash] = true;
        }
        if ($normalizedName !== null) {
            $evidence['name_numbers'][$normalizedName][$key] = true;
        }
    }

    private function normalizeName(?string $name): ?string
    {
        $name = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name ?? '')));

        return preg_match('/^\p{L}[\p{L}\p{M}.\x27’ -]* \p{L}[\p{L}\p{M}.\x27’ -]*$/u', $name)
            && ! in_array($name, ['not found', 'not available', 'not known', 'unknown employee', 'no name', 'staff name'], true) ? $name : null;
    }

    private function identify(?string $name, ?string $hash, array $evidence): array
    {
        $aadhaarNumbers = array_keys($evidence['hash_numbers'][$hash ?? ''] ?? []);
        if (count($aadhaarNumbers) > 1) {
            return [null, null, 'staff_ambiguous'];
        }
        if (count($aadhaarNumbers) === 1) {
            $key = $aadhaarNumbers[0];
            if (count($evidence['number_hashes'][$key] ?? []) > 1) {
                return [null, null, 'staff_identity_conflict'];
            }

            return [$evidence['numbers'][$key], 'aadhaar', null];
        }

        $normalizedName = $this->normalizeName($name);
        $nameNumbers = array_keys($evidence['name_numbers'][$normalizedName ?? ''] ?? []);
        if (count($nameNumbers) > 1) {
            return [null, null, 'staff_ambiguous'];
        }
        if (count($nameNumbers) !== 1) {
            return [null, null, null];
        }

        $key = $nameNumbers[0];
        $knownHashes = ($evidence['number_hashes'][$key] ?? []) + ($evidence['name_hashes'][$normalizedName] ?? []);
        if (count($knownHashes) > 1 || ($hash !== null && $knownHashes !== [] && ! isset($knownHashes[$hash]))) {
            return [null, null, 'staff_identity_conflict'];
        }

        return [$evidence['numbers'][$key], 'name', null];
    }

    private function verifyRecord(?HistoricalSdm $record, HistoricalSdmImport $import, array $entry): void
    {
        $context = 'Report does not match this database: historical record '.$entry['record_id'].' (import '.$entry['import_id'].')';
        if ($record === null) {
            throw new RuntimeException($context.' is missing. Corrections aborted.');
        }

        $previouslyIdentified = blank($entry['employee_number']) && filled($record->employee_number)
            && ! in_array('staff_unmatched', $record->import_issues, true);
        $checks = [
            'contractor_id' => $record->contractor_id === $import->contractor_id,
            'contractor' => $import->contractor?->name === $entry['contractor'],
            'source_file' => $import->source_file === $entry['source_file'],
            'worksheet' => $import->source_sheet === $entry['worksheet'],
            'source_row' => (string) $record->source_row === $entry['source_row'],
            'employee_number' => (string) $record->employee_number === $entry['employee_number'] || $previouslyIdentified,
            'memo_number' => $this->memoNumberMatches((string) $record->memo_number, $entry['memo_number']),
            'station' => (string) $record->source_station === $entry['station'],
        ];
        $mismatches = array_keys(array_filter($checks, fn (bool $matches): bool => ! $matches));
        if ($mismatches !== []) {
            throw new RuntimeException($context.' differs in '.implode(', ', $mismatches).'. Corrections aborted.');
        }
    }

    private function memoNumberMatches(string $stored, string $reported): bool
    {
        if ($stored === $reported) {
            return true;
        }

        // The exported KSJ report rounded some numeric memo references to five decimal places.
        // Require the same integer part and exact decimal rounding, with no floating-point conversion.
        if (! preg_match('/^(\d+)\.(\d{5})$/D', $reported, $reportParts)
            || ! preg_match('/^(\d+)\.(\d{6,})$/D', $stored, $storedParts)
            || $reportParts[1] !== $storedParts[1]) {
            return false;
        }

        $fraction = (int) substr($storedParts[2], 0, 5) + ((int) $storedParts[2][5] >= 5 ? 1 : 0);

        return str_pad((string) $fraction, 5, '0', STR_PAD_LEFT) === $reportParts[2];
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
    if ($argc < 2 || $argc > 3 || ($argc === 3 && ! in_array($argv[2], ['--apply', '--verify'], true))) {
        fwrite(STDERR, "Usage: php tools/reconcile-historical-staff-conflicts.php <report.csv> [--apply|--verify]\n");
        exit(1);
    }

    try {
        require dirname(__DIR__).'/vendor/autoload.php';
        $app = require dirname(__DIR__).'/bootstrap/app.php';
        $app->make(Kernel::class)->bootstrap();
        if (($argv[2] ?? '') === '--verify') {
            $summary = (new HistoricalStaffConflictCorrection)->verify($argv[1], STDOUT);
            fwrite(STDERR, json_encode($summary, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL);
            exit(0);
        }
        $apply = ($argv[2] ?? '') === '--apply';
        $result = (new HistoricalStaffConflictCorrection)->run($argv[1], $apply);
        echo $apply ? "Correction committed.\n" : "Preview complete. No changes made.\n";
        echo json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE).PHP_EOL;
    } catch (Throwable $exception) {
        fwrite(STDERR, 'Correction aborted: '.$exception->getMessage().PHP_EOL);
        exit(1);
    }
}
