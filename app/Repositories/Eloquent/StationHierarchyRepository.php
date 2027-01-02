<?php

namespace App\Repositories\Eloquent;

use App\Contracts\Repositories\StationHierarchyRepositoryInterface;
use App\Enums\MemoStatus;
use App\Enums\UserRole;
use App\Models\AftCashCheckReportStep;
use App\Models\ReportingRelationship;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

final class StationHierarchyRepository implements StationHierarchyRepositoryInterface
{
    public function enabledUsersForRole(UserRole $role): Collection
    {
        return User::query()
            ->role($role->value)
            ->where('is_enabled', true)
            ->orderBy('name')
            ->get(['id', 'name', 'employee_number']);
    }

    public function reportingRelationships(): Collection
    {
        return ReportingRelationship::query()
            ->with('supervisor:id,name,employee_number')
            ->get()
            ->keyBy('subordinate_id');
    }

    public function findEnabledUser(int $userId): ?User
    {
        return User::query()->with('roles')->whereKey($userId)->where('is_enabled', true)->first();
    }

    public function updateReportingRelationship(User $subordinate, User $supervisor): void
    {
        ReportingRelationship::query()->updateOrCreate(
            ['subordinate_id' => $subordinate->id],
            ['supervisor_id' => $supervisor->id],
        );
    }

    public function userHasPendingApproval(User $user): bool
    {
        return $this->firstUserWithPendingApproval([$user->id]) !== null;
    }

    public function firstUserWithPendingApproval(array $userIds): ?User
    {
        return User::query()->whereIntegerInRaw('id', $userIds)
            ->where(function (Builder $query): void {
                $query->whereHas('assignedMemoApprovals', fn (Builder $approvals) => $approvals->where('decision', 'pending')
                    ->whereHas('memo', fn (Builder $memo) => $memo->whereIn('status', ['submitted', 'under_review'])))
                    ->orWhereHas('assignedWorkflowSteps', fn (Builder $steps) => $steps->where('decision', 'pending')
                        ->whereHas('memo', fn (Builder $memo) => $memo->whereColumn('memo_workflow_steps.id', 'service_deficiency_memos.current_workflow_step_id')))
                    ->orWhereIn('id', AftCashCheckReportStep::query()->select('assigned_to')->where('decision', 'pending')
                        ->whereHas('report', fn (Builder $report) => $report->whereIn('status', ['submitted', 'under_review'])))
                    ->orWhereHas('assignedMemosAsCmcStaff', fn (Builder $memos) => $memos->whereNotIn('status', [MemoStatus::Closed->value, MemoStatus::Cancelled->value]));
            })
            ->orderBy('id')
            ->first(['id', 'name']);
    }
}
