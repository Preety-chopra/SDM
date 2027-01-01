<?php

namespace App\Contracts\Repositories;

use App\Enums\AmCmcReceivedSdmTab;
use App\Enums\CmcVerificationSdmTab;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Models\AuditLog;
use App\Models\MemoApproval;
use App\Models\MemoAssessment;
use App\Models\MemoAttachment;
use App\Models\MemoWorkflowStep;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface ServiceDeficiencyMemoRepositoryInterface
{
    /** @return array<string, int> */
    public function unreadCountsFor(User $user): array;

    public function isUnreadFor(ServiceDeficiencyMemo $memo, User $user): bool;

    public function countAttachments(ServiceDeficiencyMemo $memo): int;

    /** @param array<string, mixed> $attributes */
    public function createAttachment(ServiceDeficiencyMemo $memo, array $attributes): MemoAttachment;

    /**
     * @param  list<int>  $attachmentIds
     * @param  list<int>  $approvalAttachmentIds
     */
    public function shareAttachmentsWithLine(ServiceDeficiencyMemo $memo, array $attachmentIds, array $approvalAttachmentIds): void;

    /** @param array<string, int|string> $filters */
    public function paginateFor(User $user, array $filters = [], ?WorkflowStage $pendingStage = null, ?string $category = null, ?AmCmcReceivedSdmTab $receivedTab = null, ?CmcVerificationSdmTab $verificationTab = null): LengthAwarePaginator;

    /**
     * @param  array<string, int|string>  $filters
     * @return array<string, Collection<int, string>>
     */
    public function operatorFilterOptionsFor(User $user, array $filters = [], ?WorkflowStage $pendingStage = null, ?string $category = null, ?AmCmcReceivedSdmTab $receivedTab = null, ?CmcVerificationSdmTab $verificationTab = null): array;

    public function assessmentFilterOptionsFor(User $user, array $filters = [], ?WorkflowStage $pendingStage = null, ?string $category = null, ?AmCmcReceivedSdmTab $receivedTab = null, ?CmcVerificationSdmTab $verificationTab = null): array;

    /**
     * @param  array<string, int|string>  $filters
     * @param  list<int>  $memoIds
     * @return Collection<int, ServiceDeficiencyMemo>
     */
    public function bulkForwardableFor(User $user, WorkflowStepType $stage, array $filters = [], array $memoIds = [], bool $receivedFromLines = false): Collection;

    /**
     * @param  list<int>  $memoIds
     * @return Collection<int, ServiceDeficiencyMemo>
     */
    public function bulkCmcActionableFor(User $user, WorkflowStepType $stage, array $memoIds): Collection;

    /**
     * @param  list<int>  $memoIds
     * @return Collection<int, ServiceDeficiencyMemo>
     */
    public function bulkCmcAssessmentMemos(User $user, array $memoIds): Collection;

    /**
     * @param  list<int>  $memoIds
     * @return Collection<int, ServiceDeficiencyMemo>
     */
    public function bulkLineManagerHandoverMemos(array $memoIds): Collection;

    public function handoverLineManagerAssignment(MemoApproval|MemoWorkflowStep $assignment, User $recipient): void;

    public function loadHandoverHistory(ServiceDeficiencyMemo $memo): void;

    /**
     * @param  array<string, int|string>  $filters
     */
    public function paginateSubmittedBy(User $user, array $filters = [], ?string $category = null): LengthAwarePaginator;

    public function paginateDraftsBy(User $user, array $filters = []): LengthAwarePaginator;

    public function countDraftsBy(User $user): int;

    /** @return array<string, array{memos: Collection, total: int}> */
    public function pendingByStage(int $limit = 5, ?string $serialNumber = null): array;

    /** @return array<string, array{memos: Collection, total: int}> */
    public function pendingByWorkflowStep(int $limit = 5, ?string $serialNumber = null): array;

    public function pendingActionCount(User $user): int;

    /** @return array{total: int, urgent: int, reverted?: int} */
    public function pendingActionSummary(User $user): array;

    /** @return Collection<int, ServiceDeficiencyMemo> */
    public function urgentPendingFor(User $user, int $limit = 10): Collection;

    public function nextSerialSequence(string $period): int;

    /** @return array<string, int> */
    public function goLiveCleanupCounts(): array;

    public function purgeForGoLive(): void;

    public function create(array $attributes): ServiceDeficiencyMemo;

    public function update(ServiceDeficiencyMemo $memo, array $attributes): ServiceDeficiencyMemo;

    public function findForUpdate(int $id): ServiceDeficiencyMemo;

    public function latestCmcAssessmentForUpdate(ServiceDeficiencyMemo $memo): ?MemoAssessment;

    public function firstCmcAssessment(ServiceDeficiencyMemo $memo): ?MemoAssessment;

    public function createAssessment(ServiceDeficiencyMemo $memo, array $attributes, array $items): MemoAssessment;

    public function updateAssessmentStaffAction(MemoAssessment $assessment, string $staffAction): MemoAssessment;

    public function appendDeficiency(ServiceDeficiencyMemo $memo, array $details): void;

    public function attachDeficiencyEvidence(ServiceDeficiencyMemo $memo, array $attributes): void;

    /** @return Collection<int, AuditLog> */
    public function deficiencyEditsAfterAssessment(ServiceDeficiencyMemo $memo, MemoAssessment $assessment): Collection;

    public function staffHasApprovedRecall(ServiceDeficiencyMemo $memo): bool;

    public function findForwardingStationManager(ServiceDeficiencyMemo $memo): ?User;

    public function returnToStationManager(ServiceDeficiencyMemo $memo, User $lineManager, User $stationManager, string $remarks): void;

    public function findForwardingLineManager(ServiceDeficiencyMemo $memo): ?User;

    public function returnToLineManager(ServiceDeficiencyMemo $memo, User $actor, User $lineManager, string $remarks): void;

    public function findForwardingCmcTeamLead(ServiceDeficiencyMemo $memo): ?User;

    public function returnToCmcTeamLead(ServiceDeficiencyMemo $memo, User $actor, User $cmcTeamLead, string $remarks): void;

    public function findVerifyingCmcStaff(ServiceDeficiencyMemo $memo): ?User;

    public function findForwardingCmcManager(ServiceDeficiencyMemo $memo): ?User;

    public function returnFromCmc(ServiceDeficiencyMemo $memo, User $actor, User $recipient, WorkflowStepType $destination, string $remarks): void;

    public function markOpenedByStationManager(ServiceDeficiencyMemo $memo): ServiceDeficiencyMemo;

    public function markOpenedByLineManager(ServiceDeficiencyMemo $memo): ServiceDeficiencyMemo;

    public function forceDelete(ServiceDeficiencyMemo $memo): void;
}
