<?php

namespace App\Repositories\Eloquent;

use App\Contracts\Repositories\ServiceDeficiencyMemoRepositoryInterface;
use App\Enums\AmCmcMemoCategory;
use App\Enums\AmCmcReceivedSdmTab;
use App\Enums\CmcTeamLeadMemoCategory;
use App\Enums\CmcVerificationSdmTab;
use App\Enums\DeficiencyType;
use App\Enums\MemoStatus;
use App\Enums\StaffAction;
use App\Enums\StationControllerMemoStatus;
use App\Enums\StationManagerMemoStatus;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Models\AuditLog;
use App\Models\MemoApproval;
use App\Models\MemoApprovalAttachment;
use App\Models\MemoAssessment;
use App\Models\MemoAttachment;
use App\Models\MemoObjection;
use App\Models\MemoPenaltyLetter;
use App\Models\MemoWorkflowStep;
use App\Models\RecallLetter;
use App\Models\SdmSerialSequence;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use App\Support\CmcSdmTableRow;
use App\Support\TableDateSorting;
use App\Support\TablePagination;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

final class ServiceDeficiencyMemoRepository implements ServiceDeficiencyMemoRepositoryInterface
{
    public function __construct(private TablePagination $pagination, private TableDateSorting $sorting) {}

    public function unreadCountsFor(User $user): array
    {
        $counts = [];

        foreach (['', 'pending', 'transferred', 'reverted'] as $category) {
            $counts[$category] = $this->scopeToList($this->unreadQuery($user), $user, [], null, $category ?: null, null, null)->count();
        }

        return $counts;
    }

    public function isUnreadFor(ServiceDeficiencyMemo $memo, User $user): bool
    {
        return $this->unreadQuery($user)->whereKey($memo->id)->exists();
    }

    private function unreadQuery(User $user): Builder
    {
        $prefix = $user->hasRole(UserRole::StationManager) ? 'station_manager' : 'line_manager';
        $readEvents = ['memo.inbox.opened', 'memo.'.$prefix.'.opened', 'memo.handover.opened'];

        return $this->pendingActionQuery($user)
            ->whereNotIn('status', [MemoStatus::Draft->value, MemoStatus::Closed->value, MemoStatus::Cancelled->value])
            ->whereNotNull('submitted_at')
            ->where(function (Builder $query) use ($user, $prefix, $readEvents): void {
                $query->where(fn (Builder $query) => $query
                    ->whereNull($prefix.'_opened_at')
                    ->whereDoesntHave('auditLogs', fn (Builder $read) => $read
                        ->where('actor_id', $user->id)->whereIn('event', $readEvents)))
                    ->orWhereHas('auditLogs', fn (Builder $received) => $received
                        ->where(fn (Builder $received) => $received
                            ->where(fn (Builder $handover) => $handover
                                ->whereIn('event', ['memo.'.$prefix.'.handed_over', 'memo.'.$prefix.'.reassigned'])
                                ->where('after_values->'.$prefix.'_id', $user->id))
                            ->orWhere(fn (Builder $returned) => $returned
                                ->where('event', 'memo.workflow.return')
                                ->where('after_values->returned_to', $user->id)))
                        ->whereNotExists(AuditLog::query()->from('audit_logs as inbox_reads')->selectRaw('1')
                            ->whereColumn('inbox_reads.auditable_type', 'audit_logs.auditable_type')
                            ->whereColumn('inbox_reads.auditable_id', 'audit_logs.auditable_id')
                            ->whereColumn('inbox_reads.id', '>', 'audit_logs.id')
                            ->where('inbox_reads.actor_id', $user->id)
                            ->whereIn('inbox_reads.event', $readEvents)));
            });
    }

    public function countAttachments(ServiceDeficiencyMemo $memo): int
    {
        return $memo->attachments()->count();
    }

    public function createAttachment(ServiceDeficiencyMemo $memo, array $attributes): MemoAttachment
    {
        return $memo->attachments()->create($attributes);
    }

    public function shareAttachmentsWithLine(ServiceDeficiencyMemo $memo, array $attachmentIds, array $approvalAttachmentIds): void
    {
        $memo->attachments()->whereKey($attachmentIds)->whereNull('shared_with_line_at')->update(['shared_with_line_at' => now()]);
        MemoApprovalAttachment::query()->whereKey($approvalAttachmentIds)
            ->whereHas('approval', fn (Builder $query) => $query->where('memo_id', $memo->id))
            ->whereNull('shared_with_line_at')->update(['shared_with_line_at' => now()]);
    }

    public function appendDeficiency(ServiceDeficiencyMemo $memo, array $details): void
    {
        $type = DeficiencyType::from($details['type']);
        $deficiency = $memo->deficiencies()->create([
            'type' => $type, 'remarks' => $details['remarks'] ?? null,
            'overcharge_amount' => $type === DeficiencyType::Overcharging ? $details['overcharge_amount'] : null,
            'shortfall_count' => $type === DeficiencyType::ShortDeployment ? $details['shortfall_count'] : null,
        ]);
        if ($type === DeficiencyType::LateReporting) {
            $deficiency->lateReporting()->create(collect($details)->only(['booked_shift_from', 'booked_shift_to', 'actual_reporting_time'])->all());
        }
        if ($type === DeficiencyType::PublicComplaint && filled($details['complaint_number'] ?? null)) {
            $station = Station::query()->findOrFail($details['complaint_station_id']);
            $memo->publicComplaint()->create([
                'complaint_serial_number' => $details['complaint_number'], 'station_id' => $station->id, 'station_name' => $station->name,
            ]);
        }
        if ($type === DeficiencyType::CashCheck) {
            $cash = collect($details)->only(['tom_ccc_number', 'end_of_shift_receipt_number', 'hidden_cash_amount', 'remarks'])->all();
            $cash['difference_amount'] = filled($details['amount'] ?? null)
                ? (float) $details['amount'] * (($details['amount_type'] ?? null) === 'short' ? -1 : 1) : null;
            $cash['checked_at'] = filled($details['check_date'] ?? null) && filled($details['check_time'] ?? null)
                ? Carbon::createFromFormat('Y-m-d H:i', $details['check_date'].' '.$details['check_time']) : null;
            $memo->cashCheck()->create($cash);
        }
    }

    public function attachDeficiencyEvidence(ServiceDeficiencyMemo $memo, array $attributes): void
    {
        $memo->attachments()->create($attributes);
    }

    public function deficiencyEditsAfterAssessment(ServiceDeficiencyMemo $memo, MemoAssessment $assessment): Collection
    {
        $assessmentAuditId = $memo->auditLogs()
            ->where('event', 'memo.assessment.created')
            ->where('after_values->assessment_id', $assessment->id)
            ->value('id');

        return $memo->auditLogs()
            ->whereIn('event', ['memo.station_manager.edited', 'memo.updated'])
            ->when($assessmentAuditId !== null,
                fn (Builder $query) => $query->where('id', '>', $assessmentAuditId),
                fn (Builder $query) => $query->where('created_at', '>', $assessment->created_at))
            ->reorder('id')
            ->get(['id', 'before_values', 'after_values']);
    }

    /** @param array<string, int|string> $filters */
    public function paginateFor(User $user, array $filters = [], ?WorkflowStage $pendingStage = null, ?string $category = null, ?AmCmcReceivedSdmTab $receivedTab = null, ?CmcVerificationSdmTab $verificationTab = null): LengthAwarePaginator
    {
        $isStationManager = $user->hasRole(UserRole::StationManager->value);
        $relations = [
            'currentWorkflowStep:id,stage,role,assigned_to,assigned_name,assigned_employee_number,assignment_source,decision',
            'deficiencies:id,memo_id,type',
            'latestActedApproval',
            'latestActedWorkflowStep',
            'latestRevertedWorkflowStep' => fn ($query) => $query->select(['memo_workflow_steps.id', 'memo_workflow_steps.memo_id', 'memo_workflow_steps.stage', 'memo_workflow_steps.sequence', 'memo_workflow_steps.actor_name', 'memo_workflow_steps.remarks', 'memo_workflow_steps.acted_at']),
            'latestWorkflowHandoffStep:id,memo_id,sequence',
            'latestLineReturnAudit.actor:id,name',
            'cmcStaff:id,name',
            'cancellationApproval' => fn ($query) => $query->select(['memo_approvals.id', 'memo_approvals.memo_id', 'memo_approvals.role', 'memo_approvals.decision', 'memo_approvals.acted_at']),
            'cancellationWorkflowStep' => fn ($query) => $query->select(['memo_workflow_steps.id', 'memo_workflow_steps.memo_id', 'memo_workflow_steps.stage', 'memo_workflow_steps.decision', 'memo_workflow_steps.acted_at']),
        ];

        if ($user->hasRole(UserRole::ManagerOperations)) {
            $relations[] = 'attachments.uploader.roles';
            $relations[] = 'approvals.attachments';
        }

        if ($isStationManager || $user->hasRole(UserRole::AssistantManager->value)) {
            $relations['stationManagerApproval'] = fn ($query) => $query->select(['memo_approvals.id', 'memo_approvals.memo_id', 'memo_approvals.assigned_to', 'memo_approvals.assignment_source', 'memo_approvals.decision', 'memo_approvals.remarks']);
            $relations[] = 'latestStationManagerHandoff';
            $relations[] = 'handovers';
            $relations[] = 'latestHandoverOpening';
        }

        if ($user->hasRole(UserRole::CmcTeamLead->value)) {
            $relations[] = 'latestCompletedCmcStaffStep';
        }

        if ($user->hasRole(UserRole::AssistantManager->value)) {
            $relations[] = 'lineManagerApproval:id,memo_id,assigned_to,assigned_name,assigned_employee_number,assignment_source,decision';
        }

        if ($isStationManager) {
            $relations = [
                ...$relations,
                'lineManagerApproval' => fn ($query) => $query->select(['memo_approvals.id', 'memo_approvals.memo_id', 'memo_approvals.assigned_name', 'memo_approvals.assigned_employee_number']),
                'lineReviewWorkflowStep' => fn ($query) => $query->select(['memo_workflow_steps.id', 'memo_workflow_steps.memo_id', 'memo_workflow_steps.assigned_name', 'memo_workflow_steps.assigned_employee_number']),
            ];
        }

        $query = ServiceDeficiencyMemo::query()
            ->select(['id', 'service_type', 'serial_number', 'is_urgent', 'line_manager_opened_at', 'station_name', 'line_code', 'line_name', 'incident_date', 'incident_time', 'status', 'cancellation_type', 'workflow_version', 'current_stage', 'current_workflow_step_id', 'cmc_staff_id', 'created_by', 'submitted_at', 'created_at', 'updated_at'])
            ->with($relations);

        if ($user->hasAnyRole(UserRole::cmcRoles())) {
            CmcSdmTableQuery::forLiveMemos($query->addSelect(['contractor_id', 'contractor_name', 'staff_name', 'employee_number']));
            CmcSdmTableQuery::withStaffProposal($query);
        }

        return $this->scopeToList($query, $user, $filters, $pendingStage, $category, $receivedTab, $verificationTab)
            ->latest()
            ->tap(fn (Builder $query) => $this->sorting->apply($query, ['incident_date', 'submitted_at', 'updated_at']))
            ->paginate($this->pagination->perPage)
            ->withQueryString();
    }

    public function operatorFilterOptionsFor(User $user, array $filters = [], ?WorkflowStage $pendingStage = null, ?string $category = null, ?AmCmcReceivedSdmTab $receivedTab = null, ?CmcVerificationSdmTab $verificationTab = null): array
    {
        $options = [];

        foreach (['contractor_name', 'staff_name', 'employee_number'] as $column) {
            // Retain the queue and other filters, but allow replacing this column's selection.
            $otherFilters = $filters;
            unset($otherFilters[$column]);
            $options[$column] = $this->scopeToList(ServiceDeficiencyMemo::query(), $user, $otherFilters, $pendingStage, $category, $receivedTab, $verificationTab)
                ->whereNotNull($column)
                ->where($column, '!=', '')
                ->distinct()
                ->orderBy($column)
                ->pluck($column);
        }

        return $options;
    }

    public function assessmentFilterOptionsFor(User $user, array $filters = [], ?WorkflowStage $pendingStage = null, ?string $category = null, ?AmCmcReceivedSdmTab $receivedTab = null, ?CmcVerificationSdmTab $verificationTab = null): array
    {
        $filters = array_diff_key($filters, CmcSdmTableRow::ASSESSMENT_COLUMNS);

        return AssessmentColumnQuery::options($this->scopeToList(ServiceDeficiencyMemo::query(), $user, $filters, $pendingStage, $category, $receivedTab, $verificationTab));
    }

    /** @param array<string, int|string> $filters */
    private function scopeToList(Builder $query, User $user, array $filters, ?WorkflowStage $pendingStage, ?string $category, ?AmCmcReceivedSdmTab $receivedTab, ?CmcVerificationSdmTab $verificationTab): Builder
    {
        $isStationManager = $user->hasRole(UserRole::StationManager->value);
        $statusFilter = $filters['status'] ?? null;

        return $this->scopeToOperatorFilters($query, $filters)
            ->tap(fn (Builder $query) => AssessmentColumnQuery::apply($query, $filters))
            ->where(function (Builder $query) use ($user): void {
                $query->where('status', '!=', MemoStatus::Draft->value)
                    ->orWhere('created_by', $user->id);
            })
            ->when($isStationManager && $category !== 'transferred' && $statusFilter !== StationManagerMemoStatus::DraftsOwn->value,
                fn (Builder $query) => $query->assignedToStationManager($user))
            ->when($category !== 'transferred' && $user->hasRole(UserRole::AssistantManager->value),
                fn (Builder $query) => $query->where(fn (Builder $query) => $query
                    ->whereDoesntHave('handovers', fn (Builder $handover) => $handover
                        ->where('event', 'memo.line_manager.handed_over')
                        ->where('actor_id', $user->id))
                    ->orWhereIn('id', $this->scopeToPendingAssignmentSource(
                        ServiceDeficiencyMemo::query(), 'handover', $user,
                    )->select('id'))))
            ->when(isset($filters['serial_number']), fn (Builder $query) => $query->whereLike('serial_number', '%'.$filters['serial_number'].'%'))
            ->when($filters['service_type'] ?? null, fn ($query, $serviceType) => $query->where('service_type', $serviceType))
            ->when($filters['deficiency_type'] ?? null, fn (Builder $query, string $type) => $query
                ->whereHas('deficiencies', fn (Builder $query) => $query->where('type', $type)))
            ->when($filters['station_id'] ?? null, fn ($query, $stationId) => $query->where('station_id', $stationId))
            ->when($filters['line_code'] ?? null, fn ($query, $lineCode) => $query->where('line_code', $lineCode))
            ->when($filters['incident_date'] ?? null, fn ($query, $incidentDate) => $query->whereDate('incident_date', $incidentDate))
            ->when($filters['incident_date_from'] ?? null, fn ($query, $incidentDateFrom) => $query->whereDate('incident_date', '>=', $incidentDateFrom))
            ->when($filters['incident_date_to'] ?? null, fn ($query, $incidentDateTo) => $query->whereDate('incident_date', '<=', $incidentDateTo))
            ->when($filters['submitted_date_from'] ?? null, fn (Builder $query, string $date) => $query->whereDate('submitted_at', '>=', $date))
            ->when($filters['submitted_date_to'] ?? null, fn (Builder $query, string $date) => $query->whereDate('submitted_at', '<=', $date))
            ->when($filters['updated_date'] ?? null, fn (Builder $query, string $date) => $query->whereDate('updated_at', $date))
            ->when(! $isStationManager && $statusFilter, fn (Builder $query) => $user->hasRole(UserRole::AssistantManager->value)
                ? $query->withLineManagerStatus(MemoStatus::from($statusFilter))
                : $query->where('status', $statusFilter))
            ->when($isStationManager && $statusFilter, fn (Builder $query) => $this->scopeToStationManagerStatus($query, $user, StationManagerMemoStatus::from($statusFilter)))
            ->when($pendingStage, fn ($query) => $query
                ->whereIn('status', [MemoStatus::Submitted->value, MemoStatus::UnderReview->value])
                ->where('current_stage', $pendingStage->value)
                ->whereHas('approvals', fn ($query) => $query
                    ->where('role', $pendingStage->value)
                    ->where('decision', 'pending')))
            ->when($category, fn (Builder $query, string $category) => $this->scopeToInboxCategory($query, $user, $category, $receivedTab, $verificationTab));
    }

    /** @param array<string, int|string> $filters */
    private function scopeToOperatorFilters(Builder $query, array $filters): Builder
    {
        foreach (['contractor_name', 'staff_name', 'employee_number'] as $column) {
            if (isset($filters[$column])) {
                $query->where($column, $filters[$column]);
            }
        }

        return $query;
    }

    public function bulkForwardableFor(User $user, WorkflowStepType $stage, array $filters = [], array $memoIds = [], bool $receivedFromLines = false): Collection
    {
        return $this->scopeToOperatorFilters(ServiceDeficiencyMemo::query(), $filters)
            ->when($memoIds !== [], fn (Builder $query) => $query->whereKey($memoIds))
            ->when(isset($filters['serial_number']), fn (Builder $query) => $query->whereLike('serial_number', '%'.$filters['serial_number'].'%'))
            ->when($filters['service_type'] ?? null, fn (Builder $query, string $serviceType) => $query->where('service_type', $serviceType))
            ->when($filters['deficiency_type'] ?? null, fn (Builder $query, string $type) => $query
                ->whereHas('deficiencies', fn (Builder $query) => $query->where('type', $type)))
            ->when($filters['station_id'] ?? null, fn (Builder $query, int|string $stationId) => $query->where('station_id', $stationId))
            ->when($filters['line_code'] ?? null, fn (Builder $query, string $lineCode) => $query->where('line_code', $lineCode))
            ->when($filters['incident_date'] ?? null, fn (Builder $query, string $incidentDate) => $query->whereDate('incident_date', $incidentDate))
            ->when($filters['incident_date_from'] ?? null, fn (Builder $query, string $incidentDateFrom) => $query->whereDate('incident_date', '>=', $incidentDateFrom))
            ->when($filters['incident_date_to'] ?? null, fn (Builder $query, string $incidentDateTo) => $query->whereDate('incident_date', '<=', $incidentDateTo))
            ->when($filters['submitted_date_from'] ?? null, fn (Builder $query, string $date) => $query->whereDate('submitted_at', '>=', $date))
            ->when($filters['submitted_date_to'] ?? null, fn (Builder $query, string $date) => $query->whereDate('submitted_at', '<=', $date))
            ->when($filters['updated_date'] ?? null, fn (Builder $query, string $date) => $query->whereDate('updated_at', $date))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->where('status', $status))
            ->where('workflow_version', '>=', 2)
            ->whereHas('currentWorkflowStep', fn (Builder $query) => $query
                ->where('stage', $stage->value)
                ->where('assigned_to', $user->id)
                ->where('decision', 'pending'))
            ->when($receivedFromLines, fn (Builder $query) => $this->scopeToLineReceiptSteps($query, AmCmcReceivedSdmTab::Pending))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    public function bulkCmcActionableFor(User $user, WorkflowStepType $stage, array $memoIds): Collection
    {
        return $this->selectedAtWorkflowStage($user, $stage, $memoIds)->lockForUpdate()->get();
    }

    public function bulkLineManagerHandoverMemos(array $memoIds): Collection
    {
        return ServiceDeficiencyMemo::query()
            ->whereKey($memoIds)
            ->orderBy('id')
            ->with([
                'currentWorkflowStep' => fn ($query) => $query->lockForUpdate(),
                'lineManagerApproval' => fn ($query) => $query->lockForUpdate(),
            ])
            ->lockForUpdate()
            ->get();
    }

    public function handoverLineManagerAssignment(MemoApproval|MemoWorkflowStep $assignment, User $recipient): void
    {
        $assignment->update([
            'assigned_to' => $recipient->id,
            'assigned_name' => $recipient->name,
            'assigned_employee_number' => $recipient->employee_number,
            'assignment_source' => 'handover',
        ]);
    }

    public function bulkCmcAssessmentMemos(User $user, array $memoIds): Collection
    {
        return $this->selectedAtWorkflowStage($user, WorkflowStepType::CmcAssessment, $memoIds)
            ->whereHas('currentWorkflowStep', fn (Builder $step) => $step->where('role', UserRole::CmcStaff->value))
            ->with([
                'deficiencies.lateReporting', 'cashCheck', 'serviceContract.penaltyClauses', 'latestAssessment.items',
                'currentWorkflowStep' => fn ($step) => $step->lockForUpdate(),
            ])
            ->lockForUpdate()
            ->get();
    }

    private function selectedAtWorkflowStage(User $user, WorkflowStepType $stage, array $memoIds): Builder
    {
        return ServiceDeficiencyMemo::query()
            ->whereKey($memoIds)
            ->where('workflow_version', '>=', 2)
            ->whereHas('currentWorkflowStep', fn (Builder $query) => $query
                ->where('stage', $stage->value)
                ->where('assigned_to', $user->id)
                ->where('decision', 'pending'))
            ->orderBy('id');
    }

    private function scopeToStationManagerStatus(Builder $query, User $user, StationManagerMemoStatus $status): Builder
    {
        if ($status === StationManagerMemoStatus::DraftsOwn) {
            return $query
                ->where('status', MemoStatus::Draft->value)
                ->where('created_by', $user->id);
        }

        return match ($status) {
            StationManagerMemoStatus::GeneratedByMe => $query->where('created_by', $user->id),
            StationManagerMemoStatus::SubmittedToMe => $query,
            StationManagerMemoStatus::PendingAtStationManager,
            StationManagerMemoStatus::RevertedByAssistantManager => $query->where(function (Builder $query) use ($user): void {
                $query->where(function (Builder $query) use ($user): void {
                    $query->where('workflow_version', '<', 2)
                        ->where('current_stage', WorkflowStage::StationManager->value)
                        ->whereHas('approvals', fn (Builder $query) => $query
                            ->where('role', WorkflowStage::StationManager->value)
                            ->where('assigned_to', $user->id)
                            ->where('decision', 'pending'));
                })->orWhere(function (Builder $query) use ($user): void {
                    $query->where('workflow_version', '>=', 2)
                        ->whereHas('currentWorkflowStep', fn (Builder $query) => $query
                            ->where('stage', WorkflowStepType::StationManager->value)
                            ->where('assigned_to', $user->id)
                            ->where('decision', 'pending'));
                });
            })->when($status === StationManagerMemoStatus::RevertedByAssistantManager, fn (Builder $query) => $query
                ->where(fn (Builder $query) => $query
                    ->where(fn (Builder $query) => $query->where('workflow_version', '<', 2)
                        ->whereHas('latestLineReturnAudit', fn (Builder $audit) => $audit
                            ->where('after_values->stage', WorkflowStage::LineManager->value)
                            ->where('after_values->returned_to', $user->id)))
                    ->orWhere(fn (Builder $query) => $query->where('workflow_version', '>=', 2)
                        ->whereHas('latestRevertedWorkflowStep', fn (Builder $step) => $step
                            ->where('stage', WorkflowStepType::LineReview->value))))),
            StationManagerMemoStatus::SubmittedToAssistantManager => $query->where(function (Builder $query): void {
                $query->where(function (Builder $query): void {
                    $query->where('workflow_version', '<', 2)
                        ->where('current_stage', WorkflowStage::LineManager->value)
                        ->whereHas('approvals', fn (Builder $query) => $query
                            ->where('role', WorkflowStage::LineManager->value)
                            ->where('decision', 'pending'));
                })->orWhere(function (Builder $query): void {
                    $query->where('workflow_version', '>=', 2)
                        ->whereHas('currentWorkflowStep', fn (Builder $query) => $query
                            ->where('stage', WorkflowStepType::LineReview->value)
                            ->where('decision', 'pending'));
                });
            }),
            StationManagerMemoStatus::ProcessedByAssistantManager => $query
                ->where('status', '!=', MemoStatus::Cancelled->value)
                ->where(function (Builder $query): void {
                    $query->where(function (Builder $query): void {
                        $query->where('workflow_version', '<', 2)
                            ->whereHas('approvals', fn (Builder $query) => $query
                                ->where('role', WorkflowStage::LineManager->value)
                                ->where('decision', 'approved'));
                    })->orWhere(function (Builder $query): void {
                        $query->where('workflow_version', '>=', 2)
                            ->whereHas('workflowSteps', fn (Builder $query) => $query
                                ->where('stage', WorkflowStepType::LineReview->value)
                                ->where('decision', 'forwarded'));
                    });
                }),
            StationManagerMemoStatus::CancelledByAssistantManager => $query
                ->where('status', MemoStatus::Cancelled->value)
                ->where(function (Builder $query): void {
                    $query->where(function (Builder $query): void {
                        $query->where('workflow_version', '<', 2)
                            ->whereHas('approvals', fn (Builder $query) => $query
                                ->where('role', WorkflowStage::LineManager->value)
                                ->where('decision', 'rejected'));
                    })->orWhere(function (Builder $query): void {
                        $query->where('workflow_version', '>=', 2)
                            ->whereHas('workflowSteps', fn (Builder $query) => $query
                                ->where('stage', WorkflowStepType::LineReview->value)
                                ->where('decision', 'cancelled'));
                    });
                }),
            StationManagerMemoStatus::DraftsOwn => $query,
        };
    }

    /** @param array<string, int|string> $filters */
    public function paginateSubmittedBy(User $user, array $filters = [], ?string $category = null): LengthAwarePaginator
    {
        return ServiceDeficiencyMemo::query()
            ->select(['id', 'service_type', 'serial_number', 'is_urgent', 'line_code', 'line_name', 'station_name', 'status', 'workflow_version', 'current_stage', 'current_workflow_step_id', 'created_by', 'submitted_at', 'station_manager_opened_at', 'updated_at'])
            ->whereBelongsTo($user, 'creator')
            ->whereNotNull('submitted_at')
            ->when($category === 'reverted', fn (Builder $query) => $this->scopeToRevertedMemos($query, $user))
            ->when(isset($filters['serial_number']), fn (Builder $query) => $query->whereLike('serial_number', '%'.$filters['serial_number'].'%'))
            ->when($filters['deficiency_type'] ?? null, fn (Builder $query, string $type) => $query
                ->whereHas('deficiencies', fn (Builder $query) => $query->where('type', $type)))
            ->when($filters['service_type'] ?? null, fn (Builder $query, string $type) => $query->where('service_type', $type))
            ->when($filters['line_code'] ?? null, fn (Builder $query, string $line) => $query->where('line_code', $line))
            ->when($filters['station_id'] ?? null, fn (Builder $query, int|string $station) => $query->where('station_id', $station))
            ->when($filters['submitted_date_from'] ?? null, fn (Builder $query, string $date) => $query->whereDate('submitted_at', '>=', $date))
            ->when($filters['submitted_date_to'] ?? null, fn (Builder $query, string $date) => $query->whereDate('submitted_at', '<=', $date))
            ->when($filters['updated_date'] ?? null, fn (Builder $query, string $date) => $query->whereDate('updated_at', $date))
            ->when($filters['submitted_to'] ?? null, fn (Builder $query, string $recipient) => $this->scopeToSubmissionRecipient($query, $recipient))
            ->when($filters['status'] ?? null, fn (Builder $query, string $status) => $query->whereIn(
                'status',
                [MemoStatus::Submitted->value, MemoStatus::AwaitingStationManager->value],
                not: $status === StationControllerMemoStatus::ProcessedBySm->value,
            ))
            ->with([
                'deficiencies:id,memo_id,type',
                'approvals:id,memo_id,role,decision',
                'currentWorkflowStep:id,stage,decision',
                'latestRevertedWorkflowStep',
                'latestWorkflowHandoffStep:id,memo_id,sequence',
                'latestLineReturnAudit.actor:id,name',
                'stationManagerApproval' => fn ($query) => $query->select([
                    'memo_approvals.id',
                    'memo_approvals.memo_id',
                    'memo_approvals.assigned_name',
                    'memo_approvals.assigned_employee_number',
                ]),
                'stationManagerWorkflowStep' => fn ($query) => $query->select([
                    'memo_workflow_steps.id',
                    'memo_workflow_steps.memo_id',
                    'memo_workflow_steps.assigned_name',
                    'memo_workflow_steps.assigned_employee_number',
                ]),
            ])
            ->latest('submitted_at')
            ->latest('id')
            ->tap(fn (Builder $query) => $this->sorting->apply($query, ['submitted_at', 'updated_at']))
            ->paginate($this->pagination->perPage)->withQueryString();
    }

    private function scopeToSubmissionRecipient(Builder $query, string $recipient): Builder
    {
        $matchesRecipient = fn (Builder $query) => $query->where(fn (Builder $query) => $query
            ->where('assigned_name', 'like', '%'.$recipient.'%')
            ->orWhere('assigned_employee_number', 'like', '%'.$recipient.'%'));

        return $query->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query->where('workflow_version', '<', 2)
                ->whereHas('stationManagerApproval', $matchesRecipient))
            ->orWhere(fn (Builder $query) => $query->where('workflow_version', '>=', 2)
                ->whereHas('stationManagerWorkflowStep', $matchesRecipient)));
    }

    public function paginateDraftsBy(User $user, array $filters = []): LengthAwarePaginator
    {
        return ServiceDeficiencyMemo::query()
            ->select(['id', 'service_type', 'serial_number', 'is_urgent', 'line_code', 'line_name', 'station_name', 'status', 'created_by', 'updated_at'])
            ->whereBelongsTo($user, 'creator')
            ->where('status', MemoStatus::Draft->value)
            ->with('deficiencies:id,memo_id,type')
            ->when($filters['updated_date'] ?? null, fn (Builder $query, string $date) => $query->whereDate('updated_at', $date))
            ->latest('updated_at')
            ->latest('id')
            ->tap(fn (Builder $query) => $this->sorting->apply($query, ['updated_at']))
            ->paginate($this->pagination->perPage)->withQueryString();
    }

    public function countDraftsBy(User $user): int
    {
        return ServiceDeficiencyMemo::query()
            ->whereBelongsTo($user, 'creator')
            ->where('status', MemoStatus::Draft->value)
            ->count();
    }

    private function scopeToInboxCategory(Builder $query, User $user, string $category, ?AmCmcReceivedSdmTab $receivedTab, ?CmcVerificationSdmTab $verificationTab): Builder
    {
        if ($category === 'reverted') {
            return $this->scopeToRevertedMemos($query, $user);
        }

        if ($category === 'transferred') {
            return $query->whereHas('handovers', fn (Builder $handover) => $handover
                ->where('actor_id', $user->id));
        }

        if ($category === 'processed') {
            return $query->where('workflow_version', '>=', 2)
                ->whereHas('workflowSteps', fn (Builder $step) => $step
                    ->where('stage', WorkflowStepType::CmcAssessment->value)
                    ->where('role', UserRole::CmcStaff->value)
                    ->where('acted_by', $user->id)
                    ->where('decision', 'forwarded'));
        }

        if ($category === CmcTeamLeadMemoCategory::PendingStaffAssignment->value) {
            return $query->where('workflow_version', '>=', 2)
                ->whereHas('currentWorkflowStep', fn (Builder $step) => $step
                    ->whereIn('stage', [WorkflowStepType::CmcAssignment->value, WorkflowStepType::CmcVerification->value])
                    ->where('assigned_to', $user->id)
                    ->where('decision', 'pending'))
                ->where(fn (Builder $query) => $query
                    ->whereHas('currentWorkflowStep', fn (Builder $step) => $step->where('stage', WorkflowStepType::CmcAssignment->value))
                    ->orWhereHas('latestActedWorkflowStep', fn (Builder $step) => $step
                        ->where('stage', WorkflowStepType::AmCmcToDgm->value)
                        ->where('decision', 'returned')));
        }

        if ($category === CmcTeamLeadMemoCategory::AssignedToStaff->value) {
            return $query->where('workflow_version', '>=', 2)
                ->whereHas('currentWorkflowStep', fn (Builder $step) => $step
                    ->where('stage', WorkflowStepType::CmcAssessment->value)
                    ->where('role', UserRole::CmcStaff->value)
                    ->where('decision', 'pending')
                    ->whereNotNull('assigned_to'));
        }

        if ($category === CmcTeamLeadMemoCategory::ProcessedByStaff->value) {
            return $this->scopeToCmcVerificationTab($query, $user, $verificationTab ?? CmcVerificationSdmTab::Pending);
        }

        if ($category === CmcTeamLeadMemoCategory::VerifiedByAmManagerCmc->value) {
            return $query->where('workflow_version', '>=', 2)
                ->whereHas('workflowSteps', fn (Builder $step) => $step
                    ->where('stage', WorkflowStepType::CmcAssessment->value)
                    ->where('role', UserRole::CmcStaff->value)
                    ->where('decision', 'forwarded'))
                ->whereHas('workflowSteps', fn (Builder $step) => $step
                    ->where('stage', WorkflowStepType::CmcVerification->value)
                    ->where('decision', 'forwarded'))
                ->whereHas('workflowSteps', fn (Builder $step) => $step
                    ->where('stage', WorkflowStepType::AmCmcToDgm->value)
                    ->where('decision', 'forwarded'))
                ->whereHas('currentWorkflowStep', fn (Builder $step) => $step
                    ->where('stage', WorkflowStepType::DgmApproval->value)
                    ->where('decision', 'pending'));
        }

        if ($category === AmCmcMemoCategory::ReceivedFromLines->value) {
            return $this->scopeToLineReceipts($query, $receivedTab ?? AmCmcReceivedSdmTab::Pending);
        }

        if ($amCmcCategory = AmCmcMemoCategory::tryFrom($category)) {
            return $this->scopeToAmCmcCategory($query, $amCmcCategory);
        }

        if (in_array($category, ['pending_action', 'urgent_pending_action'], true)) {
            return $query
                ->whereIn('id', $this->pendingActionQuery($user)->select('id'))
                ->when($category === 'urgent_pending_action', fn (Builder $query) => $query->where('is_urgent', true));
        }

        $assignmentSource = $user->hasAnyRole([UserRole::StationManager, UserRole::AssistantManager]) ? null : 'workflow';

        return $this->scopeToPendingAssignmentSource($query, $assignmentSource, $user);
    }

    private function scopeToRevertedMemos(Builder $query, User $user): Builder
    {
        $stationViewer = $user->isStationController() || $user->hasRole(UserRole::StationManager);
        $lineViewer = $user->hasRole(UserRole::AssistantManager);

        return $query->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query
                ->where('workflow_version', '>=', 2)
                ->whereNotIn('status', [MemoStatus::Draft->value, MemoStatus::Closed->value, MemoStatus::Cancelled->value])
                ->whereHas('currentWorkflowStep', fn (Builder $step) => $step
                    ->where('decision', 'pending')
                    ->when($stationViewer, fn (Builder $step) => $step->where('stage', WorkflowStepType::StationManager->value))
                    ->when($lineViewer, fn (Builder $step) => $step->whereIn('stage', [WorkflowStepType::StationManager->value, WorkflowStepType::LineReview->value])))
                ->whereHas('latestRevertedWorkflowStep', function (Builder $returned) use ($stationViewer, $lineViewer): void {
                    // A later forward/approval ends the active reversion, even if the SDM returns to the same stage later.
                    $returned->whereNotExists(MemoWorkflowStep::query()
                        ->from('memo_workflow_steps as handoff')
                        ->selectRaw('1')
                        ->whereColumn('handoff.memo_id', 'memo_workflow_steps.memo_id')
                        ->whereColumn('handoff.sequence', '>=', 'memo_workflow_steps.sequence')
                        ->whereIn('handoff.decision', ['forwarded', 'approved']))
                        ->when($stationViewer, fn (Builder $returned) => $returned->where('stage', WorkflowStepType::LineReview->value))
                        ->when($lineViewer, fn (Builder $returned) => $returned->where(fn (Builder $returned) => $returned
                            ->whereIn('stage', [WorkflowStepType::StationManager->value, WorkflowStepType::LineReview->value])
                            ->orWhere(fn (Builder $returned) => $returned
                                ->whereIn('stage', [WorkflowStepType::AmCmcToScrutiny->value, WorkflowStepType::AmCmcToDgm->value])
                                ->whereExists(MemoWorkflowStep::query()
                                    ->from('memo_workflow_steps as current_step')
                                    ->selectRaw('1')
                                    ->whereColumn('current_step.id', 'service_deficiency_memos.current_workflow_step_id')
                                    ->where('current_step.stage', WorkflowStepType::LineReview->value)))));
                }))
            ->orWhere(fn (Builder $query) => $query
                ->where('workflow_version', '<', 2)
                ->whereIn('status', [MemoStatus::Submitted->value, MemoStatus::UnderReview->value])
                ->whereHas('latestLineReturnAudit', fn (Builder $audit) => $audit
                    ->where(fn (Builder $audit) => $audit
                        ->where(fn (Builder $audit) => $audit
                            ->where('after_values->stage', WorkflowStage::LineManager->value)
                            ->where('service_deficiency_memos.current_stage', WorkflowStage::StationManager->value))
                        ->when(! $stationViewer, fn (Builder $audit) => $audit
                            ->orWhere(fn (Builder $audit) => $audit
                                ->where('after_values->stage', WorkflowStage::OperationsManager->value)
                                ->where('service_deficiency_memos.current_stage', WorkflowStage::LineManager->value)
                                ->when($lineViewer, fn (Builder $audit) => $audit->where('after_values->returned_to', $user->id))))))));
    }

    private function scopeToPendingAssignmentSource(Builder $query, ?string $assignmentSource, ?User $user = null): Builder
    {
        return $query->where(function (Builder $query) use ($user, $assignmentSource): void {
            $query->where(function (Builder $query) use ($user, $assignmentSource): void {
                $query->where('workflow_version', '<', 2)
                    ->whereIn('status', [MemoStatus::Submitted->value, MemoStatus::UnderReview->value])
                    ->whereHas('approvals', fn (Builder $query) => $query
                        ->when($user, fn (Builder $query) => $query->where('assigned_to', $user->id))
                        ->where('decision', 'pending')
                        ->when($assignmentSource, fn (Builder $query) => $query->where('assignment_source', $assignmentSource))
                        ->whereColumn('memo_approvals.role', 'service_deficiency_memos.current_stage'));
            })->orWhere(function (Builder $query) use ($user, $assignmentSource): void {
                $query->where('workflow_version', '>=', 2)
                    ->whereHas('currentWorkflowStep', fn (Builder $query) => $query
                        ->when($user, fn (Builder $query) => $query->where('assigned_to', $user->id))
                        ->where('decision', 'pending')
                        ->when($assignmentSource, fn (Builder $query) => $query->where('assignment_source', $assignmentSource)));
            });
        });
    }

    private function scopeToCmcVerificationTab(Builder $query, User $user, CmcVerificationSdmTab $tab): Builder
    {
        $query->where('workflow_version', '>=', 2);

        if ($tab === CmcVerificationSdmTab::Pending) {
            return $query->whereHas('currentWorkflowStep', fn (Builder $step) => $step
                ->where('stage', WorkflowStepType::CmcVerification->value)
                ->where('assigned_to', $user->id)
                ->where('decision', 'pending'));
        }

        return $query->whereHas('workflowSteps', fn (Builder $step) => $step
            ->where('stage', WorkflowStepType::CmcVerification->value)
            ->where('decision', 'forwarded'))
            ->where(fn (Builder $memo) => $memo
                ->whereNull('current_workflow_step_id')
                ->orWhereHas('currentWorkflowStep', fn (Builder $step) => $step->whereIn('stage', [
                    WorkflowStepType::AmCmcToDgm->value,
                    WorkflowStepType::DgmApproval->value,
                ])));
    }

    private function scopeToAmCmcCategory(Builder $query, AmCmcMemoCategory $category): Builder
    {
        if ($category === AmCmcMemoCategory::ForwardedToSmCmc) {
            return $query->where('workflow_version', '>=', 2)
                ->whereHas('workflowSteps', fn (Builder $step) => $step
                    ->where('stage', WorkflowStepType::AmCmcToScrutiny->value)
                    ->where('decision', 'forwarded'));
        }

        if ($category === AmCmcMemoCategory::ProcessedByCmc) {
            return $query->where('workflow_version', '>=', 2)
                ->whereHas('currentWorkflowStep', fn (Builder $step) => $step
                    ->where('stage', WorkflowStepType::AmCmcToDgm->value)
                    ->where('decision', 'pending'));
        }

        return $query->where(fn (Builder $query) => $query
            ->where(fn (Builder $query) => $query->where('workflow_version', '>=', 2)
                ->whereHas('workflowSteps', fn (Builder $step) => $step
                    ->where('stage', WorkflowStepType::DgmApproval->value)
                    ->where('decision', 'approved')))
            ->orWhere(fn (Builder $query) => $query->where('workflow_version', '<', 2)
                ->whereHas('approvals', fn (Builder $approval) => $approval
                    ->where('role', WorkflowStage::DeputyGeneralManager->value)
                    ->where('decision', 'approved'))));
    }

    private function scopeToLineReceipts(Builder $query, AmCmcReceivedSdmTab $tab): Builder
    {
        if ($tab === AmCmcReceivedSdmTab::Processed) {
            return $this->scopeToLineReceiptSteps($query, $tab);
        }

        return $query->where(function (Builder $query): void {
            $query->where(fn (Builder $query) => $this->scopeToLineReceiptSteps($query, AmCmcReceivedSdmTab::Pending))
                ->orWhere(function (Builder $query): void {
                    $query->where('workflow_version', '<', 2)
                        ->whereIn('status', [MemoStatus::Submitted->value, MemoStatus::UnderReview->value])
                        ->where('current_stage', WorkflowStage::OperationsManager->value)
                        ->whereHas('approvals', fn (Builder $approval) => $approval
                            ->where('role', WorkflowStage::OperationsManager->value)
                            ->where('decision', 'pending'));
                });
        });
    }

    private function scopeToLineReceiptSteps(Builder $query, AmCmcReceivedSdmTab $tab): Builder
    {
        $stage = match ($tab) {
            AmCmcReceivedSdmTab::Pending => WorkflowStepType::AmCmcToScrutiny,
            AmCmcReceivedSdmTab::Processed => WorkflowStepType::CmcAssignment,
        };

        return $query->where('workflow_version', '>=', 2)
            ->whereDoesntHave('workflowSteps', fn (Builder $step) => $step->where('stage', WorkflowStepType::DgmAftReview->value))
            ->whereHas('currentWorkflowStep', fn (Builder $step) => $step
                ->where('stage', $stage->value)
                ->where('decision', 'pending'));
    }

    public function pendingByStage(int $limit = 5, ?string $serialNumber = null): array
    {
        $pending = [];

        foreach (WorkflowStage::cases() as $stage) {
            $query = ServiceDeficiencyMemo::query()
                ->whereIn('status', [MemoStatus::Submitted->value, MemoStatus::UnderReview->value])
                ->where('current_stage', $stage->value)
                ->whereHas('approvals', fn ($query) => $query
                    ->where('role', $stage->value)
                    ->where('decision', 'pending'));

            $pending[$stage->value] = [
                'memos' => (clone $query)
                    ->when(filled($serialNumber), fn (Builder $query) => $query->whereLike('serial_number', '%'.$serialNumber.'%'))
                    ->select(['id', 'serial_number', 'station_name', 'line_name', 'incident_date', 'current_stage', 'submitted_at'])
                    ->with(['approvals' => fn ($query) => $query
                        ->select(['id', 'memo_id', 'role', 'assigned_name'])
                        ->where('role', $stage->value)
                        ->where('decision', 'pending')])
                    ->latest('submitted_at')
                    ->latest('id')
                    ->limit($limit)
                    ->get(),
                'total' => (clone $query)->count(),
            ];
        }

        return $pending;
    }

    public function pendingActionCount(User $user): int
    {
        return $this->pendingActionQuery($user)->count();
    }

    public function pendingActionSummary(User $user): array
    {
        $counts = $this->pendingActionQuery($user)
            ->toBase()
            ->selectRaw('COUNT(*) as total, COUNT(CASE WHEN is_urgent = ? THEN 1 END) as urgent', [true])
            ->first();

        $summary = ['total' => (int) $counts->total, 'urgent' => (int) $counts->urgent];

        if ($user->hasRole(UserRole::StationManager)) {
            $summary['reverted'] = $this->scopeToList(
                ServiceDeficiencyMemo::query(), $user, [], null, 'reverted', null, null,
            )->count();
        } elseif ($user->hasRole(UserRole::AssistantManager)) {
            $summary['reverted'] = $this->scopeToRevertedMemos($this->pendingActionQuery($user), $user)->count();
        }

        return $summary;
    }

    private function pendingActionQuery(User $user): Builder
    {
        return ServiceDeficiencyMemo::query()
            ->when($user->hasRole(UserRole::StationManager->value), fn (Builder $query) => $query->assignedToStationManager($user))
            ->where(function ($query) use ($user): void {
                $query->where(function ($query) use ($user): void {
                    $query->whereIn('status', [MemoStatus::Submitted->value, MemoStatus::UnderReview->value])
                        ->whereHas('approvals', fn ($query) => $query
                            ->where('assigned_to', $user->id)
                            ->where('decision', 'pending')
                            ->whereColumn('memo_approvals.role', 'service_deficiency_memos.current_stage'));
                })->orWhereHas('currentWorkflowStep', fn ($query) => $query
                    ->where('assigned_to', $user->id)
                    ->where('decision', 'pending'));
            });
    }

    public function urgentPendingFor(User $user, int $limit = 10): Collection
    {
        return $this->pendingActionQuery($user)
            ->select(['id', 'service_type', 'serial_number', 'is_urgent', 'station_name', 'current_stage', 'current_workflow_step_id', 'submitted_at'])
            ->where('is_urgent', true)
            ->latest('submitted_at')
            ->latest('id')
            ->limit($limit)
            ->get();
    }

    public function nextSerialSequence(string $period): int
    {
        SdmSerialSequence::query()->insertOrIgnore([
            'period' => $period,
            'last_number' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $sequence = SdmSerialSequence::query()
            ->where('period', $period)
            ->lockForUpdate()
            ->firstOrFail();

        $sequence->increment('last_number');

        return $sequence->last_number;
    }

    public function goLiveCleanupCounts(): array
    {
        return [
            'sdms' => ServiceDeficiencyMemo::withTrashed()->count(),
            'soft_deleted_sdms' => ServiceDeficiencyMemo::onlyTrashed()->count(),
            'recall_letters' => RecallLetter::query()->count(),
            'serial_sequences' => SdmSerialSequence::query()->count(),
        ];
    }

    public function purgeForGoLive(): void
    {
        // Remove restricted references before the remaining memo relations cascade.
        RecallLetter::query()->delete();
        MemoObjection::query()->delete();
        MemoPenaltyLetter::query()->delete();
        ServiceDeficiencyMemo::withTrashed()->whereNotNull('current_workflow_step_id')->update(['current_workflow_step_id' => null]);
        ServiceDeficiencyMemo::withTrashed()->forceDelete();
        SdmSerialSequence::query()->delete();
    }

    public function pendingByWorkflowStep(int $limit = 5, ?string $serialNumber = null): array
    {
        $pending = [];
        foreach (WorkflowStepType::cases() as $stage) {
            $query = ServiceDeficiencyMemo::query()->whereHas('currentWorkflowStep', fn ($query) => $query->where('stage', $stage->value)->where('decision', 'pending'));
            $pending[$stage->value] = [
                'memos' => (clone $query)->when(filled($serialNumber), fn (Builder $query) => $query->whereLike('serial_number', '%'.$serialNumber.'%'))->with('currentWorkflowStep:id,stage,assigned_name')->latest('submitted_at')->limit($limit)->get(),
                'total' => (clone $query)->count(),
            ];
        }

        return $pending;
    }

    public function create(array $attributes): ServiceDeficiencyMemo
    {
        return ServiceDeficiencyMemo::query()->create($attributes);
    }

    public function update(ServiceDeficiencyMemo $memo, array $attributes): ServiceDeficiencyMemo
    {
        $memo->update($attributes);

        return $memo->refresh();
    }

    public function forceDelete(ServiceDeficiencyMemo $memo): void
    {
        $memo->forceDelete();
    }

    public function findForUpdate(int $id): ServiceDeficiencyMemo
    {
        return ServiceDeficiencyMemo::query()->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    public function loadHandoverHistory(ServiceDeficiencyMemo $memo): void
    {
        $memo->loadMissing(['handovers', 'latestHandoverOpening', 'latestStationManagerHandoff', 'stationManagerApproval', 'lineManagerApproval', 'currentWorkflowStep']);
    }

    public function latestCmcAssessmentForUpdate(ServiceDeficiencyMemo $memo): ?MemoAssessment
    {
        return $memo->assessments()
            ->where('source_stage', WorkflowStepType::CmcAssessment->value)
            ->reorder('version', 'desc')
            ->lockForUpdate()
            ->first();
    }

    public function firstCmcAssessment(ServiceDeficiencyMemo $memo): ?MemoAssessment
    {
        return $memo->assessments()
            ->where('source_stage', WorkflowStepType::CmcAssessment->value)
            ->first();
    }

    public function updateAssessmentStaffAction(MemoAssessment $assessment, string $staffAction): MemoAssessment
    {
        $assessment->update(['staff_action' => $staffAction]);

        return $assessment;
    }

    public function createAssessment(ServiceDeficiencyMemo $memo, array $attributes, array $items): MemoAssessment
    {
        $assessment = $memo->assessments()->create($attributes);
        $assessment->items()->createMany($items);

        return $assessment->load('items');
    }

    public function staffHasApprovedRecall(ServiceDeficiencyMemo $memo): bool
    {
        return ServiceDeficiencyMemo::query()
            ->where('contractor_id', $memo->contractor_id)
            ->where('employee_number', $memo->employee_number)
            ->where('id', '!=', $memo->id)
            ->whereNotIn('status', [MemoStatus::Draft->value, MemoStatus::Cancelled->value])
            ->whereHas('latestApprovedAssessment', fn (Builder $query) => $query->where('staff_action', StaffAction::Recall->value))
            ->exists();
    }

    public function findForwardingStationManager(ServiceDeficiencyMemo $memo): ?User
    {
        $current = $memo->currentWorkflowStep;
        $previous = $memo->workflow_version >= 2
            ? $memo->workflowSteps()->where('stage', WorkflowStepType::StationManager->value)
                ->where('sequence', '<', $current->sequence)->where('decision', 'forwarded')
                ->reorder('sequence', 'desc')->firstOrFail()
            : $memo->stationManagerApproval;

        return User::query()->role(UserRole::StationManager->value)
            ->whereKey($previous->acted_by ?? $previous->assigned_to)->where('is_enabled', true)->first();
    }

    public function returnToStationManager(ServiceDeficiencyMemo $memo, User $lineManager, User $stationManager, string $remarks): void
    {
        if ($memo->workflow_version >= 2) {
            $current = $memo->currentWorkflowStep;
            $current->update([
                'decision' => 'returned', 'acted_by' => $lineManager->id,
                'actor_name' => $lineManager->name, 'actor_employee_number' => $lineManager->employee_number,
                'remarks' => $remarks, 'acted_at' => now(),
            ]);
            $round = ((int) $memo->workflowSteps()->max('round')) + 1;
            foreach ($memo->workflowSteps()->where('sequence', '>', $current->sequence)->reorder('sequence', 'desc')->get() as $step) {
                $step->update(['sequence' => $step->sequence + 2]);
            }

            $sequence = $current->sequence;
            $stationManagerStep = null;
            foreach ([WorkflowStepType::StationManager->value => $stationManager, WorkflowStepType::LineReview->value => $lineManager] as $stage => $assignee) {
                $step = $memo->workflowSteps()->create([
                    'round' => $round, 'sequence' => ++$sequence, 'stage' => $stage,
                    'role' => WorkflowStepType::from($stage)->role()->value,
                    'assigned_to' => $assignee->id, 'assigned_name' => $assignee->name,
                    'assigned_employee_number' => $assignee->employee_number, 'decision' => 'pending',
                ]);
                $stationManagerStep ??= $step;
            }

            $memo->forceFill([
                'status' => MemoStatus::AwaitingStationManager->value,
                'current_workflow_step_id' => $stationManagerStep->id,
                'line_manager_opened_at' => null,
            ])->save();
        } else {
            $previous = $memo->stationManagerApproval;
            foreach ([$previous, $memo->lineManagerApproval] as $approval) {
                $approval->update([
                    'decision' => 'pending', 'acted_by' => null, 'acted_at' => null,
                    'signer_name' => null, 'signer_employee_number' => null, 'remarks' => null,
                ]);
            }
            $previous->update([
                'assigned_to' => $stationManager->id, 'assigned_name' => $stationManager->name,
                'assigned_employee_number' => $stationManager->employee_number,
            ]);
            $memo->forceFill([
                'status' => MemoStatus::Submitted->value, 'current_stage' => WorkflowStage::StationManager->value,
                'line_manager_opened_at' => null,
            ])->save();
        }

    }

    public function findForwardingLineManager(ServiceDeficiencyMemo $memo): ?User
    {
        $previous = $memo->workflow_version >= 2
            ? $memo->workflowSteps()->where('stage', WorkflowStepType::LineReview->value)
                ->where('sequence', '<', $memo->currentWorkflowStep->sequence)
                ->where('decision', 'forwarded')->reorder('sequence', 'desc')->first()
            : $memo->approvals()->where('role', WorkflowStage::LineManager->value)->where('decision', 'approved')->first();

        return User::query()->role(UserRole::AssistantManager->value)
            ->whereKey($previous?->acted_by ?? $previous?->assigned_to)->where('is_enabled', true)->first();
    }

    public function returnToLineManager(ServiceDeficiencyMemo $memo, User $actor, User $lineManager, string $remarks): void
    {
        if ($memo->workflow_version >= 2) {
            $current = $memo->currentWorkflowStep;
            $current->update([
                'decision' => 'returned',
                'acted_by' => $actor->id,
                'actor_name' => $actor->name,
                'actor_employee_number' => $actor->employee_number,
                'remarks' => $remarks,
                'acted_at' => now(),
            ]);
            $this->restartLineReview($memo, $current, $lineManager);

            return;
        }

        $resetApproval = [
            'decision' => 'pending', 'acted_by' => null, 'acted_at' => null,
            'signer_name' => null, 'signer_employee_number' => null, 'remarks' => null,
        ];
        $memo->lineManagerApproval->update([
            ...$resetApproval,
            'assigned_to' => $lineManager->id,
            'assigned_name' => $lineManager->name,
            'assigned_employee_number' => $lineManager->employee_number,
            'assignment_source' => 'workflow',
        ]);
        $memo->approvals()->where('role', WorkflowStage::OperationsManager->value)->update($resetApproval);
        $memo->forceFill([
            'status' => MemoStatus::UnderReview->value,
            'current_stage' => WorkflowStage::LineManager->value,
            'line_manager_opened_at' => null,
        ])->save();
    }

    private function restartLineReview(ServiceDeficiencyMemo $memo, MemoWorkflowStep $current, User $lineManager): void
    {
        $steps = $memo->workflowSteps()->get();
        $latestByStage = $steps->keyBy(fn (MemoWorkflowStep $step): string => $step->stage->value);
        $round = $steps->max('round') + 1;
        $sequence = $steps->max('sequence');
        $lineStep = null;

        foreach (array_slice(WorkflowStepType::generalRoute(), 1) as $stage) {
            $prior = $latestByStage->get($stage->value);
            // Keep completed steps in the case history and carry future assignments into the new round.
            $step = $prior?->decision === 'pending' && $prior->sequence > $current->sequence
                ? $prior
                : $memo->workflowSteps()->make();
            $assignment = match ($stage) {
                WorkflowStepType::LineReview => [
                    'assigned_to' => $lineManager->id,
                    'assigned_name' => $lineManager->name,
                    'assigned_employee_number' => $lineManager->employee_number,
                    'assignment_source' => 'workflow',
                ],
                WorkflowStepType::CmcAssessment => [
                    'assigned_to' => null,
                    'assigned_name' => 'Awaiting CMC SM assignment',
                    'assigned_employee_number' => null,
                    'assignment_source' => 'workflow',
                ],
                default => $prior->only(['assigned_to', 'assigned_name', 'assigned_employee_number', 'assignment_source']),
            };
            $step->fill([
                'round' => $round,
                'sequence' => ++$sequence,
                'stage' => $stage->value,
                'role' => $stage->role()->value,
                'decision' => 'pending',
                ...$assignment,
            ])->save();
            $lineStep ??= $step;
        }

        $memo->forceFill([
            'status' => MemoStatus::LineReview->value,
            'current_workflow_step_id' => $lineStep->id,
            'line_manager_opened_at' => null,
            'cmc_staff_id' => null,
        ])->save();
    }

    public function findForwardingCmcTeamLead(ServiceDeficiencyMemo $memo): ?User
    {
        $handoff = $memo->auditLogs()
            ->where(fn (Builder $query) => $query
                ->whereIn('event', ['memo.cmc_staff.assigned', 'memo.cmc_staff.reassigned'])
                ->orWhere(fn (Builder $query) => $query
                    ->where('event', 'memo.workflow.return')
                    ->where(fn (Builder $query) => $query
                        ->where('after_values->stage', WorkflowStepType::CmcVerification->value)
                        ->orWhere('after_values->returned_to_stage', WorkflowStepType::CmcAssessment->value))))
            ->first();
        $senderId = $handoff?->actor_id;

        if ($handoff === null) {
            // Older workflow steps may have been recorded without handoff audit entries.
            $previous = $memo->workflowSteps()
                ->where('sequence', '<', $memo->currentWorkflowStep->sequence)
                ->where(fn (Builder $query) => $query
                    ->where(fn (Builder $query) => $query
                        ->where('stage', WorkflowStepType::CmcAssignment->value)
                        ->where('decision', 'forwarded'))
                    ->orWhere(fn (Builder $query) => $query
                        ->where('stage', WorkflowStepType::CmcVerification->value)
                        ->where('decision', 'returned')))
                ->reorder('sequence', 'desc')
                ->first();
            $senderId = $previous?->acted_by ?? $previous?->assigned_to;
        }

        return User::query()->role(UserRole::CmcTeamLead->value)
            ->whereKey($senderId)->where('is_enabled', true)->first();
    }

    public function returnToCmcTeamLead(ServiceDeficiencyMemo $memo, User $actor, User $cmcTeamLead, string $remarks): void
    {
        $current = $memo->currentWorkflowStep;
        $current->update([
            'decision' => 'returned',
            'acted_by' => $actor->id,
            'actor_name' => $actor->name,
            'actor_employee_number' => $actor->employee_number,
            'remarks' => $remarks,
            'acted_at' => now(),
        ]);

        $round = ((int) $memo->workflowSteps()->max('round')) + 1;
        $sequence = (int) $memo->workflowSteps()->max('sequence');
        $remainingSteps = $memo->workflowSteps()->where('sequence', '>', $current->sequence)
            ->where('decision', 'pending')->get();
        $teamLeadAssignment = [
            'assigned_to' => $cmcTeamLead->id,
            'assigned_name' => $cmcTeamLead->name,
            'assigned_employee_number' => $cmcTeamLead->employee_number,
            'assignment_source' => 'workflow',
        ];
        $assignment = $memo->workflowSteps()->create([
            'round' => $round,
            'sequence' => ++$sequence,
            'stage' => WorkflowStepType::CmcAssignment->value,
            'role' => UserRole::CmcTeamLead->value,
            'decision' => 'pending',
            ...$teamLeadAssignment,
        ]);
        $memo->workflowSteps()->create([
            'round' => $round,
            'sequence' => ++$sequence,
            'stage' => WorkflowStepType::CmcAssessment->value,
            'role' => UserRole::CmcStaff->value,
            'assigned_name' => 'Awaiting CMC SM assignment',
            'decision' => 'pending',
        ]);

        foreach ($remainingSteps as $step) {
            $step->update([
                'round' => $round,
                'sequence' => ++$sequence,
                ...($step->stage === WorkflowStepType::CmcVerification ? $teamLeadAssignment : []),
            ]);
        }

        $memo->update([
            'status' => MemoStatus::CmcAssignment->value,
            'current_workflow_step_id' => $assignment->id,
            'cmc_staff_id' => null,
        ]);
    }

    public function findForwardingCmcManager(ServiceDeficiencyMemo $memo): ?User
    {
        $prior = $memo->workflowSteps()->where('stage', WorkflowStepType::AmCmcToScrutiny->value)
            ->where('sequence', '<', $memo->currentWorkflowStep->sequence)
            ->where('decision', 'forwarded')->reorder('sequence', 'desc')->first();

        return User::query()->role(UserRole::ManagerOperations->value)
            ->whereKey($prior?->acted_by ?? $prior?->assigned_to)->where('is_enabled', true)->first();
    }

    public function findVerifyingCmcStaff(ServiceDeficiencyMemo $memo): ?User
    {
        $prior = $memo->latestCompletedCmcStaffStep;
        $recipientId = $prior?->acted_by ?? $prior?->assigned_to;

        return User::query()->role(UserRole::CmcStaff->value)
            ->whereKey($recipientId)->where('is_enabled', true)->first();
    }

    public function returnFromCmc(ServiceDeficiencyMemo $memo, User $actor, User $recipient, WorkflowStepType $destination, string $remarks): void
    {
        $current = $memo->currentWorkflowStep;
        $current->update([
            'decision' => 'returned', 'acted_by' => $actor->id, 'actor_name' => $actor->name,
            'actor_employee_number' => $actor->employee_number, 'remarks' => $remarks, 'acted_at' => now(),
        ]);
        $steps = $memo->workflowSteps()->get();
        $latestByStage = $steps->keyBy(fn (MemoWorkflowStep $step): string => $step->stage->value);
        $route = WorkflowStepType::generalRoute();
        $stages = array_slice($route, array_search($destination, $route, true));
        $round = $steps->max('round') + 1;
        $sequence = $steps->max('sequence');
        $first = null;

        foreach ($stages as $stage) {
            $prior = $latestByStage->get($stage->value);
            $step = $prior?->decision === 'pending' && $prior->sequence > $current->sequence
                ? $prior : $memo->workflowSteps()->make();
            $assignee = match (true) {
                $stage === $destination => $recipient,
                in_array($stage, [WorkflowStepType::CmcAssignment, WorkflowStepType::CmcVerification], true) => $actor,
                $stage === WorkflowStepType::CmcAssessment => null,
                default => $prior?->assignee,
            };
            $step->fill([
                'round' => $round, 'sequence' => ++$sequence, 'stage' => $stage->value,
                'role' => $stage->role()->value, 'decision' => 'pending',
                'assigned_to' => $assignee?->id,
                'assigned_name' => $assignee?->name ?? 'Awaiting CMC SM assignment',
                'assigned_employee_number' => $assignee?->employee_number,
                'assignment_source' => 'workflow',
            ])->save();
            $first ??= $step;
        }

        $memo->update([
            'status' => $destination === WorkflowStepType::CmcAssessment ? MemoStatus::CmcScrutiny->value : MemoStatus::AmCmcReview->value,
            'current_workflow_step_id' => $first->id,
            'cmc_staff_id' => $destination === WorkflowStepType::CmcAssessment ? $recipient->id : null,
        ]);
    }

    public function markOpenedByStationManager(ServiceDeficiencyMemo $memo): ServiceDeficiencyMemo
    {
        $memo->forceFill(['station_manager_opened_at' => now()])->save();

        return $memo;
    }

    public function markOpenedByLineManager(ServiceDeficiencyMemo $memo): ServiceDeficiencyMemo
    {
        $memo->forceFill(['line_manager_opened_at' => now()])->save();

        return $memo;
    }
}
