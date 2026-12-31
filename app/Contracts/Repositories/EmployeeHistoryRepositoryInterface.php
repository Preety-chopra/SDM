<?php

namespace App\Contracts\Repositories;

use App\Models\HistoricalSdm;
use App\Models\ServiceDeficiencyMemo;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface EmployeeHistoryRepositoryInterface
{
    /** @return array{points: float, final_warnings: int, final_warning_level: int} */
    public function priorTotalsForMemo(int $memoId): array;

    public function agenciesWithEmployee(?int $contractorId, string $employeeNumber, array $recordContractorIds): Collection;

    /** @return Collection<int, HistoricalSdm|ServiceDeficiencyMemo> */
    public function workingRecords(?int $contractorId, string $employeeNumber): Collection;

    public function memos(?int $contractorId, ?string $employeeNumber, ?int $excludeMemoId = null, bool $highlightStaffProposal = false, ?string $serialNumber = null, array $assessmentFilters = []): LengthAwarePaginator;

    public function historicalRecords(?int $contractorId, ?string $employeeNumber, ?string $serialNumber = null, array $assessmentFilters = []): LengthAwarePaginator;

    public function assessmentFilterOptions(?int $contractorId, ?string $employeeNumber, ?int $excludeMemoId = null, ?string $serialNumber = null): array;

    /** @return Collection<int, string> */
    public function employeeNumberSuggestions(string $term, ?int $contractorId): Collection;
}
