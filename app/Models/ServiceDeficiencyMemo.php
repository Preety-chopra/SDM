<?php

namespace App\Models;

use App\Enums\DeficiencyType;
use App\Enums\MemoCancellationType;
use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Support\DeficiencyCatalog;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;

#[Fillable(['service_type', 'serial_number', 'is_urgent', 'station_id', 'station_name', 'line_name', 'line_code', 'contractor_id', 'service_contract_id', 'cmc_staff_id', 'contractor_name', 'staff_name', 'employee_number', 'incident_date', 'incident_time', 'station_record_brief_remarks', 'sm_remarks', 'status', 'cancellation_type', 'workflow_version', 'current_stage', 'current_workflow_step_id', 'created_by', 'created_by_station_controller', 'updated_by', 'submitted_at'])]
class ServiceDeficiencyMemo extends Model
{
    use HasFactory, SoftDeletes;

    public const STATION_MANAGER_CANCELLATION_REQUEST_REMARK = 'Cancellation requested by Station Manager.';

    protected $attributes = ['status' => MemoStatus::Draft->value, 'workflow_version' => 1, 'is_urgent' => false];

    public function station(): BelongsTo
    {
        return $this->belongsTo(Station::class);
    }

    public function contractor(): BelongsTo
    {
        return $this->belongsTo(Contractor::class);
    }

    public function serviceContract(): BelongsTo
    {
        return $this->belongsTo(ServiceContract::class);
    }

    public function cmcStaff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cmc_staff_id');
    }

    public function currentWorkflowStep(): BelongsTo
    {
        return $this->belongsTo(MemoWorkflowStep::class, 'current_workflow_step_id');
    }

    public function latestCompletedCmcStaffStep(): HasOne
    {
        return $this->hasOne(MemoWorkflowStep::class, 'memo_id')
            ->ofMany(['sequence' => 'max'], fn (Builder $query) => $query
                ->where('stage', WorkflowStepType::CmcAssessment->value)
                ->where('role', UserRole::CmcStaff->value)
                ->where('decision', 'forwarded')
                ->whereNotNull('assigned_to'));
    }

    public function isAftInspection(): bool
    {
        return $this->relationLoaded('workflowSteps')
            ? $this->workflowSteps->contains('stage', WorkflowStepType::DgmAftReview)
            : $this->workflowSteps()->where('stage', WorkflowStepType::DgmAftReview->value)->exists();
    }

    public function isCmcStaffInitiated(): bool
    {
        if (array_key_exists('cmc_staff_initiated', $this->getAttributes())) {
            return (bool) $this->getAttribute('cmc_staff_initiated');
        }

        return $this->relationLoaded('workflowSteps')
            ? $this->workflowSteps->contains(fn (MemoWorkflowStep $step): bool => ($step->metadata['initiated_by_cmc_staff'] ?? false) === true)
            : $this->workflowSteps()->where('metadata->initiated_by_cmc_staff', true)->exists();
    }

    public function stationManagerWorkflowStep(): HasOne
    {
        return $this->hasOne(MemoWorkflowStep::class, 'memo_id')
            ->ofMany(['sequence' => 'max'], fn (Builder $query) => $query->where('stage', WorkflowStepType::StationManager->value));
    }

    public function scopeAssignedToStationManager(Builder $query, User $manager): Builder
    {
        return $query->where('status', '!=', MemoStatus::Draft->value)
            ->where(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->where('workflow_version', '<', 2)
                    ->whereHas('stationManagerApproval', fn (Builder $approval) => $approval->where('assigned_to', $manager->id)))
                ->orWhere(fn (Builder $query) => $query->where('workflow_version', '>=', 2)
                    ->whereHas('stationManagerWorkflowStep', fn (Builder $step) => $step->where('assigned_to', $manager->id))));
    }

    public function workflowSteps(): HasMany
    {
        return $this->hasMany(MemoWorkflowStep::class, 'memo_id')->orderBy('sequence');
    }

    public function assessments(): HasMany
    {
        return $this->hasMany(MemoAssessment::class, 'memo_id')->orderBy('version');
    }

    public function latestAssessment(): HasOne
    {
        return $this->hasOne(MemoAssessment::class, 'memo_id')->latestOfMany('version');
    }

    public function latestApprovedAssessment(): HasOne
    {
        return $this->hasOne(MemoAssessment::class, 'memo_id')
            ->ofMany(['version' => 'max'], fn (Builder $query) => $query->where('status', 'approved'));
    }

    public function staffAcknowledgement(): HasOne
    {
        return $this->hasOne(MemoStaffAcknowledgement::class, 'memo_id');
    }

    public function penaltyLetters(): HasMany
    {
        return $this->hasMany(MemoPenaltyLetter::class, 'memo_id')->orderBy('revision');
    }

    public function currentPenaltyLetter(): HasOne
    {
        return $this->hasOne(MemoPenaltyLetter::class, 'memo_id')->where('is_current', true)->latestOfMany();
    }

    public function objections(): HasMany
    {
        return $this->hasMany(MemoObjection::class, 'memo_id');
    }

    public function deduction(): HasOne
    {
        return $this->hasOne(MemoDeduction::class, 'memo_id');
    }

    public function auditLogs(): MorphMany
    {
        return $this->morphMany(AuditLog::class, 'auditable')->latest('id');
    }

    public function legacyWorkflowReturns(): MorphMany
    {
        return $this->auditLogs()->where('event', 'memo.workflow.return')->reorder('id');
    }

    public function handovers(): MorphMany
    {
        return $this->auditLogs()->whereIn('event', [
            'memo.station_manager.handed_over',
            'memo.line_manager.handed_over',
        ])->reorder('id');
    }

    public function latestHandoverOpening(): MorphOne
    {
        return $this->morphOne(AuditLog::class, 'auditable')
            ->ofMany(['id' => 'max'], fn (Builder $query) => $query->where('event', 'memo.handover.opened'));
    }

    public function unreadHandoverFor(User $user): ?AuditLog
    {
        $isStationManager = $user->hasRole(UserRole::StationManager);
        $assignment = $this->workflow_version >= 2 ? $this->currentWorkflowStep
            : ($isStationManager ? $this->stationManagerApproval : $this->lineManagerApproval);
        $stage = $isStationManager ? WorkflowStepType::StationManager : WorkflowStepType::LineReview;
        $legacyStage = $isStationManager ? WorkflowStage::StationManager : WorkflowStage::LineManager;

        if ($assignment?->assigned_to !== $user->id || $assignment->decision !== 'pending'
            || $assignment->assignment_source !== 'handover'
            || ($this->workflow_version >= 2 ? $assignment->stage !== $stage : $this->current_stage !== $legacyStage)
            || in_array($this->status, [MemoStatus::Draft, MemoStatus::Closed, MemoStatus::Cancelled], true)) {
            return null;
        }

        $handover = $this->handovers->last();
        $prefix = $isStationManager ? 'station_manager' : 'line_manager';

        return $handover?->event === 'memo.'.$prefix.'.handed_over'
            && ($handover->after_values[$prefix.'_id'] ?? null) === $user->id
            && ($this->latestHandoverOpening?->after_values['handover_id'] ?? null) !== $handover->id
                ? $handover : null;
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function wasCreatedByStationController(): bool
    {
        return $this->created_by_station_controller ?? ($this->creator?->isStationController() ?? false);
    }

    public function deficiencies(): HasMany
    {
        return $this->hasMany(MemoDeficiency::class, 'memo_id');
    }

    public function hasLegacyTomDeficiency(): bool
    {
        return $this->service_type === SdmType::Ticketing
            && $this->deficiencies->contains('type', DeficiencyType::PersonalCashOrMalpractice);
    }

    /** @return Collection<string, string> */
    public function deficiencyLabels(): Collection
    {
        $labels = array_column(DeficiencyCatalog::for($this->service_type), 'label', 'value');

        return $this->deficiencies->mapWithKeys(fn (MemoDeficiency $deficiency): array => [
            $deficiency->type->value => $labels[$deficiency->type->value] ?? $deficiency->type->label(),
        ]);
    }

    public function discrepancyDescription(): string
    {
        $cash = $this->cashCheck;

        return $this->deficiencyLabels()->values()->concat($this->deficiencies->pluck('remarks'))
            ->push($cash?->amount !== null ? "Rs. {$cash->amount} {$cash->amount_type}" : null, $cash?->remarks, $this->station_record_brief_remarks, $this->sm_remarks)
            ->filter(fn ($value) => filled($value))->unique()->implode("\n");
    }

    public function publicComplaint(): HasOne
    {
        return $this->hasOne(MemoPublicComplaint::class, 'memo_id');
    }

    public function cashCheck(): HasOne
    {
        return $this->hasOne(MemoCashCheck::class, 'memo_id');
    }

    public function attachments(): HasMany
    {
        return $this->hasMany(MemoAttachment::class, 'memo_id');
    }

    public function approvals(): HasMany
    {
        return $this->hasMany(MemoApproval::class, 'memo_id')
            ->whereIn('role', array_column(WorkflowStage::cases(), 'value'))
            ->orderBy('sequence');
    }

    public function stationManagerApproval(): HasOne
    {
        return $this->hasOne(MemoApproval::class, 'memo_id')
            ->where('role', WorkflowStage::StationManager->value)
            ->oldestOfMany();
    }

    public function lineManagerApproval(): HasOne
    {
        return $this->hasOne(MemoApproval::class, 'memo_id')
            ->where('role', WorkflowStage::LineManager->value);
    }

    public function lineReviewWorkflowStep(): HasOne
    {
        return $this->hasOne(MemoWorkflowStep::class, 'memo_id')
            ->ofMany(['sequence' => 'max'], fn (Builder $query) => $query->where('stage', WorkflowStepType::LineReview->value));
    }

    public function cancellationApproval(): HasOne
    {
        return $this->hasOne(MemoApproval::class, 'memo_id')
            ->where('decision', 'rejected')
            ->latestOfMany('acted_at');
    }

    public function cancellationWorkflowStep(): HasOne
    {
        return $this->hasOne(MemoWorkflowStep::class, 'memo_id')
            ->where('decision', 'cancelled')
            ->latestOfMany('acted_at');
    }

    public function latestRevertedWorkflowStep(): HasOne
    {
        return $this->hasOne(MemoWorkflowStep::class, 'memo_id')
            ->ofMany(['sequence' => 'max'], fn (Builder $query) => $query->where('decision', 'returned'));
    }

    public function latestWorkflowHandoffStep(): HasOne
    {
        return $this->hasOne(MemoWorkflowStep::class, 'memo_id')
            ->ofMany(['sequence' => 'max'], fn (Builder $query) => $query->whereIn('decision', ['forwarded', 'approved']));
    }

    public function latestLineReturnAudit(): MorphOne
    {
        return $this->morphOne(AuditLog::class, 'auditable')
            ->ofMany(['id' => 'max'], fn (Builder $query) => $query->where('event', 'memo.workflow.return'));
    }

    public function latestStationManagerHandoff(): MorphOne
    {
        return $this->morphOne(AuditLog::class, 'auditable')
            ->ofMany(['id' => 'max'], fn (Builder $query) => $query
                ->whereIn('event', ['memo.workflow.forward', 'memo.workflow.request_cancellation'])
                ->whereIn('after_values->stage', [WorkflowStage::StationManager->value, WorkflowStepType::StationManager->value]));
    }

    public function hasPendingStationManagerCancellationRequest(): bool
    {
        $isPendingLineReview = $this->workflow_version >= 2
            ? $this->status === MemoStatus::LineReview && $this->currentWorkflowStep?->decision === 'pending'
            : $this->current_stage === WorkflowStage::LineManager
                && in_array($this->status, [MemoStatus::Submitted, MemoStatus::UnderReview], true);

        if (! $isPendingLineReview) {
            return false;
        }

        $handoffEvent = $this->latestStationManagerHandoff?->event;

        if ($handoffEvent !== null || $this->workflow_version >= 2) {
            return $handoffEvent === 'memo.workflow.request_cancellation';
        }

        // Older approvals recorded the request in the remarks only.
        $remarks = $this->stationManagerApproval?->remarks ?? '';

        return $remarks === self::STATION_MANAGER_CANCELLATION_REQUEST_REMARK
            || str_starts_with($remarks, self::STATION_MANAGER_CANCELLATION_REQUEST_REMARK."\n\n");
    }

    public function currentWorkflowStageLabel(?User $viewer = null): ?string
    {
        return $this->revertedStageLabel($viewer)
            ?? ($this->workflow_version >= 2 ? $this->currentWorkflowStep?->stage : $this->current_stage)?->label();
    }

    public function revertedStageLabel(?User $viewer = null): ?string
    {
        $return = $viewer?->isStationController() ? $this->activeWorkflowReversion() : $this->visibleWorkflowReversion($viewer);
        if ($return === null) {
            return null;
        }

        // Station users can see that their SDM is back at SM, while the revert remarks remain private.
        if ($viewer?->isStationController() && ($return instanceof MemoWorkflowStep
            ? $return->stage !== WorkflowStepType::LineReview
            : ($return->after_values['stage'] ?? null) !== WorkflowStage::LineManager->value)) {
            return null;
        }

        $stage = $this->workflow_version >= 2 ? $this->currentWorkflowStep?->stage : match ($this->current_stage) {
            WorkflowStage::StationManager => WorkflowStepType::StationManager,
            WorkflowStage::LineManager => WorkflowStepType::LineReview,
            default => null,
        };

        if ($viewer?->isStationController() && $stage !== WorkflowStepType::StationManager) {
            return null;
        }
        if ($viewer?->hasAnyRole([UserRole::StationManager->value, UserRole::AssistantManager->value])
            && ! in_array($stage, [WorkflowStepType::StationManager, WorkflowStepType::LineReview], true)) {
            return null;
        }

        return $stage?->revertedLabel();
    }

    public function revertedBy(?User $viewer = null): ?string
    {
        $return = $this->visibleWorkflowReversion($viewer);
        if ($return === null) {
            return null;
        }

        return $return instanceof MemoWorkflowStep
            ? ($return->actor_name ?? 'Unknown user')
            : ($return->actor?->name ?? 'Unknown user');
    }

    public function revertRemarks(?User $viewer = null): ?string
    {
        $return = $this->visibleWorkflowReversion($viewer);

        return $return instanceof MemoWorkflowStep ? $return->remarks : ($return?->after_values['remarks'] ?? null);
    }

    private function visibleWorkflowReversion(?User $viewer): MemoWorkflowStep|AuditLog|null
    {
        $return = $this->activeWorkflowReversion();
        if ($viewer?->isStationController()) {
            return null;
        }
        if ($viewer?->hasRole(UserRole::StationManager->value)) {
            $visible = $return instanceof MemoWorkflowStep
                ? $return->stage === WorkflowStepType::LineReview
                    && $this->currentWorkflowStep?->stage === WorkflowStepType::StationManager
                : ($return?->after_values['stage'] ?? null) === WorkflowStage::LineManager->value;

            return $visible ? $return : null;
        }
        if ($viewer?->hasRole(UserRole::AssistantManager->value)) {
            $visible = $return instanceof MemoWorkflowStep
                ? (in_array($return->stage, [WorkflowStepType::StationManager, WorkflowStepType::LineReview], true)
                    || ($this->currentWorkflowStep?->stage === WorkflowStepType::LineReview
                        && in_array($return->stage, [WorkflowStepType::AmCmcToScrutiny, WorkflowStepType::AmCmcToDgm], true)))
                : (($return?->after_values['stage'] ?? null) === WorkflowStage::LineManager->value
                    || ($return?->after_values['returned_to'] ?? null) === $viewer->id);

            return $visible ? $return : null;
        }

        return $return;
    }

    private function activeWorkflowReversion(): MemoWorkflowStep|AuditLog|null
    {
        if ($this->workflow_version >= 2) {
            if ($this->currentWorkflowStep?->decision !== 'pending'
                || in_array($this->status, [MemoStatus::Draft, MemoStatus::Closed, MemoStatus::Cancelled], true)) {
                return null;
            }
            $returned = $this->latestRevertedWorkflowStep;

            return $returned !== null && ($this->latestWorkflowHandoffStep?->sequence ?? 0) < $returned->sequence
                ? $returned
                : null;
        }

        if (! in_array($this->status, [MemoStatus::Submitted, MemoStatus::UnderReview], true)) {
            return null;
        }
        $return = $this->latestLineReturnAudit;
        $returnedStage = match ($return?->after_values['stage'] ?? null) {
            WorkflowStage::LineManager->value => WorkflowStage::StationManager,
            WorkflowStage::OperationsManager->value => WorkflowStage::LineManager,
            default => null,
        };

        return $returnedStage !== null && $this->current_stage === $returnedStage
            ? $return
            : null;
    }

    public function latestActedApproval(): HasOne
    {
        return $this->hasOne(MemoApproval::class, 'memo_id')
            ->whereNotNull('acted_at')
            ->latestOfMany('acted_at');
    }

    public function latestActedWorkflowStep(): HasOne
    {
        return $this->hasOne(MemoWorkflowStep::class, 'memo_id')
            ->whereNotNull('acted_at')
            ->latestOfMany('acted_at');
    }

    public function statusUpdatedAt(): ?DateTimeInterface
    {
        if ($this->status === MemoStatus::Draft) {
            return $this->updated_at;
        }

        $latestActionAt = $this->workflow_version >= 2
            ? $this->latestActedWorkflowStep?->acted_at
            : $this->latestActedApproval?->acted_at;

        return $latestActionAt ?? $this->submitted_at ?? $this->updated_at;
    }

    public function cancellationLabel(): ?string
    {
        if ($this->status !== MemoStatus::Cancelled) {
            return null;
        }

        $stage = $this->workflow_version >= 2
            ? $this->cancellationWorkflowStep?->stage
            : $this->cancellationApproval?->role;

        return match ($stage) {
            WorkflowStage::StationManager, WorkflowStepType::StationManager => 'Cancelled by SM',
            WorkflowStage::LineManager, WorkflowStepType::LineReview => $this->lineCancellationLabel(),
            default => $stage ? 'Cancelled by '.$stage->label() : 'Cancelled',
        };
    }

    public function lineManagerStatusLabel(): string
    {
        if ($this->workflow_version >= 2) {
            if (in_array($this->status, [MemoStatus::LineReview, MemoStatus::AwaitingStationManager], true)) {
                return $this->status->lineManagerFilterLabel();
            }
        } elseif (in_array($this->status, [MemoStatus::Submitted, MemoStatus::UnderReview], true)) {
            if ($this->current_stage === WorkflowStage::LineManager) {
                return MemoStatus::LineReview->lineManagerFilterLabel();
            }
            if ($this->current_stage === WorkflowStage::StationManager) {
                return MemoStatus::AwaitingStationManager->lineManagerFilterLabel();
            }
        }

        if ($this->status === MemoStatus::Cancelled) {
            $stage = $this->workflow_version >= 2
                ? $this->cancellationWorkflowStep?->stage
                : $this->cancellationApproval?->role;
            if (in_array($stage, [WorkflowStepType::LineReview, WorkflowStage::LineManager], true)) {
                return MemoStatus::Cancelled->lineManagerFilterLabel();
            }
        }

        return MemoStatus::AmCmcReview->lineManagerFilterLabel();
    }

    public function scopeWithLineManagerStatus(Builder $query, MemoStatus $status): Builder
    {
        if ($status === MemoStatus::AmCmcReview) {
            return $query->whereNot(fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query->withLineManagerStatus(MemoStatus::LineReview))
                ->orWhere(fn (Builder $query) => $query->withLineManagerStatus(MemoStatus::AwaitingStationManager))
                ->orWhere(fn (Builder $query) => $query->withLineManagerStatus(MemoStatus::Cancelled)));
        }

        if ($status === MemoStatus::Cancelled) {
            return $query->where('status', MemoStatus::Cancelled->value)
                ->where(fn (Builder $query) => $query
                    ->where(fn (Builder $query) => $query->where('workflow_version', '>=', 2)
                        ->whereHas('cancellationWorkflowStep', fn (Builder $query) => $query->where('stage', WorkflowStepType::LineReview->value)))
                    ->orWhere(fn (Builder $query) => $query->where('workflow_version', '<', 2)
                        ->whereHas('cancellationApproval', fn (Builder $query) => $query->where('role', WorkflowStage::LineManager->value))));
        }

        $legacyStage = $status === MemoStatus::LineReview ? WorkflowStage::LineManager : WorkflowStage::StationManager;

        return $query->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query->where('workflow_version', '>=', 2)->where('status', $status->value))
            ->orWhere(fn (Builder $query) => $query->where('workflow_version', '<', 2)
                ->whereIn('status', [MemoStatus::Submitted->value, MemoStatus::UnderReview->value])
                ->where('current_stage', $legacyStage->value)));
    }

    public function stationManagerStatusLabel(): string
    {
        if ($this->status === MemoStatus::Draft) {
            return 'Draft';
        }

        if ($this->status === MemoStatus::Cancelled) {
            $stage = $this->workflow_version >= 2
                ? $this->cancellationWorkflowStep?->stage
                : $this->cancellationApproval?->role;

            return match ($stage) {
                WorkflowStage::StationManager, WorkflowStepType::StationManager => 'Cancelled by SM',
                WorkflowStage::LineManager, WorkflowStepType::LineReview => $this->lineCancellationLabel(),
                default => $stage ? 'Forwarded' : 'Cancelled',
            };
        }

        $stage = $this->workflow_version >= 2
            ? $this->currentWorkflowStep?->stage
            : $this->current_stage;

        return match ($stage) {
            WorkflowStage::StationManager, WorkflowStepType::StationManager,
            WorkflowStage::LineManager, WorkflowStepType::LineReview => 'With '.$stage->label(),
            default => 'Forwarded By AM/Manager (Line)',
        };
    }

    public function stationManagerListStatusLabel(): string
    {
        if ($this->status === MemoStatus::Draft) {
            return 'Draft';
        }

        if ($this->status === MemoStatus::Cancelled) {
            $stage = $this->workflow_version >= 2
                ? $this->cancellationWorkflowStep?->stage
                : $this->cancellationApproval?->role;

            return match ($stage) {
                WorkflowStage::LineManager, WorkflowStepType::LineReview => $this->lineCancellationLabel(),
                WorkflowStage::StationManager, WorkflowStepType::StationManager => 'Cancelled by SM',
                default => 'Cancelled',
            };
        }

        $stage = $this->workflow_version >= 2
            ? $this->currentWorkflowStep?->stage
            : $this->current_stage;

        if (in_array($stage, [WorkflowStage::StationManager, WorkflowStepType::StationManager], true)) {
            return 'Pending (at SM level)';
        }

        if (in_array($stage, [WorkflowStage::LineManager, WorkflowStepType::LineReview], true)) {
            return $this->hasPendingStationManagerCancellationRequest()
                ? 'Cancellation requested'
                : 'Forwarded to AM';
        }

        return 'Processed by AM';
    }

    public function forwardedToLineManagerLabel(): string
    {
        $lineManager = $this->workflow_version >= 2
            ? $this->lineReviewWorkflowStep
            : $this->lineManagerApproval;
        $name = $lineManager?->assigned_name;
        $employeeNumber = $lineManager?->assigned_employee_number;

        if (filled($name) && filled($employeeNumber)) {
            return "{$name} ({$employeeNumber})";
        }

        return $name ?: ($employeeNumber ?: '—');
    }

    public function stationControllerStatusLabel(): string
    {
        return in_array($this->status, [MemoStatus::Submitted, MemoStatus::AwaitingStationManager], true)
            ? 'Pending'
            : 'Processed by SM';
    }

    private function lineCancellationLabel(): string
    {
        return $this->cancellation_type === MemoCancellationType::AfterCounselling
            ? 'Cancelled after counselling by AM/Line'
            : 'Cancelled by AM/Line';
    }

    protected function casts(): array
    {
        return [
            'service_type' => SdmType::class,
            'status' => MemoStatus::class,
            'cancellation_type' => MemoCancellationType::class,
            'is_urgent' => 'boolean',
            'created_by_station_controller' => 'boolean',
            'current_stage' => WorkflowStage::class,
            'incident_date' => 'date',
            'submitted_at' => 'datetime',
            'station_manager_opened_at' => 'datetime',
            'line_manager_opened_at' => 'datetime',
            'workflow_version' => 'integer',
        ];
    }
}
