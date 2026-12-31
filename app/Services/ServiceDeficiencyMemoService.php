<?php

namespace App\Services;

use App\Contracts\Repositories\ServiceContractRepositoryInterface;
use App\Contracts\Repositories\ServiceDeficiencyMemoRepositoryInterface;
use App\Contracts\Repositories\UserRepositoryInterface;
use App\Enums\AmCmcReceivedSdmTab;
use App\Enums\CmcVerificationSdmTab;
use App\Enums\DeficiencyType;
use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Models\AuditLog;
use App\Models\Contractor;
use App\Models\MemoApproval;
use App\Models\MemoAttachment;
use App\Models\MemoWorkflowStep;
use App\Models\ServiceContract;
use App\Models\ServiceDeficiencyMemo;
use App\Models\Station;
use App\Models\User;
use App\Support\LineCode;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

final class ServiceDeficiencyMemoService
{
    public function __construct(
        private ServiceDeficiencyMemoRepositoryInterface $memos,
        private UserRepositoryInterface $users,
        private AuditService $audit,
        private OutsourcedStaffService $outsourcedStaff,
        private ServiceContractRepositoryInterface $contracts,
    ) {}

    public function automaticSubmissionRecipient(User $creator): ?User
    {
        $role = match (true) {
            $creator->hasRole(UserRole::CmcStaff->value) => UserRole::CmcTeamLead,
            $creator->hasRole(UserRole::Aft->value) => UserRole::DgmAft,
            default => null,
        };

        if ($role === null) {
            return null;
        }

        $candidates = $this->users->enabledForRole($role->value);

        return $candidates->count() === 1 ? $candidates->sole() : null;
    }

    /** @param array<string, int|string> $filters */
    public function paginateFor(User $user, array $filters = [], ?WorkflowStage $pendingStage = null, ?string $category = null, ?AmCmcReceivedSdmTab $receivedTab = null, ?CmcVerificationSdmTab $verificationTab = null): LengthAwarePaginator
    {
        return $this->memos->paginateFor($user, $filters, $pendingStage, $category, $receivedTab, $verificationTab);
    }

    public function transferredMemoDetails(Collection $memos, User $sender): Collection
    {
        return $memos->mapWithKeys(function (ServiceDeficiencyMemo $memo) use ($sender): array {
            $handover = $memo->handovers->last(fn (AuditLog $entry): bool => $entry->actor_id === $sender->id);
            $prefix = $handover->event === 'memo.station_manager.handed_over' ? 'station_manager' : 'line_manager';

            return [$memo->id => [
                'name' => $handover->after_values[$prefix.'_name'] ?? null,
                'employee_number' => $handover->after_values[$prefix.'_employee_number'] ?? null,
                'received_at' => isset($handover->after_values['received_at'])
                    ? CarbonImmutable::parse($handover->after_values['received_at'])
                    : $this->handoverReceivedAt($memo, $sender, $prefix, $handover),
                'sent_at' => $handover->created_at,
            ]];
        });
    }

    private function handoverReceivedAt(ServiceDeficiencyMemo $memo, User $sender, string $prefix, ?AuditLog $sent = null): ?\DateTimeInterface
    {
        $received = $memo->handovers->last(fn (AuditLog $entry): bool => $entry->event === 'memo.'.$prefix.'.handed_over'
            && ($entry->after_values[$prefix.'_id'] ?? null) === $sender->id
            && ($sent === null || $entry->id < $sent->id));
        $forwardedAt = $prefix === 'line_manager' ? $memo->latestStationManagerHandoff?->created_at : null;

        if ($forwardedAt !== null && ($sent === null || $forwardedAt <= $sent->created_at)
            && ($received === null || $forwardedAt > $received->created_at)) {
            return $forwardedAt;
        }

        return $received?->created_at ?? $memo->submitted_at;
    }

    private function recordHandoverOpen(ServiceDeficiencyMemo $memo, User $user): void
    {
        $this->memos->loadHandoverHistory($memo);
        $handover = $memo->unreadHandoverFor($user);

        if ($handover !== null) {
            $this->audit->record($memo, $user, 'memo.handover.opened', [], ['handover_id' => $handover->id]);
        }
    }

    /**
     * @param  array<string, int|string>  $filters
     * @return array<string, Collection<int, string>>
     */
    public function operatorFilterOptionsFor(User $user, array $filters = [], ?WorkflowStage $pendingStage = null, ?string $category = null, ?AmCmcReceivedSdmTab $receivedTab = null, ?CmcVerificationSdmTab $verificationTab = null): array
    {
        return $this->memos->operatorFilterOptionsFor($user, $filters, $pendingStage, $category, $receivedTab, $verificationTab);
    }

    public function assessmentFilterOptionsFor(User $user, array $filters = [], ?WorkflowStage $pendingStage = null, ?string $category = null, ?AmCmcReceivedSdmTab $receivedTab = null, ?CmcVerificationSdmTab $verificationTab = null): array
    {
        return $this->memos->assessmentFilterOptionsFor($user, $filters, $pendingStage, $category, $receivedTab, $verificationTab);
    }

    /**
     * @param  array<string, int|string>  $filters
     */
    public function paginateSubmittedBy(User $user, array $filters = [], ?string $category = null): LengthAwarePaginator
    {
        return $this->memos->paginateSubmittedBy($user, $filters, $category);
    }

    public function paginateDraftsBy(User $user, array $filters = []): LengthAwarePaginator
    {
        return $this->memos->paginateDraftsBy($user, $filters);
    }

    public function countDraftsBy(User $user): int
    {
        return $this->memos->countDraftsBy($user);
    }

    public function showStaffRecallWarning(ServiceDeficiencyMemo $memo, User $viewer): bool
    {
        if (! $viewer->hasAnyRole([UserRole::CmcStaff->value, UserRole::CmcTeamLead->value])
            || ! $memo->contractor_id || blank($memo->employee_number)) {
            return false;
        }

        return $this->memos->staffHasApprovedRecall($memo);
    }

    /** @return array<string, array{memos: Collection, total: int}> */
    public function pendingByStage(int $limit = 5, ?string $serialNumber = null): array
    {
        return $this->memos->pendingByStage($limit, $serialNumber);
    }

    /** @return array<string, array{memos: Collection, total: int}> */
    public function pendingByWorkflowStep(int $limit = 5, ?string $serialNumber = null): array
    {
        return $this->memos->pendingByWorkflowStep($limit, $serialNumber);
    }

    public function pendingActionCount(User $user): int
    {
        return $this->memos->pendingActionCount($user);
    }

    /** @return array<string, int> */
    public function unreadCountsFor(User $user): array
    {
        return $user->hasAnyRole([UserRole::StationManager, UserRole::AssistantManager])
            ? $this->memos->unreadCountsFor($user) : [];
    }

    private function recordInboxOpen(ServiceDeficiencyMemo $memo, User $user): void
    {
        if ($this->memos->isUnreadFor($memo, $user)) {
            $this->audit->record($memo, $user, 'memo.inbox.opened');
        }
    }

    /** @return array{total: int, urgent: int, reverted?: int} */
    public function pendingActionSummary(User $user): array
    {
        return $this->memos->pendingActionSummary($user);
    }

    /** @return Collection<int, ServiceDeficiencyMemo> */
    public function urgentPendingFor(User $user, int $limit = 10): Collection
    {
        return $this->memos->urgentPendingFor($user, $limit);
    }

    public function createDraft(User $user, array $data): ServiceDeficiencyMemo
    {
        return $this->persist(null, $user, $data, false);
    }

    public function createSubmitted(User $user, array $data): ServiceDeficiencyMemo
    {
        try {
            $this->resolveSubmissionAssignments(
                $user,
                $data,
            );
        } catch (ValidationException $exception) {
            $this->createDraft($user, $data);
            throw $exception;
        }

        return $this->persist(null, $user, $data, true);
    }

    public function updateDraft(ServiceDeficiencyMemo $memo, User $user, array $data): ServiceDeficiencyMemo
    {
        return $this->persist($memo, $user, $data, false);
    }

    public function updateRemarks(ServiceDeficiencyMemo $memo, User $user, ?string $remarks): void
    {
        DB::transaction(function () use ($memo, $user, $remarks): void {
            $memo = $this->memos->findForUpdate($memo->id);
            Gate::forUser($user)->authorize('updateRemarks', $memo);

            $this->markStationManagerOpenedIfPending($memo, $user);
            $previousRemarks = $memo->sm_remarks;
            if ($previousRemarks === $remarks) {
                return;
            }

            $this->memos->update($memo, ['sm_remarks' => $remarks, 'updated_by' => $user->id]);
            $this->audit->record($memo, $user, 'memo.station_manager.edited',
                ['sm_remarks' => $previousRemarks],
                ['sm_remarks' => $remarks],
            );
        });
    }

    public function markUrgent(ServiceDeficiencyMemo $memo, User $user): void
    {
        $gate = Gate::forUser($user);

        DB::transaction(function () use ($memo, $user, $gate): void {
            $lockedMemo = $this->memos->findForUpdate($memo->id);
            $gate->authorize('markUrgent', $lockedMemo);
            $gate->authorize('view', $lockedMemo);

            if ($lockedMemo->is_urgent) {
                return;
            }

            $this->memos->update($lockedMemo, ['is_urgent' => true, 'updated_by' => $user->id]);
            $this->audit->record($lockedMemo, $user, 'memo.marked_urgent', ['is_urgent' => false], ['is_urgent' => true]);
        });
    }

    public function recordStationManagerOpen(ServiceDeficiencyMemo $memo, User $user): ServiceDeficiencyMemo
    {
        if (! $user->is_enabled || ! $user->hasRole(UserRole::StationManager->value) || $memo->submitted_at === null) {
            return $memo;
        }

        return DB::transaction(function () use ($memo, $user): ServiceDeficiencyMemo {
            $lockedMemo = $this->memos->findForUpdate($memo->id);

            $this->recordInboxOpen($lockedMemo, $user);
            $this->markStationManagerOpenedIfPending($lockedMemo, $user);
            $this->recordHandoverOpen($lockedMemo, $user);

            return $lockedMemo;
        });
    }

    public function recordLineManagerOpen(ServiceDeficiencyMemo $memo, User $user): ServiceDeficiencyMemo
    {
        if (! $user->is_enabled || ! $user->hasRole(UserRole::AssistantManager->value) || $memo->submitted_at === null) {
            return $memo;
        }

        return DB::transaction(function () use ($memo, $user): ServiceDeficiencyMemo {
            $lockedMemo = $this->memos->findForUpdate($memo->id);

            $this->recordInboxOpen($lockedMemo, $user);

            if ($lockedMemo->line_manager_opened_at === null && Gate::forUser($user)->allows('handoverLineManager', $lockedMemo)) {
                $this->memos->markOpenedByLineManager($lockedMemo);
                $this->audit->record($lockedMemo, $user, 'memo.line_manager.opened', [
                    'line_manager_opened_at' => null,
                ], [
                    'line_manager_opened_at' => $lockedMemo->line_manager_opened_at->toIso8601String(),
                ]);
            }

            $this->recordHandoverOpen($lockedMemo, $user);

            return $lockedMemo;
        });
    }

    private function markStationManagerOpenedIfPending(ServiceDeficiencyMemo $memo, User $user): void
    {
        if ($memo->station_manager_opened_at !== null || ! $this->isPendingWithStationManager($memo, $user)) {
            return;
        }

        $this->memos->markOpenedByStationManager($memo);
        $this->audit->record($memo, $user, 'memo.station_manager.opened', [
            'station_manager_opened_at' => null,
        ], [
            'station_manager_opened_at' => $memo->station_manager_opened_at->toIso8601String(),
        ]);
    }

    public function submit(ServiceDeficiencyMemo $memo, User $user, array $data): ServiceDeficiencyMemo
    {
        $this->resolveSubmissionAssignments(
            $user,
            $data,
        );

        return $this->persist($memo, $user, $data, true);
    }

    public function deleteAttachment(MemoAttachment $attachment, User $actor): void
    {
        DB::transaction(function () use ($attachment, $actor): void {
            $memo = $this->memos->findForUpdate($attachment->memo_id);
            Gate::forUser($actor)->authorize('update', $memo);

            $attachment->delete();
        });
        Storage::disk('local')->delete($attachment->storage_path);
    }

    /** @param list<UploadedFile> $files */
    public function uploadAttachments(ServiceDeficiencyMemo $memo, User $actor, array $files): void
    {
        $storedPaths = [];

        try {
            DB::transaction(function () use ($memo, $actor, $files, &$storedPaths): void {
                $memo = $this->memos->findForUpdate($memo->id);
                Gate::forUser($actor)->authorize('uploadAttachments', $memo);

                if ($this->memos->countAttachments($memo) + count($files) > 5) {
                    throw ValidationException::withMessages([
                        'attachments' => 'A memo can contain no more than five attachments.',
                    ]);
                }

                $attachmentIds = [];
                foreach ($files as $file) {
                    $path = $file->store("sdm-memos/{$memo->id}/line-review", 'local');
                    if ($path === false) {
                        throw ValidationException::withMessages([
                            'attachments' => 'The documents could not be stored. Please try again.',
                        ]);
                    }
                    $storedPaths[] = $path;
                    $attachment = $this->memos->createAttachment($memo, [
                        'original_name' => $file->getClientOriginalName(),
                        'storage_path' => $path,
                        'mime_type' => $file->getMimeType(),
                        'size_bytes' => $file->getSize(),
                        'uploaded_by' => $actor->id,
                        'origin_role' => UserRole::AssistantManager->value,
                    ]);
                    $attachmentIds[] = $attachment->id;
                }

                $this->audit->record($memo, $actor, 'memo.attachments.uploaded', [], [
                    'attachment_ids' => $attachmentIds,
                ]);
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($storedPaths);
            throw $exception;
        }
    }

    public function deleteDraft(ServiceDeficiencyMemo $memo): void
    {
        DB::transaction(fn () => $this->memos->forceDelete($memo));
        Storage::disk('local')->deleteDirectory('sdm-memos/'.$memo->id);
    }

    private function persist(?ServiceDeficiencyMemo $memo, User $user, array $data, bool $submit): ServiceDeficiencyMemo
    {
        $data = $this->outsourcedStaff->resolveMemoStaff($data);
        $storedPaths = [];

        try {
            return DB::transaction(function () use ($memo, $user, $data, $submit, &$storedPaths): ServiceDeficiencyMemo {
                if ($memo !== null && ! $submit) {
                    $memo = $this->memos->findForUpdate($memo->id);
                    Gate::forUser($user)->authorize('update', $memo);
                }

                $isStationManagerEdit = $memo !== null
                    && $memo->submitted_at !== null
                    && $user->hasRole(UserRole::StationManager->value);
                if ($isStationManagerEdit) {
                    $this->markStationManagerOpenedIfPending($memo, $user);
                    if ($memo->wasCreatedByStationController()) {
                        foreach ($memo->deficiencies->whereNotNull('remarks') as $deficiency) {
                            $data['deficiency_remarks'][$deficiency->type->value] = $deficiency->remarks;
                        }
                        if (is_array($data['cash_check'] ?? null)) {
                            $data['cash_check']['remarks'] = $memo->cashCheck?->remarks;
                        }
                    }
                }
                $beforeAuditValues = $isStationManagerEdit ? $this->auditValues($memo) : [];
                if ($memo !== null && ! $isStationManagerEdit) {
                    $previousSections = $this->auditValues($memo);
                    $beforeAuditValues['cash_check'] = $previousSections['cash_check'];
                    $beforeAuditValues['deficiencies'] = $previousSections['deficiencies'];
                }
                $stationId = $this->submissionStationId($user, $data, $memo);
                $station = Station::query()->with(['metroLine', 'lineSection'])->whereKey($stationId)->where('is_active', true)->firstOrFail();
                abort_unless($station->metroLine?->is_active, 422, 'Your station must be assigned to an active line.');
                $contractor = filled($data['contractor_id'] ?? null) ? Contractor::query()->whereKey($data['contractor_id'])->firstOrFail() : null;
                $isAft = $user->hasRole(UserRole::Aft->value);
                $contract = $submit ? $this->resolveContract($data, true, $station->id, $isAft || $user->hasRole(UserRole::CmcStaff->value)) : $memo?->serviceContract;
                $issuedAt = CarbonImmutable::now();
                $preserveLocation = $memo !== null && $memo->station_id === $station->id;
                $lineCode = $preserveLocation ? $memo->line_code : $station->operationalLineCode();
                $lineName = $preserveLocation ? $memo->line_name : $station->operationalLineName();

                $attributes = [
                    'service_type' => $data['service_type'],
                    'serial_number' => $submit
                        ? $this->generateSerialNumber($lineCode, $station->code, SdmType::from($data['service_type']), $issuedAt)
                        : $memo?->serial_number,
                    'is_urgent' => $data['is_urgent'] ?? $memo?->is_urgent ?? false,
                    'station_id' => $station->id,
                    'station_name' => $preserveLocation ? $memo->station_name : $station->name,
                    'line_name' => $lineName,
                    'line_code' => $lineCode,
                    'contractor_id' => $contractor?->id,
                    'service_contract_id' => $contract?->id,
                    'contractor_name' => $contractor?->name,
                    'staff_name' => $data['staff_name'] ?? null,
                    'employee_number' => $data['employee_number'] ?? null,
                    'incident_date' => filled($data['incident_date'] ?? null) ? CarbonImmutable::createFromFormat('Y-m-d', $data['incident_date'])->toDateString() : null,
                    'incident_time' => $data['incident_time'] ?? null,
                    'station_record_brief_remarks' => $isStationManagerEdit && $memo->wasCreatedByStationController()
                        ? $memo->station_record_brief_remarks
                        : Arr::get($data, 'station_record_brief_remarks', $memo?->station_record_brief_remarks),
                    'updated_by' => $user->id,
                ];

                if ($memo !== null && array_key_exists('sm_remarks', $data)) {
                    Gate::forUser($user)->authorize('updateRemarks', $memo);
                    $attributes['sm_remarks'] = $data['sm_remarks'];
                }

                if ($submit) {
                    $attributes['status'] = $contract ? MemoStatus::AwaitingStationManager->value : MemoStatus::Submitted->value;
                    $attributes['workflow_version'] = $contract ? 2 : 1;
                    $attributes['current_stage'] = $contract ? null : WorkflowStage::StationManager->value;
                    $attributes['submitted_at'] = $issuedAt;
                }

                if ($memo === null) {
                    $attributes['created_by'] = $user->id;
                    $attributes['created_by_station_controller'] = $user->isStationController();
                    $memo = $this->memos->create($attributes);
                } else {
                    $memo = $this->memos->update($memo, $attributes);
                }

                $this->syncSections($memo, $data);
                $this->syncStaffAcknowledgement($memo, $data, $storedPaths);
                if ($submit && $contract && $memo->workflowSteps()->doesntExist()) {
                    $this->createWorkflowRoute($memo, $user, $contract, $data);
                } elseif ($submit && ! $contract && $memo->approvals()->doesntExist()) {
                    $this->createApprovalRoute($memo, $user, $data);
                }
                foreach (Arr::wrap($data['attachments'] ?? []) as $file) {
                    if ($file instanceof UploadedFile) {
                        $path = $file->store('sdm-memos/'.$memo->id, 'local');
                        $storedPaths[] = $path;
                        $memo->attachments()->create([
                            'original_name' => $file->getClientOriginalName(),
                            'storage_path' => $path,
                            'mime_type' => $file->getMimeType(),
                            'size_bytes' => $file->getSize(),
                            'uploaded_by' => $user->id,
                            'origin_role' => $user->roles->first()?->name,
                        ]);
                    }
                }

                $auditEvent = $isStationManagerEdit
                    ? 'memo.station_manager.edited'
                    : ($submit ? 'memo.submitted' : ($memo->wasRecentlyCreated ? 'memo.created' : 'memo.updated'));
                $sectionAuditValues = $this->auditValues($memo);
                $afterAuditValues = $isStationManagerEdit ? $sectionAuditValues : [
                    'status' => $memo->status->value,
                    'service_type' => $memo->service_type->value,
                    'serial_number' => $memo->serial_number,
                    'is_urgent' => $memo->is_urgent,
                    'contractor_id' => $memo->contractor_id,
                    'service_contract_id' => $memo->service_contract_id,
                    'station_id' => $memo->station_id,
                    'incident_time' => $memo->incident_time,
                    'cash_check' => $sectionAuditValues['cash_check'],
                    'deficiencies' => $sectionAuditValues['deficiencies'],
                ];
                $this->audit->record($memo, $user, $auditEvent, $beforeAuditValues, $afterAuditValues);

                return $memo->load(['deficiencies.lateReporting', 'publicComplaint.station', 'cashCheck', 'attachments', 'staffAcknowledgement', 'currentWorkflowStep']);
            });
        } catch (Throwable $exception) {
            Storage::disk('local')->delete($storedPaths);
            throw $exception;
        }
    }

    private function generateSerialNumber(string $lineCode, string $stationCode, SdmType $serviceType, CarbonImmutable $issuedAt): string
    {
        $period = $issuedAt->format('Y-m');
        $sequence = $this->memos->nextSerialSequence($period);

        return implode('/', [
            LineCode::display($lineCode),
            $stationCode,
            $serviceType->code(),
            $issuedAt->format('Y/m'),
            str_pad((string) $sequence, 2, '0', STR_PAD_LEFT),
        ]);
    }

    private function createApprovalRoute(ServiceDeficiencyMemo $memo, User $creator, array $data): void
    {
        $assignees = $this->resolveSubmissionAssignments($creator, $data);

        foreach (WorkflowStage::cases() as $stage) {
            $assignee = $assignees[$stage->value];
            $attributes = [
                'role' => $stage->value,
                'sequence' => $stage->sequence(),
                'assigned_to' => $assignee?->id,
                'assigned_name' => $assignee?->name,
                'assigned_employee_number' => $assignee?->employee_number,
                'decision' => 'pending',
            ];

            if ($stage === WorkflowStage::StationManager && $creator->hasRole(UserRole::StationManager->value)) {
                $attributes = [...$attributes,
                    'decision' => 'approved',
                    'acted_by' => $creator->id,
                    'signer_name' => $creator->name,
                    'signer_employee_number' => $creator->employee_number,
                    'acted_at' => now(),
                    'remarks' => 'Station Manager issued and signed the SDM.',
                ];
            }

            $memo->approvals()->create($attributes);
        }

        if ($creator->hasRole(UserRole::StationManager->value)) {
            $memo->update([
                'status' => MemoStatus::UnderReview->value,
                'current_stage' => WorkflowStage::LineManager->value,
            ]);
        }
    }

    public function reassignStationManager(ServiceDeficiencyMemo $memo, User $actor, string $employeeNumber): ServiceDeficiencyMemo
    {
        return DB::transaction(function () use ($memo, $actor, $employeeNumber): ServiceDeficiencyMemo {
            $lockedMemo = ServiceDeficiencyMemo::query()->whereKey($memo->id)->lockForUpdate()->firstOrFail();
            $stationManager = $this->users->findEnabledForRoleByEmployeeNumber(
                UserRole::StationManager->value,
                $employeeNumber,
            );

            if (! $stationManager) {
                throw ValidationException::withMessages([
                    'station_manager_employee_number' => 'Enter the employee number of an enabled Station Manager.',
                ]);
            }

            $assignment = $lockedMemo->workflow_version >= 2
                ? $lockedMemo->workflowSteps()
                    ->whereKey($lockedMemo->current_workflow_step_id)
                    ->where('stage', WorkflowStepType::StationManager->value)
                    ->where('decision', 'pending')
                    ->lockForUpdate()
                    ->first()
                : $lockedMemo->approvals()
                    ->where('role', WorkflowStage::StationManager->value)
                    ->where('decision', 'pending')
                    ->lockForUpdate()
                    ->first();

            $isAwaitingStationManager = $lockedMemo->workflow_version >= 2
                ? $lockedMemo->status === MemoStatus::AwaitingStationManager
                : $lockedMemo->status === MemoStatus::Submitted
                    && $lockedMemo->current_stage === WorkflowStage::StationManager;

            $isAssignedStationManager = $actor->is_enabled
                && $actor->hasRole(UserRole::StationManager->value)
                && $assignment?->assigned_to === $actor->id;

            if (! $lockedMemo->submitted_at
                || ! $isAwaitingStationManager
                || ! $assignment
                || (! $isAssignedStationManager && $lockedMemo->station_manager_opened_at !== null)) {
                throw ValidationException::withMessages([
                    'station_manager_employee_number' => 'The Station Manager can no longer be changed for this SDM.',
                ]);
            }

            if ($assignment->assigned_to === $stationManager->id) {
                throw ValidationException::withMessages([
                    'station_manager_employee_number' => 'Select a different Station Manager.',
                ]);
            }

            $before = [
                'station_manager_id' => $assignment->assigned_to,
                'station_manager_name' => $assignment->assigned_name,
                'station_manager_employee_number' => $assignment->assigned_employee_number,
            ];

            $this->memos->loadHandoverHistory($lockedMemo);
            $receivedAt = $this->handoverReceivedAt($lockedMemo, $actor, 'station_manager');

            $assignment->update([
                'assigned_to' => $stationManager->id,
                'assigned_name' => $stationManager->name,
                'assigned_employee_number' => $stationManager->employee_number,
                'assignment_source' => $isAssignedStationManager ? 'handover' : 'workflow',
            ]);

            $this->audit->record($lockedMemo, $actor, $isAssignedStationManager
                ? 'memo.station_manager.handed_over'
                : 'memo.station_manager.reassigned', $before, [
                    'station_manager_id' => $stationManager->id,
                    'station_manager_name' => $stationManager->name,
                    'station_manager_employee_number' => $stationManager->employee_number,
                    ...($isAssignedStationManager ? ['received_at' => $receivedAt?->format(DATE_ATOM)] : []),
                ]);

            return $lockedMemo->refresh();
        });
    }

    /** @param list<int> $memoIds */
    public function bulkHandoverLineManager(User $actor, array $memoIds, string $employeeNumber): int
    {
        Gate::forUser($actor)->authorize('bulkHandoverLineManager', ServiceDeficiencyMemo::class);

        return DB::transaction(function () use ($actor, $memoIds, $employeeNumber): int {
            $memos = $this->memos->bulkLineManagerHandoverMemos($memoIds);

            if ($memos->isEmpty()
                || $memos->count() !== count($memoIds)
                || $memos->contains(fn (ServiceDeficiencyMemo $memo): bool => Gate::forUser($actor)->denies('handoverLineManager', $memo))) {
                throw ValidationException::withMessages([
                    'memo_ids' => 'One or more selected SDMs can no longer be handed over. Refresh the list and select again.',
                ]);
            }

            $lineManager = $this->lineManagerHandoverRecipient($employeeNumber);
            if ($lineManager->id === $actor->id) {
                throw ValidationException::withMessages([
                    'line_manager_employee_number' => 'Select a different AM/Manager (Line).',
                ]);
            }

            foreach ($memos as $memo) {
                $assignment = $memo->workflow_version >= 2 ? $memo->currentWorkflowStep : $memo->lineManagerApproval;
                $this->recordLineManagerHandover($memo, $actor, $lineManager, $assignment);
            }

            return $memos->count();
        });
    }

    public function handoverLineManager(ServiceDeficiencyMemo $memo, User $actor, string $employeeNumber): ServiceDeficiencyMemo
    {
        return DB::transaction(function () use ($memo, $actor, $employeeNumber): ServiceDeficiencyMemo {
            $lockedMemo = $this->memos->findForUpdate($memo->id);
            $lineManager = $this->lineManagerHandoverRecipient($employeeNumber);

            $assignment = $lockedMemo->workflow_version >= 2
                ? $lockedMemo->workflowSteps()
                    ->whereKey($lockedMemo->current_workflow_step_id)
                    ->where('stage', WorkflowStepType::LineReview->value)
                    ->where('decision', 'pending')
                    ->lockForUpdate()
                    ->first()
                : $lockedMemo->approvals()
                    ->where('role', WorkflowStage::LineManager->value)
                    ->where('decision', 'pending')
                    ->lockForUpdate()
                    ->first();

            $isAwaitingLineManager = $lockedMemo->workflow_version >= 2
                ? $lockedMemo->status === MemoStatus::LineReview
                : $lockedMemo->status === MemoStatus::UnderReview
                    && $lockedMemo->current_stage === WorkflowStage::LineManager;

            $isAssignedLineManager = $actor->is_enabled
                && $actor->hasRole(UserRole::AssistantManager->value)
                && $assignment?->assigned_to === $actor->id;

            if (! $isAwaitingLineManager || ! $assignment || ! $isAssignedLineManager) {
                throw ValidationException::withMessages([
                    'line_manager_employee_number' => 'This SDM can no longer be handed over by this AM/Manager (Line).',
                ]);
            }

            if ($assignment->assigned_to === $lineManager->id) {
                throw ValidationException::withMessages([
                    'line_manager_employee_number' => 'Select a different AM/Manager (Line).',
                ]);
            }

            $this->recordLineManagerHandover($lockedMemo, $actor, $lineManager, $assignment);

            return $lockedMemo->refresh();
        });
    }

    private function lineManagerHandoverRecipient(string $employeeNumber): User
    {
        $lineManager = $this->users->findEnabledForRoleByEmployeeNumber(UserRole::AssistantManager->value, $employeeNumber);

        if (! $lineManager) {
            throw ValidationException::withMessages([
                'line_manager_employee_number' => 'Enter the employee number of an enabled AM/Manager (Line).',
            ]);
        }

        return $lineManager;
    }

    private function recordLineManagerHandover(ServiceDeficiencyMemo $memo, User $actor, User $lineManager, MemoApproval|MemoWorkflowStep $assignment): void
    {
        $this->memos->loadHandoverHistory($memo);
        $receivedAt = $this->handoverReceivedAt($memo, $actor, 'line_manager');
        $before = [
            'line_manager_id' => $assignment->assigned_to,
            'line_manager_name' => $assignment->assigned_name,
            'line_manager_employee_number' => $assignment->assigned_employee_number,
        ];

        $this->memos->handoverLineManagerAssignment($assignment, $lineManager);

        $this->audit->record($memo, $actor, 'memo.line_manager.handed_over', $before, [
            'line_manager_id' => $lineManager->id,
            'line_manager_name' => $lineManager->name,
            'line_manager_employee_number' => $lineManager->employee_number,
            'received_at' => $receivedAt?->format(DATE_ATOM),
        ]);
    }

    private function resolveContract(array $data, bool $submit, int $stationId, bool $forceContract = false): ?ServiceContract
    {
        if (! $submit || (! $forceContract && ! config('sdm.require_contract_workflow'))) {
            return null;
        }

        $incidentDate = CarbonImmutable::createFromFormat('Y-m-d', $data['incident_date'])->toDateString();
        $contracts = $this->contracts->matchingForMemo(
            (int) $data['contractor_id'],
            SdmType::from($data['service_type']),
            $incidentDate,
            $stationId,
            lock: true,
        );

        if ($contracts->count() !== 1) {
            throw ValidationException::withMessages([
                'contractor_id' => $contracts->isEmpty()
                    ? 'No active published contract matches this contractor, service type, and incident date.'
                    : 'More than one active contract matches these details. Ask an administrator to correct the contract dates.',
            ]);
        }

        return $contracts->first();
    }

    private function createWorkflowRoute(ServiceDeficiencyMemo $memo, User $creator, ServiceContract $contract, array $data): void
    {
        $isCmcStaff = $creator->hasRole(UserRole::CmcStaff->value);
        $legacyAssignments = $this->resolveSubmissionAssignments($creator, $data);
        $cmcTeamLeads = $this->users->enabledForRole(UserRole::CmcTeamLead->value);
        if ($cmcTeamLeads->count() !== 1) {
            throw ValidationException::withMessages([
                'contractor_id' => 'Exactly one enabled CMC SM must be configured before an SDM can be submitted.',
            ]);
        }
        $cmcTeamLead = $cmcTeamLeads->sole();

        $assignments = [
            WorkflowStepType::StationManager->value => $legacyAssignments[WorkflowStage::StationManager->value],
            WorkflowStepType::LineReview->value => $legacyAssignments[WorkflowStage::LineManager->value],
            WorkflowStepType::AmCmcToScrutiny->value => $legacyAssignments[WorkflowStage::OperationsManager->value],
            WorkflowStepType::CmcAssignment->value => $cmcTeamLead,
            WorkflowStepType::CmcAssessment->value => $isCmcStaff ? $creator : null,
            WorkflowStepType::CmcVerification->value => $cmcTeamLead,
            WorkflowStepType::AmCmcToDgm->value => $legacyAssignments[WorkflowStage::OperationsManager->value],
            WorkflowStepType::DgmApproval->value => $legacyAssignments[WorkflowStage::DeputyGeneralManager->value],
        ];

        $isAft = $creator->hasRole(UserRole::Aft->value);
        if ($isAft) {
            $assignments[WorkflowStepType::DgmAftReview->value] = $this->resolveDefaultAssignee(UserRole::DgmAft, 'Dy. HOD/AFT');
            $assignments[WorkflowStepType::DgmCmcToReview->value] = $legacyAssignments[WorkflowStage::DeputyGeneralManager->value];
        }
        $stages = match (true) {
            $isCmcStaff => WorkflowStepType::cmcStaffRoute(),
            $isAft => WorkflowStepType::aftRoute(),
            default => WorkflowStepType::generalRoute(),
        };
        $steps = collect($stages)->map(function (WorkflowStepType $stage, int $index) use ($memo, $assignments, $isCmcStaff) {
            $assignee = $assignments[$stage->value];

            return $memo->workflowSteps()->create([
                'round' => 1,
                'sequence' => $index + 1,
                'stage' => $stage->value,
                'role' => $stage->role()->value,
                'assigned_to' => $assignee?->id,
                'assigned_name' => $assignee?->name ?? match ($stage) {
                    WorkflowStepType::LineReview => 'Awaiting Station Manager forwarding',
                    WorkflowStepType::CmcAssessment => 'Awaiting CMC SM assignment',
                    default => 'Awaiting assignment',
                },
                'assigned_employee_number' => $assignee?->employee_number,
                'decision' => 'pending',
                'metadata' => $isCmcStaff && $stage === WorkflowStepType::CmcAssessment ? ['initiated_by_cmc_staff' => true] : null,
            ]);
        });

        $current = $steps->first();
        if ($isAft) {
            $memo->status = MemoStatus::DgmAftReview;
        }
        if ($isCmcStaff || ($creator->hasRole(UserRole::StationManager->value) && $current->assigned_to === $creator->id)) {
            $current->update([
                'decision' => 'forwarded',
                'acted_by' => $creator->id,
                'actor_name' => $creator->name,
                'actor_employee_number' => $creator->employee_number,
                'acted_at' => now(),
                'remarks' => $isCmcStaff ? 'CMC Staff submitted the SDM.' : 'Station Manager issued and signed the SDM.',
            ]);
            $current = $steps->get(1);
            $memo->status = $isCmcStaff ? MemoStatus::CmcScrutiny : MemoStatus::LineReview;
            if ($isCmcStaff) {
                $memo->cmc_staff_id = $creator->id;
            }
        }

        $memo->current_workflow_step_id = $current->id;
        $memo->save();
    }

    private function syncStaffAcknowledgement(ServiceDeficiencyMemo $memo, array $data, array &$storedPaths): void
    {
        $file = $data['staff_signature'] ?? null;
        $mobile = $data['staff_mobile'] ?? null;
        if (! $file instanceof UploadedFile && blank($mobile)) {
            return;
        }

        $acknowledgement = $memo->staffAcknowledgement;
        if ($file instanceof UploadedFile) {
            $path = $file->store("sdm-memos/{$memo->id}/staff-acknowledgement", 'local');
            $storedPaths[] = $path;
            if ($acknowledgement?->proof_path) {
                Storage::disk('local')->delete($acknowledgement->proof_path);
            }
            $attributes = [
                'mobile_number' => $mobile,
                'method' => 'signature_upload',
                'status' => 'signed',
                'original_name' => $file->getClientOriginalName(),
                'proof_path' => $path,
                'mime_type' => $file->getMimeType(),
                'size_bytes' => $file->getSize(),
                'acknowledged_at' => now(),
            ];
            $memo->staffAcknowledgement()->updateOrCreate([], $attributes);
        } elseif ($acknowledgement && filled($mobile)) {
            $acknowledgement->update(['mobile_number' => $mobile]);
        }
    }

    private function submissionStationId(User $user, array $data, ?ServiceDeficiencyMemo $memo = null): int
    {
        return (int) ($data['station_id'] ?? $memo?->station_id ?? $user->station_id);
    }

    private function isPendingWithStationManager(ServiceDeficiencyMemo $memo, User $user): bool
    {
        if (! $user->is_enabled || ! $user->hasRole(UserRole::StationManager->value)) {
            return false;
        }

        if ($memo->workflow_version >= 2) {
            return $memo->status === MemoStatus::AwaitingStationManager
                && $memo->currentWorkflowStep()
                    ->where('stage', WorkflowStepType::StationManager->value)
                    ->where('assigned_to', $user->id)
                    ->where('decision', 'pending')
                    ->exists();
        }

        return $memo->status === MemoStatus::Submitted
            && $memo->current_stage === WorkflowStage::StationManager
            && $memo->approvals()
                ->where('role', WorkflowStage::StationManager->value)
                ->where('assigned_to', $user->id)
                ->where('decision', 'pending')
                ->exists();
    }

    /** @return array<string, mixed> */
    private function auditValues(ServiceDeficiencyMemo $memo): array
    {
        $memo->load(['deficiencies.lateReporting', 'publicComplaint', 'cashCheck']);

        return [
            'service_type' => $memo->service_type->value,
            'is_urgent' => $memo->is_urgent,
            'contractor_id' => $memo->contractor_id,
            'service_contract_id' => $memo->service_contract_id,
            'station_id' => $memo->station_id,
            'staff_name' => $memo->staff_name,
            'employee_number' => $memo->employee_number,
            'incident_date' => $memo->incident_date?->toDateString(),
            'incident_time' => $memo->incident_time,
            'station_record_brief_remarks' => $memo->station_record_brief_remarks,
            'sm_remarks' => $memo->sm_remarks,
            'deficiencies' => $memo->deficiencies
                ->sortBy(fn ($deficiency): string => $deficiency->type->value)
                ->values()
                ->map(fn ($deficiency): array => [
                    'type' => $deficiency->type->value,
                    'remarks' => $deficiency->remarks,
                    'overcharge_amount' => $deficiency->overcharge_amount,
                    'shortfall_count' => $deficiency->shortfall_count,
                    'number_of_days' => $deficiency->number_of_days,
                    'late_reporting' => $deficiency->lateReporting ? [
                        'booked_shift_from' => $deficiency->lateReporting->booked_shift_from,
                        'booked_shift_to' => $deficiency->lateReporting->booked_shift_to,
                        'actual_reporting_time' => $deficiency->lateReporting->actual_reporting_time,
                    ] : null,
                ])->all(),
            'public_complaint' => $memo->publicComplaint ? [
                'number' => $memo->publicComplaint->complaint_serial_number,
                'station_id' => $memo->publicComplaint->station_id,
            ] : null,
            'cash_check' => $memo->cashCheck ? [
                'tom_ccc_number' => $memo->cashCheck->tom_ccc_number,
                'end_of_shift_receipt_number' => $memo->cashCheck->end_of_shift_receipt_number,
                'checked_at' => $memo->cashCheck->checked_at?->toDateTimeString(),
                'difference_amount' => $memo->cashCheck->difference_amount,
                'excess_amount' => $memo->cashCheck->excess_amount,
                'short_amount' => $memo->cashCheck->short_amount,
                'hidden_cash_amount' => $memo->cashCheck->hidden_cash_amount,
                'checking_official_name' => $memo->cashCheck->checking_official_name,
                'checking_official_designation' => $memo->cashCheck->checking_official_designation,
                'checking_official_employee_number' => $memo->cashCheck->checking_official_employee_number,
                'remarks' => $memo->cashCheck->remarks,
            ] : null,
        ];
    }

    /** @return array<string, User|null> */
    private function resolveSubmissionAssignments(User $user, array $data): array
    {
        if ($user->hasRole(UserRole::CmcStaff->value)) {
            $this->resolveDefaultAssignee(UserRole::CmcTeamLead, 'SM CMC');
        }
        if ($user->hasAnyRole([UserRole::Aft->value, UserRole::CmcStaff->value])) {
            return [
                WorkflowStage::StationManager->value => null,
                WorkflowStage::LineManager->value => null,
                WorkflowStage::OperationsManager->value => $this->resolveDefaultAssignee(UserRole::ManagerOperations, 'AM/Manager CMC'),
                WorkflowStage::DeputyGeneralManager->value => $this->resolveDefaultAssignee(UserRole::DeputyGeneralManager, 'Dy. HOD/CMC'),
            ];
        }
        $isStationManager = $user->hasRole(UserRole::StationManager->value);
        $stationManager = $isStationManager
            ? $user
            : $this->resolveSelectedAssignee(
                UserRole::StationManager,
                $data['station_manager_employee_number'] ?? null,
                'station_manager_employee_number',
                'Enter the employee number of an enabled Station Manager.',
            );
        $lineManager = $isStationManager
            ? $this->resolveSelectedAssignee(
                UserRole::AssistantManager,
                $data['line_manager_employee_number'] ?? null,
                'line_manager_employee_number',
                'Enter the employee number of an enabled Manager/Assistant Manager (O)-Line.',
            )
            : null;

        return [
            WorkflowStage::StationManager->value => $stationManager,
            WorkflowStage::LineManager->value => $lineManager,
            WorkflowStage::OperationsManager->value => $this->resolveDefaultAssignee(UserRole::ManagerOperations, 'AM/Manager CMC'),
            WorkflowStage::DeputyGeneralManager->value => $this->resolveDefaultAssignee(UserRole::DeputyGeneralManager, 'Dy. HOD/CMC'),
        ];
    }

    private function resolveSelectedAssignee(UserRole $role, ?string $employeeNumber, string $field, string $message): User
    {
        $assignee = filled($employeeNumber)
            ? $this->users->findEnabledForRoleByEmployeeNumber($role->value, $employeeNumber)
            : null;

        if (! $assignee) {
            throw ValidationException::withMessages([$field => $message]);
        }

        return $assignee;
    }

    private function resolveDefaultAssignee(UserRole $role, string $label): User
    {
        $assignees = $this->users->enabledForRole($role->value);

        if ($assignees->count() !== 1) {
            throw ValidationException::withMessages([
                'workflow' => "Exactly one enabled {$label} must be configured before an SDM can be submitted.",
            ]);
        }

        return $assignees->sole();
    }

    private function syncSections(ServiceDeficiencyMemo $memo, array $data): void
    {
        $existingDeficiencies = $memo->deficiencies()->get()
            ->keyBy(fn ($deficiency): string => $deficiency->type->value);
        $remarks = $data['deficiency_remarks'] ?? [];
        $memo->deficiencies()->delete();
        foreach ($data['deficiencies'] ?? [] as $type) {
            $deficiency = $memo->deficiencies()->create([
                'type' => $type,
                'remarks' => Arr::get($remarks, $type, $existingDeficiencies->get($type)?->remarks),
                'overcharge_amount' => $type === DeficiencyType::Overcharging->value
                    ? (array_key_exists('overcharge_amount', $data) ? $data['overcharge_amount'] : $existingDeficiencies->get($type)?->overcharge_amount)
                    : null,
                'shortfall_count' => $type === DeficiencyType::ShortDeployment->value
                    ? (array_key_exists('shortfall_count', $data) ? $data['shortfall_count'] : $existingDeficiencies->get($type)?->shortfall_count)
                    : null,
                'number_of_days' => $type === DeficiencyType::ShortDeployment->value
                    ? (array_key_exists('number_of_days', $data) ? $data['number_of_days'] : $existingDeficiencies->get($type)?->number_of_days)
                    : null,
            ]);
            if ($type === DeficiencyType::LateReporting->value && filled($data['late_reporting'] ?? null)) {
                $deficiency->lateReporting()->create($data['late_reporting']);
            }
        }

        $complaintNumber = $data['public_complaint']['number'] ?? null;
        if (filled($complaintNumber)) {
            $complaintStation = Station::query()->findOrFail($data['public_complaint']['station_id']);
            $complaint = $memo->publicComplaint()->firstOrNew();
            if ($complaint->complaint_serial_number !== $complaintNumber || $complaint->station_id !== $complaintStation->id) {
                $complaint->remarks = null;
            }
            $complaint->fill([
                'complaint_serial_number' => $complaintNumber,
                'station_id' => $complaintStation->id,
                'station_name' => $complaintStation->name,
            ])->save();
        } else {
            $memo->publicComplaint()->delete();
        }

        $memo->cashCheck()->delete();
        $cashSelected = in_array(DeficiencyType::CashCheck->value, $data['deficiencies'] ?? [], true);
        if (SdmType::from($data['service_type']) === SdmType::Ticketing && $cashSelected) {
            $cashCheck = $data['cash_check'] ?? [];
            $cash = Arr::except($cashCheck, ['check_date', 'check_time', 'excess_amount', 'short_amount', 'amount_type', 'amount']);
            if (array_key_exists('amount', $cashCheck) || array_key_exists('amount_type', $cashCheck)) {
                $amount = $cashCheck['amount'] ?? null;
                $cash['difference_amount'] = filled($amount)
                    ? (($cashCheck['amount_type'] ?? null) === 'short' ? -(float) $amount : $amount)
                    : null;
            } elseif (array_key_exists('excess_amount', $cashCheck) || array_key_exists('short_amount', $cashCheck)) {
                $excess = $cashCheck['excess_amount'] ?? null;
                $short = $cashCheck['short_amount'] ?? null;
                $cash['difference_amount'] = (float) $short > 0
                    ? -(float) $short
                    : (filled($excess) ? $excess : (filled($short) ? 0 : null));
            }
            $checkDate = $data['cash_check']['check_date'] ?? null;
            $checkTime = $data['cash_check']['check_time'] ?? null;
            $cash['checked_at'] = filled($checkDate) && filled($checkTime)
                ? CarbonImmutable::createFromFormat('Y-m-d H:i', "{$checkDate} {$checkTime}")
                : null;
            $memo->cashCheck()->create($cash);
        }
    }
}
