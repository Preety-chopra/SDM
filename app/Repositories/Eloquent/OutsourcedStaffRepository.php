<?php

namespace App\Repositories\Eloquent;

use App\Contracts\Repositories\OutsourcedStaffRepositoryInterface;
use App\Models\OutsourcedStaff;
use App\Support\TablePagination;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

final class OutsourcedStaffRepository implements OutsourcedStaffRepositoryInterface
{
    public function __construct(private TablePagination $pagination) {}

    public function paginate(array $filters): LengthAwarePaginator
    {
        return OutsourcedStaff::query()
            ->with('contractor:id,name')
            ->when($filters['q'] ?? null, function (Builder $query, string $search): void {
                $query->where(function (Builder $query) use ($search): void {
                    $query->where('employee_id', 'like', '%'.$search.'%')
                        ->orWhere('name', 'like', '%'.$search.'%')
                        ->orWhere('entry_permit_number', 'like', '%'.$search.'%');
                });
            })
            ->when($filters['contractor_id'] ?? null, fn (Builder $query, $id) => $query->where('contractor_id', $id))
            ->when(isset($filters['is_active']), fn (Builder $query) => $query->where('is_active', $filters['is_active']))
            ->when($filters['verification_status'] ?? null, fn (Builder $query, string $status) => $query->where('verification_status', $status))
            ->orderBy('employee_id')->orderBy('id')
            ->paginate($this->pagination->perPage)->withQueryString()->appends(['is_active' => $filters['is_active'] ?? '']);
    }

    public function save(?OutsourcedStaff $staff, array $attributes): OutsourcedStaff
    {
        $staff ??= new OutsourcedStaff;
        $staff->fill($attributes)->save();

        return $staff;
    }

    public function employeeIds(): array
    {
        return OutsourcedStaff::query()->pluck('employee_id')->all();
    }

    public function identifiersForUpdate(): Collection
    {
        return OutsourcedStaff::query()->lockForUpdate()->get(['id', 'contractor_id', 'employee_id', 'aadhaar_number']);
    }

    public function findByEmployeeIdsForUpdate(array $employeeIds): Collection
    {
        return OutsourcedStaff::query()
            ->whereIn(DB::raw('LOWER(employee_id)'), array_map('mb_strtolower', $employeeIds))
            ->lockForUpdate()->get();
    }

    public function matchingIdentifier(string $employeeId, ?string $aadhaarHash, int $contractorId): Collection
    {
        return OutsourcedStaff::query()->select(['id', 'employee_id', 'name'])
            ->where('contractor_id', $contractorId)
            ->where(function (Builder $query) use ($employeeId, $aadhaarHash): void {
                $query->where('employee_id', $employeeId);
                if ($aadhaarHash !== null) {
                    $query->orWhere('aadhaar_lookup_hash', $aadhaarHash);
                }
            })->limit(2)->get();
    }

    public function matchingRecallStaff(int $contractorId, array $employeeIds, array $aadhaarHashes, array $staffIds = []): Collection
    {
        return OutsourcedStaff::query()->where('contractor_id', $contractorId)
            ->where(fn (Builder $query) => $query->whereIn('employee_id', $employeeIds)
                ->orWhereIn('aadhaar_lookup_hash', $aadhaarHashes)->orWhereIn('id', $staffIds))
            ->get(['id', 'employee_id', 'name', 'father_name', 'designation', 'date_of_birth', 'aadhaar_number', 'aadhaar_lookup_hash']);
    }

    public function employeeIdSuggestions(string $prefix, int $contractorId): Collection
    {
        $pattern = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $prefix).'%';

        return OutsourcedStaff::query()->select(['employee_id', 'name'])
            ->where('contractor_id', $contractorId)
            ->whereRaw("employee_id LIKE ? ESCAPE '!'", [$pattern])
            ->orderBy('employee_id')->limit(10)->get();
    }
}
