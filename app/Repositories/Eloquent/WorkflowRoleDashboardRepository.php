<?php

namespace App\Repositories\Eloquent;

use App\Contracts\Repositories\WorkflowRoleDashboardRepositoryInterface;
use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Models\Line;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;

final class WorkflowRoleDashboardRepository implements WorkflowRoleDashboardRepositoryInterface
{
    public function overviewStationTypeCounts(User $user, CarbonInterface $from, CarbonInterface $to, ?SdmType $serviceType, ?MemoStatus $status, ?string $serialNumber = null): Collection
    {
        return ServiceDeficiencyMemo::query()
            ->whereBetween('submitted_at', [$from, $to])
            ->where(fn (Builder $query) => $query->where('status', '!=', MemoStatus::Draft->value)->orWhere('created_by', $user->id))
            ->when($serviceType, fn (Builder $query) => $query->where('service_type', $serviceType->value))
            ->when($status, fn (Builder $query) => $query->where('status', $status->value))
            ->when(filled($serialNumber), fn (Builder $query) => $query->whereLike('serial_number', '%'.$serialNumber.'%'))
            ->selectRaw('station_id, service_type, count(*) as aggregate')
            ->groupBy('station_id', 'service_type')->toBase()->get();
    }

    public function activeLinesWithStations(): Collection
    {
        return Line::query()->where('is_active', true)
            ->with(['stations' => fn (HasMany $query) => $query
                ->select(['id', 'line_id', 'code', 'name', 'sequence_no'])
                ->orderByRaw('sequence_no IS NULL')->orderBy('sequence_no')->orderBy('name')->orderBy('id')])
            ->get(['id', 'code', 'name'])
            ->sortBy('code', SORT_NATURAL)->values();
    }

    public function stationTypeCounts(User $user, UserRole $role, CarbonInterface $from, CarbonInterface $to, ?SdmType $serviceType, ?MemoStatus $status, ?string $serialNumber = null): Collection
    {
        return $this->filteredQuery($user, $role, $from, $to, $serviceType, $status)
            ->when(filled($serialNumber), fn (Builder $query) => $query->whereLike('serial_number', '%'.$serialNumber.'%'))
            ->selectRaw('station_id, service_type, count(*) as aggregate')
            ->groupBy('station_id', 'service_type')->toBase()->get();
    }

    public function summary(User $user, UserRole $role, CarbonInterface $from, CarbonInterface $to, ?SdmType $serviceType, ?MemoStatus $status): array
    {
        $query = $this->filteredQuery($user, $role, $from, $to, $serviceType, $status);

        return [
            'total' => (clone $query)->count(),
            'pending' => (clone $query)->where(fn (Builder $query) => $this->whereDecision($query, $user, $role, ['pending']))->count(),
            'completed' => (clone $query)->where(fn (Builder $query) => $this->whereDecision($query, $user, $role, ['forwarded', 'approved']))->count(),
            'exceptions' => (clone $query)->where(fn (Builder $query) => $this->whereDecision($query, $user, $role, ['returned', 'cancelled', 'rejected']))->count(),
        ];
    }

    public function serviceCounts(User $user, UserRole $role, CarbonInterface $from, CarbonInterface $to, ?SdmType $serviceType, ?MemoStatus $status): Collection
    {
        return $this->filteredQuery($user, $role, $from, $to, $serviceType, $status)
            ->selectRaw('service_type, count(*) as aggregate')
            ->groupBy('service_type')
            ->toBase()
            ->get();
    }

    public function statusCounts(User $user, UserRole $role, CarbonInterface $from, CarbonInterface $to, ?SdmType $serviceType, ?MemoStatus $status): Collection
    {
        return $this->filteredQuery($user, $role, $from, $to, $serviceType, $status)
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->orderByDesc('aggregate')
            ->toBase()
            ->get();
    }

    public function monthlyTrend(User $user, UserRole $role, CarbonInterface $from, CarbonInterface $to, ?SdmType $serviceType, ?MemoStatus $status): Collection
    {
        $periodExpression = ServiceDeficiencyMemo::query()->getConnection()->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m', submitted_at)"
            : "DATE_FORMAT(submitted_at, '%Y-%m')";

        return $this->filteredQuery($user, $role, $from, $to, $serviceType, $status)
            ->selectRaw("{$periodExpression} as period, service_type, count(*) as aggregate")
            ->groupBy('period', 'service_type')
            ->orderBy('period')
            ->toBase()
            ->get();
    }

    public function recentMemos(User $user, UserRole $role, CarbonInterface $from, CarbonInterface $to, ?SdmType $serviceType, ?MemoStatus $status, int $limit = 10, ?string $serialNumber = null, array $assessmentFilters = []): Collection
    {
        $query = $this->filteredQuery($user, $role, $from, $to, $serviceType, $status)
            ->when(filled($serialNumber), fn (Builder $query) => $query->whereLike('serial_number', '%'.$serialNumber.'%'))
            ->select(['id', 'service_type', 'station_name', 'line_code', 'status', 'submitted_at', 'created_at']);

        if (in_array($role, UserRole::cmcRoles(), true)) {
            AssessmentColumnQuery::apply($query, $assessmentFilters);
            CmcSdmTableQuery::forLiveMemos($query->addSelect(['serial_number', 'line_name', 'incident_date', 'incident_time', 'contractor_id', 'contractor_name', 'staff_name', 'employee_number']));
        }
        if (in_array($role, UserRole::cmcReviewers(), true)) {
            CmcSdmTableQuery::withStaffProposal($query);
        }

        return $query
            ->latest('submitted_at')
            ->latest('id')
            ->limit($limit)
            ->get();
    }

    public function assessmentFilterOptions(User $user, UserRole $role, CarbonInterface $from, CarbonInterface $to, ?SdmType $serviceType, ?MemoStatus $status, ?string $serialNumber = null): array
    {
        return AssessmentColumnQuery::options($this->filteredQuery($user, $role, $from, $to, $serviceType, $status)
            ->when(filled($serialNumber), fn (Builder $query) => $query->whereLike('serial_number', '%'.$serialNumber.'%')));
    }

    private function filteredQuery(User $user, UserRole $role, CarbonInterface $from, CarbonInterface $to, ?SdmType $serviceType, ?MemoStatus $status): Builder
    {
        return ServiceDeficiencyMemo::query()
            ->whereBetween('submitted_at', [$from, $to])
            ->where(fn (Builder $query) => $this->whereAssigned($query, $user, $role))
            ->when($serviceType, fn (Builder $query) => $query->where('service_type', $serviceType->value))
            ->when($status, fn (Builder $query) => $query->where('status', $status->value));
    }

    private function whereAssigned(Builder $query, User $user, UserRole $role): void
    {
        if ($role === UserRole::CmcStaff) {
            $query->where('cmc_staff_id', $user->id)
                ->orWhereHas('workflowSteps', fn (Builder $query) => $query
                    ->where('stage', WorkflowStepType::CmcAssessment->value)
                    ->where('assigned_to', $user->id));

            return;
        }

        $query->whereHas('workflowSteps', fn (Builder $query) => $query
            ->whereIn('stage', $this->workflowStages($role))
            ->where('assigned_to', $user->id));

        if ($legacyStage = $this->legacyStage($role)) {
            $query->orWhereHas('approvals', fn (Builder $query) => $query
                ->where('role', $legacyStage->value)
                ->where('assigned_to', $user->id));
        }
    }

    /** @param list<string> $decisions */
    private function whereDecision(Builder $query, User $user, UserRole $role, array $decisions): void
    {
        $query->whereHas('workflowSteps', fn (Builder $query) => $query
            ->whereIn('stage', $this->workflowStages($role))
            ->where('assigned_to', $user->id)
            ->whereIn('decision', $decisions));

        if ($legacyStage = $this->legacyStage($role)) {
            $query->orWhereHas('approvals', fn (Builder $query) => $query
                ->where('role', $legacyStage->value)
                ->where('assigned_to', $user->id)
                ->whereIn('decision', $decisions));
        }
    }

    /** @return list<string> */
    private function workflowStages(UserRole $role): array
    {
        return match ($role) {
            UserRole::ManagerOperations => [WorkflowStepType::AmCmcToScrutiny->value, WorkflowStepType::AmCmcToDgm->value],
            UserRole::CmcTeamLead => [WorkflowStepType::CmcAssignment->value],
            UserRole::CmcStaff => [WorkflowStepType::CmcAssessment->value],
            UserRole::DeputyGeneralManager => [WorkflowStepType::DgmCmcToReview->value, WorkflowStepType::DgmApproval->value],
            UserRole::DgmAft => [WorkflowStepType::DgmAftReview->value],
            default => [],
        };
    }

    private function legacyStage(UserRole $role): ?WorkflowStage
    {
        return match ($role) {
            UserRole::ManagerOperations => WorkflowStage::OperationsManager,
            UserRole::DeputyGeneralManager => WorkflowStage::DeputyGeneralManager,
            default => null,
        };
    }
}
