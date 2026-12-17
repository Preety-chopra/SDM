<?php

namespace App\Repositories\Eloquent;

use App\Contracts\Repositories\PenaltyLetterRegisterRepositoryInterface;
use App\Enums\MemoStatus;
use App\Models\Contractor;
use App\Models\OutsourcedStaff;
use App\Models\ServiceDeficiencyMemo;
use App\Support\OutsourcedStaffIdentifier;
use App\Support\TableDateSorting;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

final class PenaltyLetterRegisterRepository implements PenaltyLetterRegisterRepositoryInterface
{
    public function contractors(): Collection
    {
        return Contractor::query()
            ->whereIn('id', $this->approved()->select('contractor_id'))
            ->orderBy('name')->get(['id', 'name']);
    }

    public function page(array $criteria): LengthAwarePaginator
    {
        return $this->query($criteria, true)->paginate($criteria['per_page'], page: $criteria['page']);
    }

    public function memos(array $criteria, bool $includeAadhaar): LazyCollection
    {
        return $this->query($criteria, $includeAadhaar)->lazy(250);
    }

    private function approved(?string $penalty = null): Builder
    {
        return ServiceDeficiencyMemo::query()
            ->whereNotIn('service_deficiency_memos.status', [MemoStatus::Draft, MemoStatus::Cancelled])
            ->whereHas('latestApprovedAssessment', fn (Builder $assessment) => $assessment
                ->when($penalty !== null, fn (Builder $query) => $query->where('proposed_total', $penalty)))
            ->where(fn (Builder $query) => $query
                ->where('service_deficiency_memos.status', MemoStatus::PendingPenaltyLetter)
                ->orWhereHas('currentPenaltyLetter'));
    }

    private function query(array $criteria, bool $includeAadhaar): Builder
    {
        // A revised approval awaits a fresh letter even while the last revision is still marked current.
        $query = $this->approved($criteria['penalty'])
            ->where('service_deficiency_memos.status', $criteria['tab'] === 'pending' ? '=' : '!=', MemoStatus::PendingPenaltyLetter)
            ->when($criteria['contractor_id'], fn (Builder $query, int $id) => $query->where('service_deficiency_memos.contractor_id', $id))
            ->when($criteria['submitted_on'] ?? null, fn (Builder $query, string $date) => $query->whereDate('submitted_at', $date))
            ->leftJoin('outsourced_staff as staff', fn (JoinClause $join) => $join
                ->on('staff.contractor_id', '=', 'service_deficiency_memos.contractor_id')
                ->on('staff.employee_id', '=', 'service_deficiency_memos.employee_number'))
            ->when($criteria['aadhaar_hash'] ?? null, fn (Builder $query, string $hash) => $query
                ->where(fn (Builder $query) => $query->where('staff.aadhaar_lookup_hash', $hash)
                    ->orWhere(fn (Builder $legacy) => $legacy->whereNull('staff.employee_id')->whereRaw('LENGTH(employee_number) >= 12'))))
            ->select([
                'service_deficiency_memos.id', 'service_deficiency_memos.contractor_id', 'service_type', 'serial_number', 'submitted_at', 'line_code', 'line_name',
                'station_name', 'staff_name', 'employee_number', 'station_record_brief_remarks', 'sm_remarks',
                'staff.name as employee_name', 'staff.gender as employee_gender', 'staff.employee_id as file_number',
            ])
            ->afterQuery($this->resolveLegacyIdentifiers(...))
            ->with(['latestApprovedAssessment', 'deficiencies:id,memo_id,type,remarks', 'cashCheck:id,memo_id,difference_amount,remarks']);

        if ($includeAadhaar) {
            $query->addSelect('staff.aadhaar_number as employee_aadhaar')->withCasts(['employee_aadhaar' => 'encrypted']);
        }

        (new TableDateSorting('submitted_at', $criteria['direction']))->apply($query, ['submitted_at']);

        return $query;
    }

    private function resolveLegacyIdentifiers(Collection $memos): void
    {
        // Older memos could store an Aadhaar instead of the file number. Resolve each batch within its contractors.
        $legacy = $memos->whereNull('file_number')->filter(fn (ServiceDeficiencyMemo $memo) => filled($memo->contractor_id)
            && OutsourcedStaffIdentifier::aadhaar((string) $memo->employee_number) !== null);
        if ($legacy->isEmpty()) {
            return;
        }

        $hashes = $legacy->mapWithKeys(fn (ServiceDeficiencyMemo $memo) => [
            $memo->id => OutsourcedStaffIdentifier::hash(OutsourcedStaffIdentifier::aadhaar($memo->employee_number)),
        ]);
        $profiles = OutsourcedStaff::query()->whereIn('contractor_id', $legacy->pluck('contractor_id')->unique())
            ->whereIn('aadhaar_lookup_hash', $hashes->unique()->values())
            ->get(['contractor_id', 'aadhaar_lookup_hash', 'employee_id', 'name', 'gender'])
            ->groupBy(fn (OutsourcedStaff $staff) => $staff->contractor_id.':'.$staff->aadhaar_lookup_hash);

        foreach ($legacy as $memo) {
            $matches = $profiles->get($memo->contractor_id.':'.$hashes[$memo->id]);
            if ($matches?->count() === 1) {
                $memo->setRelation('legacyStaff', $matches->first());
            }
        }
    }
}
