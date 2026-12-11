<?php

namespace App\Repositories\Eloquent;

use App\Contracts\Repositories\CmcSdmMovementLogRepositoryInterface;
use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\LazyCollection;

final class CmcSdmMovementLogRepository implements CmcSdmMovementLogRepositoryInterface
{
    public function memosFor(User $user, ?SdmType $serviceType, ?MemoStatus $status, ?string $serialNumber): LazyCollection
    {
        return ServiceDeficiencyMemo::query()
            ->select(['id', 'serial_number', 'submitted_at', 'workflow_version'])
            ->where('status', '!=', MemoStatus::Draft->value)
            ->where(fn (Builder $query) => $query
                ->whereHas('workflowSteps', fn (Builder $steps) => $steps->where('assigned_to', $user->id))
                ->orWhereHas('approvals', fn (Builder $steps) => $steps->where('assigned_to', $user->id))
                ->orWhereHas('auditLogs', fn (Builder $audits) => $audits
                    ->whereIn('event', ['memo.cmc_staff.reassigned', 'memo.cmc_team_lead.reassigned'])
                    ->where(fn (Builder $query) => $query
                        ->where('before_values->cmc_staff_id', $user->id)
                        ->orWhere('before_values->cmc_team_lead_id', $user->id)
                        ->orWhere('actor_id', $user->id))))
            ->when($serviceType, fn (Builder $query) => $query->where('service_type', $serviceType->value))
            ->when($status, fn (Builder $query) => $query->where('status', $status->value))
            ->when(filled($serialNumber), fn (Builder $query) => $query->where('serial_number', $serialNumber))
            ->with([
                'workflowSteps:id,memo_id,round,sequence,stage,assigned_to,assigned_name,assigned_employee_number,decision,acted_by,acted_at',
                'approvals:id,memo_id,sequence,role,assigned_to,assigned_name,assigned_employee_number,decision,acted_by,acted_at',
                'auditLogs' => fn ($query) => $query->whereIn('event', ['memo.cmc_staff.reassigned', 'memo.cmc_team_lead.reassigned'])->reorder('id'),
            ])->lazyById(200);
    }

    public function recipients(array $ids): Collection
    {
        return User::query()->whereIn('id', $ids)->get(['id', 'name', 'employee_number'])->keyBy('id');
    }
}
