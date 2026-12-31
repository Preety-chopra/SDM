<?php

namespace App\Repositories\Eloquent;

use App\Contracts\Repositories\EmployeeHistoryRepositoryInterface;
use App\Enums\MemoStatus;
use App\Models\Contractor;
use App\Models\HistoricalSdm;
use App\Models\OutsourcedStaff;
use App\Models\ServiceDeficiencyMemo;
use App\Support\OutsourcedStaffIdentifier;
use App\Support\TableDateSorting;
use App\Support\TablePagination;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

final class EmployeeHistoryRepository implements EmployeeHistoryRepositoryInterface
{
    public function __construct(private TablePagination $pagination, private TableDateSorting $sorting) {}

    public function priorTotalsForMemo(int $memoId): array
    {
        $query = ServiceDeficiencyMemo::query()->select('id')->whereKey($memoId);
        $history = CmcSdmTableQuery::withLiveMemoHistory($query, countFinalWarnings: true)->toBase()->firstOrFail();
        $warnings = (int) $history->live_final_warnings + (int) $history->imported_final_warnings;

        return [
            'points' => (float) $history->cumulative_negative_points,
            'final_warnings' => $warnings,
            'final_warning_level' => max($warnings, (int) $history->live_final_warning_level, (int) $history->imported_final_warning_level),
        ];
    }

    public function agenciesWithEmployee(?int $contractorId, string $employeeNumber, array $recordContractorIds): Collection
    {
        return Contractor::query()->with([
            'outsourcedStaff' => fn ($query) => $query
                ->where('employee_id', $employeeNumber)->select('id', 'contractor_id', 'name', 'aadhaar_number'),
            'serviceContracts' => fn ($query) => $query->where('status', 'published')
                ->orderBy('contract_number')->orderBy('id')->select('id', 'contractor_id', 'contract_number'),
        ])
            ->when($contractorId !== null, fn (Builder $query) => $query->whereKey($contractorId))
            ->when($contractorId === null, fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->whereHas('outsourcedStaff', fn (Builder $staff) => $staff->where('employee_id', $employeeNumber))
                ->orWhereIn('id', $recordContractorIds)))
            ->get(['id', 'name', 'code']);
    }

    public function workingRecords(?int $contractorId, string $employeeNumber): Collection
    {
        $imports = $this->employeeImports($contractorId, $employeeNumber);
        $memos = $this->employeeMemos($contractorId, $employeeNumber);
        $employee = OutsourcedStaff::query()->where('employee_id', $employeeNumber)
            ->when($contractorId !== null, fn (Builder $query) => $query->where('contractor_id', $contractorId))
            ->first(['contractor_id', 'aadhaar_number']);
        $aadhaar = OutsourcedStaffIdentifier::aadhaar($employee?->aadhaar_number ?? '')
            ?? (clone $imports)->select(['id', 'aadhaar_number'])->lazyById(200)
                ->map(fn (HistoricalSdm $record) => OutsourcedStaffIdentifier::aadhaar($record->aadhaar_number ?? ''))->first(fn ($number) => $number !== null);

        if ($aadhaar !== null) {
            $staff = OutsourcedStaff::query()->where('aadhaar_lookup_hash', OutsourcedStaffIdentifier::hash($aadhaar))
                ->when($contractorId !== null, fn (Builder $query) => $query->where('contractor_id', $contractorId))
                ->get(['id', 'contractor_id', 'employee_id']);
            $identities = $staff->map(fn (OutsourcedStaff $person) => [$person->contractor_id, $person->employee_id])->toBase();
            // Imported Aadhaar values are encrypted, so compare normalized values in bounded chunks.
            $matchingImports = $this->employeeImports($contractorId, null)
                ->select(['id', 'contractor_id', 'employee_number', 'outsourced_staff_id', 'aadhaar_number'])->lazyById(200)
                ->filter(function (HistoricalSdm $record) use ($aadhaar, $employee, $employeeNumber, $identities, $staff): bool {
                    $number = OutsourcedStaffIdentifier::aadhaar($record->aadhaar_number ?? '');

                    return $number !== null ? $number === $aadhaar : (($record->employee_number === $employeeNumber
                        && ($employee === null || $record->contractor_id === $employee->contractor_id))
                        || $staff->contains('id', $record->outsourced_staff_id)
                        || $identities->contains(fn (array $identity) => $identity === [$record->contractor_id, $record->employee_number]));
                })->collect();
            $imports = $this->employeeImports($contractorId, null)->whereKey($matchingImports->pluck('id'));
            $identities = $identities->concat($matchingImports->map(fn (HistoricalSdm $record) => [$record->contractor_id, $record->employee_number]))->unique();
            $memos = $this->employeeMemos($contractorId, null)->where(function (Builder $query) use ($employee, $employeeNumber, $identities): void {
                $query->where(fn (Builder $query) => $query->where('employee_number', $employeeNumber)
                    ->when($employee !== null, fn (Builder $query) => $query->where('contractor_id', $employee->contractor_id)));
                foreach ($identities as [$agencyId, $number]) {
                    if (filled($number)) {
                        $query->orWhere(fn (Builder $query) => $query->where('contractor_id', $agencyId)->where('employee_number', $number));
                    }
                }
            });
        }

        $imported = $imports->get([
            'id', 'contractor_id', 'incident_date', 'source_date', 'memo_number', 'source_line', 'source_station',
            'employee_name', 'employee_number', 'aadhaar_number', 'discrepancies', 'recommended_action',
            'contractor_penalty', 'negative_points',
        ])->toBase();
        $memos = $memos
            ->with(['latestApprovedAssessment', 'latestAssessment', 'deficiencies:id,memo_id,type,remarks', 'cashCheck:id,memo_id,difference_amount,hidden_cash_amount,remarks', 'station:id,code'])
            ->get(['id', 'contractor_id', 'incident_date', 'incident_time', 'serial_number', 'line_code', 'line_name', 'station_id', 'station_name',
                'staff_name', 'employee_number', 'service_type', 'status', 'station_record_brief_remarks', 'sm_remarks']);

        return $imported->concat($memos)->sortBy(fn (HistoricalSdm|ServiceDeficiencyMemo $record) => [
            $record->incident_date?->toDateString() ?? '9999-12-31',
            $record instanceof HistoricalSdm ? 0 : 1,
            $record->id,
        ])->values();
    }

    public function memos(?int $contractorId, ?string $employeeNumber, ?int $excludeMemoId = null, bool $highlightStaffProposal = false, ?string $serialNumber = null, array $assessmentFilters = []): LengthAwarePaginator
    {
        return $this->employeeMemos($contractorId, $employeeNumber)->select('service_deficiency_memos.*')
            ->with('contractor:id,name')
            ->when(filled($serialNumber), fn (Builder $query) => $query->whereLike('serial_number', '%'.$serialNumber.'%'))
            ->when($excludeMemoId, fn (Builder $query) => $query->whereKeyNot($excludeMemoId))
            ->tap(fn (Builder $query) => AssessmentColumnQuery::apply($query, $assessmentFilters))
            ->tap(CmcSdmTableQuery::forLiveMemos(...))
            ->when($highlightStaffProposal, CmcSdmTableQuery::withStaffProposal(...))
            ->orderByDesc('incident_date')->orderByDesc('id')
            ->tap(fn (Builder $query) => $this->sorting->apply($query, ['incident_date']))
            ->paginate($this->pagination->perPage, ['*'], 'memos_page')->withQueryString();
    }

    public function historicalRecords(?int $contractorId, ?string $employeeNumber, ?string $serialNumber = null, array $assessmentFilters = []): LengthAwarePaginator
    {
        return $this->employeeImports($contractorId, $employeeNumber)->select([
            'id', 'contractor_id', 'memo_number', 'employee_name', 'employee_number', 'aadhaar_number', 'incident_date', 'source_date',
            'source_station', 'source_line', 'discrepancies', 'recommended_action',
            'contractor_penalty', 'negative_points', 'cp_number',
        ])->with('contractor:id,name')
            ->tap(CmcSdmTableQuery::forImportedMemos(...))
            ->when(filled($serialNumber), fn (Builder $query) => $query->whereLike('memo_number', '%'.$serialNumber.'%'))
            ->tap(fn (Builder $query) => AssessmentColumnQuery::apply($query, $assessmentFilters))
            ->orderByDesc('incident_date')->orderByDesc('id')
            ->tap(fn (Builder $query) => $this->sorting->apply($query, ['incident_date']))
            ->paginate($this->pagination->perPage, ['*'], 'historical_page')->withQueryString();
    }

    public function employeeNumberSuggestions(string $term, ?int $contractorId): Collection
    {
        $prefix = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
        $numbers = $this->employeeMemos($contractorId, null)->select('employee_number')
            ->whereRaw("employee_number LIKE ? ESCAPE '!'", [$prefix])->toBase();
        $imported = $this->employeeImports($contractorId, null)->select('employee_number')
            ->whereRaw("employee_number LIKE ? ESCAPE '!'", [$prefix])->toBase();

        return $numbers->union($imported)->orderBy('employee_number')->limit(20)->pluck('employee_number');
    }

    public function assessmentFilterOptions(?int $contractorId, ?string $employeeNumber, ?int $excludeMemoId = null, ?string $serialNumber = null): array
    {
        return [
            'live' => AssessmentColumnQuery::options($this->employeeMemos($contractorId, $employeeNumber)
                ->when($excludeMemoId, fn (Builder $query) => $query->whereKeyNot($excludeMemoId))
                ->when(filled($serialNumber), fn (Builder $query) => $query->whereLike('serial_number', '%'.$serialNumber.'%'))),
            'imported' => AssessmentColumnQuery::options($this->employeeImports($contractorId, $employeeNumber)
                ->when(filled($serialNumber), fn (Builder $query) => $query->whereLike('memo_number', '%'.$serialNumber.'%'))),
        ];
    }

    private function employeeMemos(?int $contractorId, ?string $employeeNumber): Builder
    {
        return ServiceDeficiencyMemo::query()
            ->when($contractorId !== null, fn (Builder $query) => $query->where('contractor_id', $contractorId))
            ->when(filled($employeeNumber), fn (Builder $query) => $query->where('employee_number', $employeeNumber))
            ->where('status', '!=', MemoStatus::Draft->value);
    }

    private function employeeImports(?int $contractorId, ?string $employeeNumber): Builder
    {
        return HistoricalSdm::query()
            ->when($contractorId !== null, fn (Builder $query) => $query->where('contractor_id', $contractorId))
            ->when(filled($employeeNumber), fn (Builder $query) => $query->where('employee_number', $employeeNumber));
    }
}
