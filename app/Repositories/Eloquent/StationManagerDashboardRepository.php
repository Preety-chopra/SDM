<?php

namespace App\Repositories\Eloquent;

use App\Contracts\Repositories\StationManagerDashboardRepositoryInterface;
use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\StationManagerDashboardStatus;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;

final class StationManagerDashboardRepository implements StationManagerDashboardRepositoryInterface
{
    public function stationTypeCounts(User $manager, CarbonInterface $from, CarbonInterface $to, ?SdmType $serviceType, ?StationManagerDashboardStatus $status, ?string $serialNumber = null): Collection
    {
        return $this->filteredQuery($manager, $from, $to, $serviceType, $status)
            ->when(filled($serialNumber), fn (Builder $query) => $query->whereLike('serial_number', '%'.$serialNumber.'%'))
            ->selectRaw('station_id, service_type, count(*) as aggregate')
            ->groupBy('station_id', 'service_type')->toBase()->get();
    }

    public function summary(User $manager, CarbonInterface $from, CarbonInterface $to, ?SdmType $serviceType, ?StationManagerDashboardStatus $status): array
    {
        $query = $this->filteredQuery($manager, $from, $to, $serviceType, $status);

        return [
            'total' => (clone $query)->count(),
            'generated' => $this->applyStatus($this->memoQuery($from, $to, $serviceType), $manager, $status)
                ->where('created_by', $manager->id)
                ->count(),
            'pending' => (clone $query)->where(fn (Builder $query) => $this->whereManagerDecision($query, $manager, ['pending']))->count(),
            'forwarded' => (clone $query)->where(fn (Builder $query) => $this->whereForwardedByManager($query, $manager))->count(),
            'cancelled' => (clone $query)->where(fn (Builder $query) => $this->whereManagerDecision($query, $manager, ['cancelled', 'rejected']))->count(),
        ];
    }

    public function stationCounts(User $manager, CarbonInterface $from, CarbonInterface $to, ?SdmType $serviceType, ?StationManagerDashboardStatus $status): Collection
    {
        return $this->filteredQuery($manager, $from, $to, $serviceType, $status)
            ->selectRaw("station_id, COALESCE(NULLIF(station_name, ''), 'Station not recorded') as station_name, count(*) as aggregate")
            ->groupBy('station_id', 'station_name')
            ->orderByDesc('aggregate')
            ->orderBy('station_name')
            ->toBase()
            ->get();
    }

    public function serviceCounts(User $manager, CarbonInterface $from, CarbonInterface $to, ?SdmType $serviceType, ?StationManagerDashboardStatus $status): Collection
    {
        return $this->filteredQuery($manager, $from, $to, $serviceType, $status)
            ->selectRaw('service_type, count(*) as aggregate')
            ->groupBy('service_type')
            ->toBase()
            ->get();
    }

    public function monthlyTrend(User $manager, CarbonInterface $from, CarbonInterface $to, ?SdmType $serviceType, ?StationManagerDashboardStatus $status): Collection
    {
        $periodExpression = ServiceDeficiencyMemo::query()->getConnection()->getDriverName() === 'sqlite'
            ? "strftime('%Y-%m', submitted_at)"
            : "DATE_FORMAT(submitted_at, '%Y-%m')";

        return $this->filteredQuery($manager, $from, $to, $serviceType, $status)
            ->where(fn (Builder $query) => $this->whereForwardedByManager($query, $manager))
            ->selectRaw("{$periodExpression} as period, service_type, count(*) as aggregate")
            ->groupBy('period', 'service_type')
            ->orderBy('period')
            ->toBase()
            ->get();
    }

    public function recentMemos(User $manager, CarbonInterface $from, CarbonInterface $to, ?SdmType $serviceType, ?StationManagerDashboardStatus $status, ?string $serialNumber = null): Collection
    {
        return $this->filteredQuery($manager, $from, $to, $serviceType, $status)
            ->when(filled($serialNumber), fn (Builder $query) => $query->whereLike('serial_number', '%'.$serialNumber.'%'))
            ->select(['id', 'serial_number', 'service_type', 'is_urgent', 'line_manager_opened_at', 'station_name', 'line_code', 'status', 'submitted_at', 'created_at'])
            ->latest('submitted_at')
            ->latest('id')
            ->get();
    }

    private function filteredQuery(User $manager, CarbonInterface $from, CarbonInterface $to, ?SdmType $serviceType, ?StationManagerDashboardStatus $status): Builder
    {
        return $this->applyStatus(
            $this->memoQuery($from, $to, $serviceType)->assignedToStationManager($manager),
            $manager,
            $status,
        );
    }

    private function memoQuery(CarbonInterface $from, CarbonInterface $to, ?SdmType $serviceType): Builder
    {
        return ServiceDeficiencyMemo::query()
            ->whereBetween('submitted_at', [$from, $to])
            ->when($serviceType, fn (Builder $query) => $query->where('service_type', $serviceType->value));
    }

    private function applyStatus(Builder $query, User $manager, ?StationManagerDashboardStatus $status): Builder
    {
        return match ($status) {
            null => $query,
            StationManagerDashboardStatus::GeneratedByMe => $query->where('created_by', $manager->id),
            StationManagerDashboardStatus::SubmittedBySc => $query->where(fn (Builder $query) => $query
                ->where('created_by_station_controller', true)
                ->orWhere(fn (Builder $query) => $query->whereNull('created_by_station_controller')
                    ->whereHas('creator.roles', fn (Builder $roles) => $roles->whereIn('name', [UserRole::Station->value, 'station_controller'])))),
            StationManagerDashboardStatus::PendingAtCurrentUser => $query->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->where('workflow_version', '>=', 2)
                    ->whereHas('currentWorkflowStep', fn (Builder $step) => $step
                        ->where('stage', WorkflowStepType::StationManager->value)
                        ->where('assigned_to', $manager->id)->where('decision', 'pending')))
                ->orWhere(fn (Builder $query) => $query->where('workflow_version', '<', 2)
                    ->whereIn('status', [MemoStatus::Submitted->value, MemoStatus::UnderReview->value])
                    ->where('current_stage', WorkflowStage::StationManager->value)
                    ->whereHas('stationManagerApproval', fn (Builder $approval) => $approval
                        ->where('assigned_to', $manager->id)->where('decision', 'pending')))),
            StationManagerDashboardStatus::ForwardedToAm => $query->where(fn (Builder $query) => $this->whereForwardedByManager($query, $manager)),
            StationManagerDashboardStatus::CancelledByAm => $query
                ->where('status', MemoStatus::Cancelled->value)
                ->where(fn (Builder $query) => $this->whereLineDecision($query, $manager, 'cancelled', 'rejected')),
            StationManagerDashboardStatus::ProcessedByAm => $query
                ->where(fn (Builder $query) => $this->whereLineDecision($query, $manager, 'forwarded', 'approved')),
            StationManagerDashboardStatus::ReturnedByAm => $query
                ->where(fn (Builder $query) => $this->whereLineDecision($query, $manager, 'returned')),
        };
    }

    private function whereForwardedByManager(Builder $query, User $manager): void
    {
        $query->where(fn (Builder $query) => $query->where('workflow_version', '>=', 2)
            ->whereHas('workflowSteps', fn (Builder $step) => $step
                ->where('stage', WorkflowStepType::StationManager->value)
                ->where('acted_by', $manager->id)->whereIn('decision', ['forwarded', 'approved'])))
            ->orWhere(fn (Builder $query) => $query->where('workflow_version', '<', 2)
                ->where(fn (Builder $query) => $query
                    ->whereHas('stationManagerApproval', fn (Builder $approval) => $approval
                        ->where('acted_by', $manager->id)->whereIn('decision', ['forwarded', 'approved']))
                    ->orWhereHas('legacyWorkflowReturns', fn (Builder $audit) => $audit
                        ->where('after_values->stage', WorkflowStage::LineManager->value)
                        ->where('after_values->returned_to', $manager->id))));
    }

    private function whereLineDecision(Builder $query, User $manager, string $decision, ?string $legacyDecision = null): void
    {
        $query->where(fn (Builder $query) => $query->where('workflow_version', '>=', 2)
            ->whereHas('workflowSteps', fn (Builder $step) => $step
                ->where('stage', WorkflowStepType::LineReview->value)->where('decision', $decision)
                // Attribute the AM action to the SM who actually sent that handoff.
                ->whereExists(fn (QueryBuilder $handoff) => $handoff
                    ->select('sm_handoff.id')->from('memo_workflow_steps as sm_handoff')
                    ->where('sm_handoff.acted_by', $manager->id)
                    ->where('sm_handoff.id', fn (QueryBuilder $latest) => $latest
                        ->select('previous_sm.id')->from('memo_workflow_steps as previous_sm')
                        ->whereColumn('previous_sm.memo_id', 'memo_workflow_steps.memo_id')
                        ->whereColumn('previous_sm.sequence', '<', 'memo_workflow_steps.sequence')
                        ->where('previous_sm.stage', WorkflowStepType::StationManager->value)
                        ->whereIn('previous_sm.decision', ['forwarded', 'approved'])
                        ->orderByDesc('previous_sm.sequence')->limit(1)))))
            ->orWhere(function (Builder $query) use ($manager, $legacyDecision): void {
                $query->where('workflow_version', '<', 2);
                if ($legacyDecision === null) {
                    $query->whereHas('legacyWorkflowReturns', fn (Builder $audit) => $audit
                        ->where('after_values->stage', WorkflowStage::LineManager->value)
                        ->where('after_values->returned_to', $manager->id));
                } else {
                    $query->whereHas('stationManagerApproval', fn (Builder $approval) => $approval
                        ->where('acted_by', $manager->id)->whereIn('decision', ['forwarded', 'approved']))
                        ->whereHas('lineManagerApproval', fn (Builder $approval) => $approval->where('decision', $legacyDecision));
                }
            });
    }

    /** @param list<string> $decisions */
    private function whereManagerDecision(Builder $query, User $manager, array $decisions): void
    {
        $query->whereHas('workflowSteps', fn (Builder $query) => $query
            ->where('stage', WorkflowStepType::StationManager->value)
            ->where('assigned_to', $manager->id)
            ->whereIn('decision', $decisions))
            ->orWhereHas('approvals', fn (Builder $query) => $query
                ->where('role', WorkflowStage::StationManager->value)
                ->where('assigned_to', $manager->id)
                ->whereIn('decision', $decisions));
    }
}
