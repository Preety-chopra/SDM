<?php

namespace App\Services;

use App\Contracts\Repositories\EmployeeHistoryRepositoryInterface;
use App\Enums\MemoStatus;
use App\Enums\UserRole;
use App\Enums\WorkflowStepType;
use App\Models\HistoricalSdm;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use App\Support\AssessmentColumnFilters;
use App\Support\EmployeeHistoryReport;
use App\Support\LineCode;
use App\Support\OutsourcedStaffIdentifier;
use App\Support\TableDateSorting;
use App\Support\WholeRupees;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class EmployeeHistoryService
{
    public function __construct(private EmployeeHistoryRepositoryInterface $history, private AuditService $audit, private MemoAssessmentService $assessments, private TableDateSorting $sorting) {}

    /** @return array{points: float|null, final_warnings: int|null, final_warning_level: int|null}|null */
    public function staffAssessmentTotals(ServiceDeficiencyMemo $memo, User $viewer): ?array
    {
        if ($memo->currentWorkflowStep?->stage !== WorkflowStepType::CmcAssessment
            || ! $viewer->hasRole(UserRole::CmcStaff->value)
            || ! $viewer->can('act', $memo)) {
            return null;
        }

        if (! $memo->contractor_id || blank($memo->employee_number)) {
            return ['points' => null, 'final_warnings' => null, 'final_warning_level' => null];
        }

        return $this->history->priorTotalsForMemo($memo->id);
    }

    public function search(array $filters, ?int $excludeMemoId = null, bool $highlightStaffProposal = false): array
    {
        $hasIdentity = filled($filters['contractor_id'] ?? null) || filled($filters['employee_number'] ?? null);
        $contractorId = filled($filters['contractor_id'] ?? null) ? (int) $filters['contractor_id'] : null;

        return [
            'filters' => $filters,
            'memos' => $hasIdentity ? $this->history->memos($contractorId, $filters['employee_number'] ?? null, $excludeMemoId, $highlightStaffProposal, $filters['serial_number'] ?? null, $filters) : null,
            'historicalRecords' => $hasIdentity ? $this->history->historicalRecords($contractorId, $filters['employee_number'] ?? null, $filters['serial_number'] ?? null, $filters) : null,
            'assessmentFilterOptions' => $hasIdentity ? $this->history->assessmentFilterOptions($contractorId, $filters['employee_number'] ?? null, $excludeMemoId, $filters['serial_number'] ?? null) : [],
        ];
    }

    /** @return Collection<int, string> */
    public function employeeNumberSuggestions(string $term, ?int $contractorId): Collection
    {
        return $this->history->employeeNumberSuggestions($term, $contractorId);
    }

    public function workingRecord(int $contractorId, string $employeeNumber, ?string $serialNumber = null): EmployeeHistoryReport
    {
        $agency = $this->history->agencyWithEmployee($contractorId, $employeeNumber);
        $employee = $agency->outsourcedStaff->first();
        $aadhaar = $employee?->aadhaar_number;
        $records = $this->history->workingRecords($contractorId, $employeeNumber);
        $total = 0;
        $rows = collect();
        $lastDatedName = null;
        $lastName = null;
        foreach ($records as $index => $record) {
            $row = $record instanceof HistoricalSdm ? $this->importedRow($record) : $this->liveRow($record);
            if (filled($row['name'])) {
                $lastName = $row['name'];
                if ($record->incident_date !== null) {
                    $lastDatedName = $lastName;
                }
            }
            $total = round($total + (($row['pending'] ?? false) ? 0 : ($row['points'] ?? 0)), 2);
            $rows->push([
                ...$row,
                'sequence' => $index + 1,
                'name' => $row['name'] ?: $employee?->name,
                'number' => $record->employee_number,
                'aadhaar' => $row['aadhaar'] ?? $aadhaar,
                'cumulative' => $total,
            ]);
        }

        $name = preg_replace('/^Sh\.\s+/i', '', $employee?->name ?? $lastDatedName ?? $lastName ?? '—');
        $agencyName = $agency->code && str_starts_with($agency->name, $agency->code.' (') ? $agency->code : $agency->name;
        $agencyName = preg_replace('~^M/s\.?\s+~i', '', $agencyName);

        return new EmployeeHistoryReport(
            'Previous working record',
            filled($serialNumber) ? $rows->whereStrict('memo', $serialNumber)->values() : $rows,
            [
                'name' => $name,
                'number' => $employeeNumber,
                'aadhaar' => $aadhaar ?? $rows->pluck('aadhaar')->filter()->last(),
                'contractor' => 'M/s '.$agencyName,
                'contract' => $agency->serviceContracts->pluck('contract_number')->filter()->unique()->implode("\n"),
            ],
        );
    }

    public function filterWorkingRecord(EmployeeHistoryReport $report, array $filters): array
    {
        $options = [];
        foreach (AssessmentColumnFilters::REPORT_FIELDS as $field => $key) {
            $options[$field] = AssessmentColumnFilters::options($report->rows->pluck($key), $field);
        }

        $report = AssessmentColumnFilters::workingRecord($report, $filters);

        return [
            'report' => new EmployeeHistoryReport($report->heading, $this->sorting->workingRecordRows($report->rows), $report->details),
            'assessmentFilterOptions' => $options,
        ];
    }

    public function reportForExport(int $contractorId, string $employeeNumber, User $actor): ?EmployeeHistoryReport
    {
        $report = $this->workingRecord($contractorId, $employeeNumber);
        if ($report->rows->isEmpty()) {
            return null;
        }

        $this->audit->record($actor, $actor, 'employee_history.export_requested', after: [
            'contractor_id' => $contractorId,
            'employee_number' => OutsourcedStaffIdentifier::mask($employeeNumber),
            'record_count' => $report->rows->count(),
        ]);

        return $report;
    }

    public function reportForPrint(int $contractorId, string $employeeNumber, User $actor, ?string $serialNumber = null): ?EmployeeHistoryReport
    {
        $report = $this->workingRecord($contractorId, $employeeNumber, $serialNumber);
        if ($report->rows->isEmpty()) {
            return null;
        }

        $this->audit->record($actor, $actor, 'employee_history.print_requested', after: [
            'contractor_id' => $contractorId,
            'employee_number' => OutsourcedStaffIdentifier::mask($employeeNumber),
            'record_count' => $report->rows->count(),
        ]);

        return $report;
    }

    private function importedRow(HistoricalSdm $record): array
    {
        return [
            'date' => $record->incident_date ?? $record->source_date,
            'memo' => $record->memo_number,
            'line' => LineCode::display($record->source_line),
            'station' => $record->source_station,
            'name' => $record->employee_name,
            'aadhaar' => OutsourcedStaffIdentifier::aadhaar($record->aadhaar_number ?? ''),
            'discrepancies' => $record->discrepancies,
            'action' => $record->recommended_action,
            'penalty' => $record->contractor_penalty === null ? null : (int) WholeRupees::format($record->contractor_penalty, false),
            'points' => $record->negative_points === null ? null : (float) $record->negative_points,
        ];
    }

    private function liveRow(ServiceDeficiencyMemo $memo): array
    {
        $cancelled = $memo->status === MemoStatus::Cancelled;
        $award = $cancelled ? null : $memo->latestApprovedAssessment;
        $pending = ! $cancelled && $award === null && $memo->status !== MemoStatus::Closed;
        $points = $pending
            ? ($memo->latestAssessment?->negative_points ?? $this->assessments->negativePointsPrefill($memo))
            : $award?->negative_points;
        $cash = $memo->cashCheck;
        $description = $memo->deficiencyLabels()->values()->concat($memo->deficiencies->pluck('remarks'))
            ->push($cash?->amount !== null ? "Rs. {$cash->amount} {$cash->amount_type}" : null, $cash?->remarks, $memo->station_record_brief_remarks, $memo->sm_remarks)
            ->filter(fn ($value) => filled($value))->unique()->implode("\n");

        return [
            'memo_id' => $memo->id,
            'pending' => $pending,
            'date' => $memo->incident_date,
            'incident_time' => $memo->incident_time,
            'memo' => $memo->serial_number ?: 'SDM #'.$memo->id,
            'line' => LineCode::display($memo->line_code) ?: $memo->line_name,
            'station' => $memo->station?->code ?: $memo->station_name,
            'name' => $memo->staff_name,
            'discrepancies' => $description ?: null,
            'action' => $cancelled ? $memo->status->label() : ($pending ? 'Under Process/scrutiny' : (filled($award?->staff_action) ? Str::headline($award->staff_action) : null)),
            'penalty' => $award?->proposed_total === null ? null : (int) WholeRupees::format($award->proposed_total, false),
            'points' => $points === null ? null : (int) $points,
        ];
    }

    public function forMemo(ServiceDeficiencyMemo $memo, bool $highlightStaffProposal = false, ?string $serialNumber = null, array $assessmentFilters = []): array
    {
        if (! $memo->contractor_id || blank($memo->employee_number)) {
            return ['filters' => [], 'memos' => null, 'historicalRecords' => null];
        }

        return $this->search([
            ...$assessmentFilters,
            'serial_number' => $serialNumber,
            'contractor_id' => $memo->contractor_id,
            'employee_number' => $memo->employee_number,
        ], $memo->id, $highlightStaffProposal);
    }
}
