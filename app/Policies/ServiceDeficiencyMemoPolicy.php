<?php

namespace App\Policies;

use App\Enums\MemoStatus;
use App\Enums\UserPermission;
use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;

class ServiceDeficiencyMemoPolicy
{
    public function before(User $user, string $ability, ServiceDeficiencyMemo|string|null $memo = null): ?bool
    {
        if ($memo instanceof ServiceDeficiencyMemo
            && in_array($memo->status, [
                MemoStatus::PendingPenaltyLetter,
                MemoStatus::ObjectionWindow,
                MemoStatus::PendingDeduction,
                MemoStatus::Closed,
            ], true)
            && ! in_array($ability, ['view', 'viewEmployeeHistory', 'viewPenaltyDocuments', 'manageCmcLifecycle'], true)) {
            return false;
        }

        return null;
    }

    public function viewPenaltyLetterRegister(User $user): bool
    {
        return $user->is_enabled
            && $this->viewAny($user)
            && $user->hasRole(UserRole::CmcStaff)
            && $user->can(UserPermission::ManagePenaltyLetters->value);
    }

    public function viewEmployeeHistory(User $user): bool
    {
        return $user->is_enabled && $user->hasAnyRole([
            UserRole::ManagerOperations->value,
            UserRole::CmcTeamLead->value,
            UserRole::CmcStaff->value,
            UserRole::DeputyGeneralManager->value,
        ]);
    }

    public function viewAny(User $user): bool
    {
        return ! $user->hasRole(UserRole::DgmAft);
    }

    public function create(User $user): bool
    {
        return $user->can(UserPermission::CreateMemos->value);
    }

    public function markUrgent(User $user, ServiceDeficiencyMemo $memo): bool
    {
        return $user->is_enabled
            && $user->can(UserPermission::ActOnRoutedMemos->value)
            && (($user->hasRole(UserRole::StationManager->value) && $memo->line_manager_opened_at === null)
                || ($user->hasRole(UserRole::AssistantManager->value) && $this->isPendingWithLineManager($memo, $user)));
    }

    public function bulkAmCmcAction(User $user): bool
    {
        return $user->is_enabled
            && $user->hasRole(UserRole::ManagerOperations->value)
            && $user->can(UserPermission::ActOnRoutedMemos->value);
    }

    public function bulkCmcAction(User $user): bool
    {
        return $user->is_enabled
            && $user->hasRole(UserRole::CmcTeamLead->value)
            && $user->can(UserPermission::ActOnRoutedMemos->value);
    }

    public function bulkVerify(User $user): bool
    {
        return $user->is_enabled
            && $user->hasRole(UserRole::CmcStaff->value)
            && $user->can(UserPermission::ActOnRoutedMemos->value);
    }

    public function view(User $user, ServiceDeficiencyMemo $memo): bool
    {
        if (! $this->viewAny($user)) {
            return false;
        }

        if ($memo->status === MemoStatus::Draft) {
            return $memo->created_by === $user->id;
        }

        if ($user->hasRole(UserRole::StationManager->value)) {
            return $memo->newQuery()->whereKey($memo->id)->assignedToStationManager($user)->exists();
        }

        if ($user->isStationController()) {
            return $user->can(UserPermission::ViewOwnMemos->value)
                && $memo->created_by === $user->id;
        }

        return true;
    }

    public function viewPenaltyDocuments(User $user, ServiceDeficiencyMemo $memo): bool
    {
        return $this->view($user, $memo)
            && ! $user->isStationController()
            && ! $user->hasAnyRole([UserRole::StationManager, UserRole::AssistantManager]);
    }

    public function act(User $user, ServiceDeficiencyMemo $memo): bool
    {
        if ($user->hasRole(UserRole::AssistantManager->value)
            && ($memo->workflow_version >= 2
                ? $memo->currentWorkflowStep?->stage !== WorkflowStepType::LineReview
                : $memo->current_stage !== WorkflowStage::LineManager)) {
            return false;
        }

        if ($memo->workflow_version === 2) {
            $currentStep = $memo->currentWorkflowStep;

            return $user->is_enabled
                && $user->can(UserPermission::ActOnRoutedMemos->value)
                && $currentStep?->decision === 'pending'
                && $currentStep->assigned_to === $user->id;
        }

        return $user->is_enabled
            && $user->can(UserPermission::ActOnRoutedMemos->value)
            && in_array($memo->status, [MemoStatus::Submitted, MemoStatus::UnderReview], true)
            && $memo->approvals()->where('role', $memo->current_stage?->value)->where('assigned_to', $user->id)->where('decision', 'pending')->exists();
    }

    public function returnToLineManager(User $user, ServiceDeficiencyMemo $memo): bool
    {
        if (! $user->hasRole(UserRole::ManagerOperations->value) || ! $this->act($user, $memo)) {
            return false;
        }

        return $memo->workflow_version < 2
            ? $memo->current_stage === WorkflowStage::OperationsManager
            : in_array($memo->currentWorkflowStep?->stage, [WorkflowStepType::AmCmcToScrutiny, WorkflowStepType::AmCmcToDgm], true)
                && ! $memo->isAftInspection()
                && ! $memo->isCmcStaffInitiated();
    }

    public function returnToCmcManager(User $user, ServiceDeficiencyMemo $memo): bool
    {
        return $this->isPendingWithCmcTeamLead($memo, $user)
            && ! $memo->isCmcStaffInitiated();
    }

    public function returnFromCmc(User $user, ServiceDeficiencyMemo $memo): bool
    {
        return $this->isPendingWithCmcTeamLead($memo, $user)
            && $memo->latestCompletedCmcStaffStep !== null;
    }

    private function isPendingWithCmcTeamLead(ServiceDeficiencyMemo $memo, User $user): bool
    {
        return $memo->workflow_version >= 2
            && $user->hasRole(UserRole::CmcTeamLead->value)
            && ! in_array($memo->status, [MemoStatus::Closed, MemoStatus::Cancelled], true)
            && in_array($memo->currentWorkflowStep?->stage, [
                WorkflowStepType::CmcAssignment, WorkflowStepType::CmcAssessment, WorkflowStepType::CmcVerification,
            ], true)
            && $memo->currentWorkflowStep?->role === UserRole::CmcTeamLead->value
            && $this->act($user, $memo);
    }

    public function returnToCmcTeamLead(User $user, ServiceDeficiencyMemo $memo): bool
    {
        $step = $memo->currentWorkflowStep;

        return $memo->workflow_version >= 2
            && $step?->stage === WorkflowStepType::CmcAssessment
            && $step->role === UserRole::CmcStaff->value
            && $step->assigned_to === $user->id
            && $user->hasRole(UserRole::CmcStaff->value)
            && $this->act($user, $memo)
            && ! $memo->isCmcStaffInitiated();
    }

    public function update(User $user, ServiceDeficiencyMemo $memo): bool
    {
        if ($user->is_enabled
            && $user->hasRole(UserRole::StationManager->value)
            && $user->can(UserPermission::ActOnRoutedMemos->value)
            && ($this->isPendingWithStationManager($memo, $user)
                || $this->isForwardedByStationManagerAndUnopened($memo, $user))) {
            return true;
        }

        return $user->can(UserPermission::UpdateOwnDraftMemos->value)
            && $memo->created_by === $user->id
            && ($memo->status === MemoStatus::Draft
                || ($user->hasRole(UserRole::CmcStaff->value)
                    && $memo->currentWorkflowStep?->stage === WorkflowStepType::CmcAssessment
                    && $this->act($user, $memo)
                    && $memo->isCmcStaffInitiated())
                || (($user->isStationController() || $user->station_id !== null)
                    && $this->isEditableSubmittedMemo($memo)));
    }

    public function updateRemarks(User $user, ServiceDeficiencyMemo $memo): bool
    {
        return $user->is_enabled
            && $user->hasRole(UserRole::StationManager->value)
            && $memo->wasCreatedByStationController()
            && $this->update($user, $memo)
            && $this->view($user, $memo);
    }

    public function submit(User $user, ServiceDeficiencyMemo $memo): bool
    {
        return $user->can(UserPermission::SubmitOwnDraftMemos->value)
            && $memo->created_by === $user->id
            && $memo->status === MemoStatus::Draft;
    }

    public function delete(User $user, ServiceDeficiencyMemo $memo): bool
    {
        return $user->can(UserPermission::UpdateOwnDraftMemos->value)
            && $memo->created_by === $user->id
            && $memo->status === MemoStatus::Draft;
    }

    public function assignCmcStaff(User $user, ServiceDeficiencyMemo $memo): bool
    {
        return $user->is_enabled
            && $user->can(UserPermission::AssignCmcStaff->value)
            && $memo->workflow_version >= 2
            && $memo->cmc_staff_id !== null
            && ! $memo->isCmcStaffInitiated()
            && ! in_array($memo->status, [MemoStatus::Closed, MemoStatus::Cancelled], true);
    }

    public function reassignCmcTeamLead(User $user, ServiceDeficiencyMemo $memo): bool
    {
        if (! $user->is_enabled
            || ! $user->hasRole(UserRole::ManagerOperations->value)
            || ! $user->can(UserPermission::ActOnRoutedMemos->value)
            || $memo->status !== MemoStatus::CmcAssignment
            || $memo->currentWorkflowStep?->stage !== WorkflowStepType::CmcAssignment
            || $memo->currentWorkflowStep?->decision !== 'pending') {
            return false;
        }

        return $memo->workflowSteps()
            ->where('stage', WorkflowStepType::AmCmcToScrutiny->value)
            ->where('decision', 'forwarded')
            ->where('acted_by', $user->id)
            ->exists();
    }

    public function reassignStationManager(User $user, ServiceDeficiencyMemo $memo): bool
    {
        if (! $user->is_enabled) {
            return false;
        }

        if ($this->isPendingWithStationManager($memo, $user)) {
            return $user->hasRole(UserRole::StationManager->value)
                && $user->can(UserPermission::ActOnRoutedMemos->value);
        }

        return $user->can(UserPermission::UpdateOwnDraftMemos->value)
            && $user->can(UserPermission::SubmitOwnDraftMemos->value)
            && ! $user->hasRole(UserRole::StationManager->value)
            && ! $user->hasRole(UserRole::Administrator->value)
            && $memo->created_by === $user->id
            && $this->isEditableSubmittedMemo($memo);
    }

    public function handoverLineManager(User $user, ServiceDeficiencyMemo $memo): bool
    {
        return $this->bulkHandoverLineManager($user)
            && $this->isPendingWithLineManager($memo, $user);
    }

    public function uploadAttachments(User $user, ServiceDeficiencyMemo $memo): bool
    {
        return $this->bulkHandoverLineManager($user)
            && $this->isPendingWithLineManager($memo, $user);
    }

    public function bulkHandoverLineManager(User $user): bool
    {
        return $user->is_enabled
            && $user->hasRole(UserRole::AssistantManager->value)
            && $user->can(UserPermission::ActOnRoutedMemos->value);
    }

    public function manageCmcLifecycle(User $user, ServiceDeficiencyMemo $memo): bool
    {
        return $user->is_enabled
            && ($memo->cmc_staff_id === $user->id || $user->can(UserPermission::ViewAllMemos->value));
    }

    private function isEditableSubmittedMemo(ServiceDeficiencyMemo $memo): bool
    {
        if (! $memo->submitted_at || $memo->station_manager_opened_at !== null) {
            return false;
        }

        if ($memo->workflow_version >= 2) {
            return $memo->status === MemoStatus::AwaitingStationManager
                && $memo->currentWorkflowStep?->stage === WorkflowStepType::StationManager
                && $memo->currentWorkflowStep?->decision === 'pending';
        }

        return $memo->status === MemoStatus::Submitted
            && $memo->current_stage === WorkflowStage::StationManager
            && $memo->approvals->contains(fn ($approval): bool => $approval->role === WorkflowStage::StationManager && $approval->decision === 'pending');
    }

    private function isPendingWithStationManager(ServiceDeficiencyMemo $memo, User $user): bool
    {
        if ($memo->workflow_version >= 2) {
            return $memo->status === MemoStatus::AwaitingStationManager
                && $memo->currentWorkflowStep?->stage === WorkflowStepType::StationManager
                && $memo->currentWorkflowStep?->decision === 'pending'
                && $memo->currentWorkflowStep?->assigned_to === $user->id;
        }

        return $memo->status === MemoStatus::Submitted
            && $memo->current_stage === WorkflowStage::StationManager
            && $memo->approvals()
                ->where('role', WorkflowStage::StationManager->value)
                ->where('assigned_to', $user->id)
                ->where('decision', 'pending')
                ->exists();
    }

    private function isForwardedByStationManagerAndUnopened(ServiceDeficiencyMemo $memo, User $user): bool
    {
        if ($memo->submitted_at === null || $memo->line_manager_opened_at !== null) {
            return false;
        }

        if ($memo->workflow_version >= 2) {
            return $memo->status === MemoStatus::LineReview
                && $memo->currentWorkflowStep?->stage === WorkflowStepType::LineReview
                && $memo->currentWorkflowStep?->decision === 'pending'
                && $memo->stationManagerWorkflowStep?->decision === 'forwarded'
                && $memo->stationManagerWorkflowStep?->acted_by === $user->id;
        }

        return $memo->status === MemoStatus::UnderReview
            && $memo->current_stage === WorkflowStage::LineManager
            && $memo->lineManagerApproval?->decision === 'pending'
            && $memo->stationManagerApproval?->decision === 'approved'
            && $memo->stationManagerApproval?->acted_by === $user->id;
    }

    private function isPendingWithLineManager(ServiceDeficiencyMemo $memo, User $user): bool
    {
        if ($memo->workflow_version >= 2) {
            return $memo->status === MemoStatus::LineReview
                && $memo->currentWorkflowStep?->stage === WorkflowStepType::LineReview
                && $memo->currentWorkflowStep?->decision === 'pending'
                && $memo->currentWorkflowStep?->assigned_to === $user->id;
        }

        return $memo->status === MemoStatus::UnderReview
            && $memo->current_stage === WorkflowStage::LineManager
            && $memo->lineManagerApproval?->assigned_to === $user->id
            && $memo->lineManagerApproval?->decision === 'pending';
    }
}
