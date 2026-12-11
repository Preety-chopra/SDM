<?php

namespace App\Repositories\Eloquent;

use App\Contracts\Repositories\AftCashCheckReportRepositoryInterface;
use App\Enums\UserPermission;
use App\Models\AftCashCheckReport;
use App\Models\Line;
use App\Models\OutsourcedStaff;
use App\Models\Station;
use App\Models\User;
use App\Support\TableDateSorting;
use App\Support\TablePagination;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

final class AftCashCheckReportRepository implements AftCashCheckReportRepositoryInterface
{
    public function __construct(private TablePagination $pagination, private TableDateSorting $sorting) {}

    public function paginateFor(User $user, bool $pending = false): LengthAwarePaginator
    {
        return AftCashCheckReport::query()->with('currentStep')->withCount('entries')
            ->when(! $user->can(UserPermission::ViewAllMemos->value), fn (Builder $query) => $query->where(fn (Builder $query) => $query
                ->where('created_by', $user->id)
                ->orWhereHas('steps', fn (Builder $query) => $query->where('assigned_to', $user->id))))
            ->when($pending, fn (Builder $query) => $query->whereHas('currentStep', fn (Builder $query) => $query->where('assigned_to', $user->id)->where('decision', 'pending')))
            ->latest('id')
            ->tap(fn (Builder $query) => $this->sorting->apply($query, ['period_from', 'period_to', 'submitted_at']))
            ->paginate($this->pagination->perPage)->withQueryString();
    }

    public function pendingCountFor(User $user): int
    {
        return AftCashCheckReport::query()->whereHas('currentStep', fn (Builder $query) => $query
            ->where('assigned_to', $user->id)->where('decision', 'pending'))->count();
    }

    public function save(?AftCashCheckReport $report, array $attributes): AftCashCheckReport
    {
        $report ??= new AftCashCheckReport;
        $report->fill($attributes)->save();

        return $report;
    }

    public function findForUpdate(int $id): AftCashCheckReport
    {
        return AftCashCheckReport::query()->lockForUpdate()->findOrFail($id);
    }

    public function stationsForUpdate(array $ids): Collection
    {
        return Station::query()->with(['metroLine', 'lineSection'])->whereKey($ids)->lockForUpdate()->get()->keyBy('id');
    }

    public function linesForUpdate(array $ids): Collection
    {
        return Line::query()->whereKey($ids)->lockForUpdate()->get()->keyBy('id');
    }

    public function operatorSuggestions(string $term): Collection
    {
        $pattern = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
        $users = User::query()->select(['employee_number', 'name as operator_name'])
            ->selectRaw("'DMRC' as employer")
            ->whereRaw("employee_number LIKE ? ESCAPE '!'", [$pattern])->toBase();
        $staff = OutsourcedStaff::query()->join('contractors', 'contractors.id', '=', 'outsourced_staff.contractor_id')
            ->select(['outsourced_staff.employee_id as employee_number', 'outsourced_staff.name as operator_name', 'contractors.name as employer'])
            ->whereRaw("outsourced_staff.employee_id LIKE ? ESCAPE '!'", [$pattern])->toBase();

        return DB::query()->fromSub($users->union($staff), 'operators')
            ->orderBy('employee_number')->orderBy('employer')->orderBy('operator_name')->limit(20)->get();
    }
}
