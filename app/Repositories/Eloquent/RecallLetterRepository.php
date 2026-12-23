<?php

namespace App\Repositories\Eloquent;

use App\Contracts\Repositories\RecallLetterRepositoryInterface;
use App\Enums\MemoStatus;
use App\Models\Contractor;
use App\Models\RecallLetter;
use App\Models\ServiceContract;
use App\Models\ServiceDeficiencyMemo;
use App\Support\TablePagination;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

final class RecallLetterRepository implements RecallLetterRepositoryInterface
{
    public function __construct(private TablePagination $pagination) {}

    public function pendingAgencies(array $filters): Collection
    {
        return Contractor::query()
            ->whereIn('id', $this->queueQuery($filters)->select('service_deficiency_memos.contractor_id'))
            ->when($filters['contractor_id'] ?? null, fn (Builder $query, int $id) => $query->orWhereKey($id))
            ->orderBy('name')->get(['id', 'name']);
    }

    public function pendingQueue(array $filters): Collection
    {
        return $this->queueQuery($filters)
            ->when($filters['contractor_id'] ?? null, fn (Builder $query, int $id) => $query->where('contractor_id', $id))
            ->with(['serviceContract:id,contract_group,version,contract_number', 'latestAssessment:id,memo_id,approved_at'])
            ->orderBy('employee_number')->orderBy('id')
            ->get(['id', 'contractor_id', 'service_contract_id', 'employee_number', 'staff_name']);
    }

    private function queueQuery(array $filters): Builder
    {
        return $this->outstanding($filters)
            ->whereHas('serviceContract', fn (Builder $contract) => $contract
                ->whereColumn('service_contracts.contractor_id', 'service_deficiency_memos.contractor_id'));
    }

    public function history(): LengthAwarePaginator
    {
        return RecallLetter::query()->latest('id')->paginate($this->pagination->perPage, ['id', 'letter_number', 'created_at', 'agency_name', 'contract_number', 'employees'])->withQueryString();
    }

    public function lockAgency(int $id): Contractor
    {
        return Contractor::query()->lockForUpdate()->findOrFail($id);
    }

    public function pendingMemos(ServiceContract $contract, array $filters, bool $lock = false): Collection
    {
        return $this->outstanding($filters)
            ->where('contractor_id', $contract->contractor_id)
            ->whereHas('serviceContract', fn (Builder $query) => $query
                ->where('contractor_id', $contract->contractor_id)->where('contract_group', $contract->contract_group)
                ->where('contract_number', $contract->contract_number))
            ->orderBy('employee_number')->orderBy('id')
            ->when($lock, fn (Builder $query) => $query->lockForUpdate(), fn (Builder $query) => $query->with('latestAssessment:id,memo_id,approved_at'))
            ->get(['id', 'employee_number', 'staff_name']);
    }

    private function outstanding(array $filters): Builder
    {
        $from = $filters['date_from'] ?? null;
        $end = isset($filters['date_to']) ? Carbon::parse($filters['date_to'])->addDay()->toDateString() : null;

        return ServiceDeficiencyMemo::query()->whereIn('service_deficiency_memos.status', [
            MemoStatus::PendingPenaltyLetter, MemoStatus::ObjectionWindow, MemoStatus::PendingDeduction, MemoStatus::Closed,
        ])->whereHas('latestAssessment', fn (Builder $assessment) => $assessment->where('status', 'approved')->where('staff_action', 'recall')
            ->when($from, fn (Builder $query) => $query->where('approved_at', '>=', $from.' 00:00:00'))
            ->when($end, fn (Builder $query) => $query->where('approved_at', '<', $end.' 00:00:00')))
            ->whereNotExists(fn ($used) => $used->selectRaw('1')->from('recall_letter_memos')
                ->whereColumn('recall_letter_memos.memo_id', 'service_deficiency_memos.id'));
    }

    public function nextSequence(ServiceContract $contract): int
    {
        return 1 + (int) RecallLetter::query()->where('contractor_id', $contract->contractor_id)
            ->where('contract_group', $contract->contract_group)->max('sequence');
    }

    public function numberExists(int $agencyId, string $number, ?int $except = null): bool
    {
        return RecallLetter::query()->where('contractor_id', $agencyId)->where('letter_number', $number)
            ->when($except, fn (Builder $query) => $query->whereKeyNot($except))->exists();
    }

    public function create(array $attributes, array $memoIds): RecallLetter
    {
        $letter = RecallLetter::query()->create($attributes);
        $letter->memos()->attach($memoIds);

        return $letter;
    }

    public function lockLetter(int $id): RecallLetter
    {
        return RecallLetter::query()->lockForUpdate()->findOrFail($id);
    }

    public function update(RecallLetter $letter, array $attributes): void
    {
        $letter->update($attributes);
    }
}
