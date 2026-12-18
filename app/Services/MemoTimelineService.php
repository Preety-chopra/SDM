<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Enums\WorkflowStage;
use App\Enums\WorkflowStepType;
use App\Models\MemoApproval;
use App\Models\MemoApprovalAttachment;
use App\Models\MemoAttachment;
use App\Models\MemoWorkflowStep;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

final class MemoTimelineService
{
    /** @return Collection<int, MemoAttachment> */
    public function visibleAttachments(ServiceDeficiencyMemo $memo, User $viewer): Collection
    {
        if (! $viewer->isStationController() && ! $viewer->hasAnyRole([UserRole::StationManager, UserRole::AssistantManager])) {
            return $memo->attachments;
        }

        $memo->loadMissing('attachments.uploader.roles');

        return $memo->attachments->filter(function (MemoAttachment $attachment) use ($viewer): bool {
            $role = $attachment->originRole();
            if (in_array($role, [UserRole::Station->value, 'station_controller', UserRole::StationManager->value], true)) {
                return true;
            }
            if ($viewer->isStationController()) {
                return false;
            }
            if ($role === UserRole::AssistantManager->value) {
                return true;
            }

            return $viewer->hasRole(UserRole::AssistantManager)
                && $attachment->shared_with_line_at !== null;
        })->values();
    }

    /** @return Collection<int, MemoAttachment> */
    public function cmcAttachments(ServiceDeficiencyMemo $memo): Collection
    {
        $memo->loadMissing('attachments.uploader.roles');

        return $memo->attachments->filter(fn (MemoAttachment $attachment): bool => $attachment->isFromCmc())->values();
    }

    /** @return Collection<int, MemoApprovalAttachment> */
    public function cmcApprovalAttachments(ServiceDeficiencyMemo $memo): Collection
    {
        if ($memo->workflow_version >= 2) {
            return collect();
        }
        $memo->loadMissing('approvals.attachments');

        return $memo->approvals->filter(fn (MemoApproval $approval): bool => in_array($approval->role, [
            WorkflowStage::OperationsManager, WorkflowStage::DeputyGeneralManager,
        ], true))->flatMap(fn (MemoApproval $approval): Collection => $approval->attachments)->values();
    }

    public function hasCmcAttachments(ServiceDeficiencyMemo $memo): bool
    {
        return $this->cmcAttachments($memo)->isNotEmpty() || $this->cmcApprovalAttachments($memo)->isNotEmpty();
    }

    public function canViewApprovalAttachment(ServiceDeficiencyMemo $memo, User $viewer, MemoApprovalAttachment $attachment): bool
    {
        return $this->visibleApprovals($memo, $viewer)->contains('id', $attachment->memo_approval_id)
            || ($viewer->hasRole(UserRole::AssistantManager)
                && $attachment->shared_with_line_at !== null
                && $this->cmcApprovalAttachments($memo)->contains('id', $attachment->id));
    }

    /**
     * @param  Collection<int, MemoWorkflowStep|MemoApproval>  $steps
     * @return Collection<int, array{step: MemoWorkflowStep|MemoApproval|null, handover: array|null, round: int, position: int, acted_at: Carbon|null}>
     */
    public function withHandovers(ServiceDeficiencyMemo $memo, Collection $steps): Collection
    {
        $steps = $steps->values();
        $entries = $steps->map(fn (MemoWorkflowStep|MemoApproval $step, int $index): array => [
            'step' => $step,
            'handover' => null,
            'round' => $step instanceof MemoWorkflowStep ? $step->round : 1,
            'position' => $index,
            'acted_at' => $step->acted_at,
        ]);

        foreach ($memo->handovers as $handover) {
            $stationManager = $handover->event === 'memo.station_manager.handed_over';
            $stage = $memo->workflow_version >= 2
                ? ($stationManager ? WorkflowStepType::StationManager : WorkflowStepType::LineReview)
                : ($stationManager ? WorkflowStage::StationManager : WorkflowStage::LineManager);
            $stageSteps = $steps->filter(fn ($step): bool => ($step instanceof MemoWorkflowStep ? $step->stage : $step->role) === $stage);
            // Only expose handovers for stages the viewer can already see.
            if ($stageSteps->isEmpty()) {
                continue;
            }

            $step = $stageSteps->first(fn ($step): bool => $step->acted_at === null || $step->acted_at->gte($handover->created_at))
                ?? $stageSteps->last();
            $prefix = $stationManager ? 'station_manager' : 'line_manager';
            $person = fn (array $values): string => collect([
                $values[$prefix.'_name'] ?? 'Unknown user',
                $values[$prefix.'_employee_number'] ?? null,
            ])->filter()->join(' · ');

            $entries->push([
                'step' => null,
                'handover' => [
                    'stage' => $stage->label(),
                    'from' => $person($handover->before_values ?? []),
                    'to' => $person($handover->after_values ?? []),
                    'acted_at' => $handover->created_at,
                ],
                'round' => $step instanceof MemoWorkflowStep ? $step->round : 1,
                'position' => $steps->search(fn ($candidate): bool => $candidate === $step),
                'acted_at' => $handover->created_at,
            ]);
        }

        // Keep legacy return ordering intact when no handovers need interleaving.
        return $entries->count() === $steps->count() ? $entries : $entries->sortBy(fn (array $entry): array => [
            $entry['acted_at'] === null,
            $entry['acted_at']?->getTimestamp() ?? 0,
            $entry['position'],
            $entry['handover'] === null,
        ])->values();
    }

    /** @return Collection<int, MemoWorkflowStep> */
    public function visibleSteps(ServiceDeficiencyMemo $memo, User $viewer, bool $forRemarks = false): Collection
    {
        $steps = $this->visibleStepsBySequence($memo, $viewer, $forRemarks)->filter(
            fn (MemoWorkflowStep $step): bool => $step->decision !== 'pending'
                || $step->id === $memo->current_workflow_step_id,
        )->sortBy(
            fn (MemoWorkflowStep $step): array => [
                $step->acted_at === null,
                $step->acted_at?->getTimestamp() ?? 0,
                $step->sequence,
            ],
        )->values();

        return $this->hideOnwardLineRemarks($steps, $viewer);
    }

    /** @return Collection<int, MemoWorkflowStep> */
    private function visibleStepsBySequence(ServiceDeficiencyMemo $memo, User $viewer, bool $forRemarks): Collection
    {
        // The creator's automatic SM sign-off is already represented by "SDM created".
        $steps = $memo->workflowSteps->sortBy('sequence')->reject(
            fn (MemoWorkflowStep $step): bool => $step->sequence === 1
                && $step->stage === WorkflowStepType::StationManager
                && $step->decision === 'forwarded'
                && $step->acted_by === $memo->created_by,
        )->values();
        $cancelledStep = $steps->first(
            fn (MemoWorkflowStep $step): bool => $step->decision === 'cancelled',
        );

        if ($cancelledStep !== null) {
            $steps = $this->throughSequence($steps, $cancelledStep->sequence);
        }

        if ($viewer->isStationController()) {
            return $steps->filter(
                fn (MemoWorkflowStep $step): bool => $step->stage === WorkflowStepType::StationManager,
            )->values();
        }

        if ($viewer->hasRole(UserRole::Administrator->value)) {
            return $steps;
        }

        if ($viewer->hasRole(UserRole::AssistantManager->value)) {
            return $steps->filter(fn (MemoWorkflowStep $step, int $index): bool => in_array($step->stage, [
                WorkflowStepType::StationManager, WorkflowStepType::LineReview,
            ], true) || (
                // Keep return remarks available after resending without exposing CMC actions in the timeline.
                $forRemarks && $step->decision === 'returned'
                && in_array($step->stage, [WorkflowStepType::AmCmcToScrutiny, WorkflowStepType::AmCmcToDgm], true)
                && $steps->get($index + 1)?->stage === WorkflowStepType::LineReview
            ))->values();
        }

        if ($viewer->hasRole(UserRole::StationManager->value)) {
            return $this->throughNextPendingStep($steps)->filter(fn (MemoWorkflowStep $step): bool => in_array($step->stage, [
                WorkflowStepType::StationManager,
                WorkflowStepType::LineReview,
            ], true))->values();
        }

        if ($cancelledStep !== null) {
            return $steps;
        }

        if ($viewer->hasAnyRole([
            UserRole::ManagerOperations->value,
            UserRole::CmcTeamLead->value,
            UserRole::CmcStaff->value,
            UserRole::DeputyGeneralManager->value,
            UserRole::Aft->value,
            UserRole::DgmAft->value,
        ])) {
            return $this->throughNextPendingStep($steps);
        }

        return $steps;
    }

    /** @return Collection<int, MemoApproval> */
    public function visibleApprovals(ServiceDeficiencyMemo $memo, User $viewer): Collection
    {
        $approvals = $memo->approvals->sortBy('sequence')->values();

        if ($viewer->isStationController()) {
            return $approvals->filter(fn (MemoApproval $approval): bool => $approval->role === WorkflowStage::StationManager)->values();
        }

        if ($viewer->hasAnyRole([UserRole::StationManager->value, UserRole::AssistantManager->value])) {
            $visible = $this->throughNextPendingStep($approvals)->filter(fn (MemoApproval $approval): bool => in_array($approval->role, [
                WorkflowStage::StationManager,
                WorkflowStage::LineManager,
            ], true))->values();

            return $this->hideOnwardLineRemarks($visible, $viewer);
        }

        return $approvals;
    }

    /**
     * @param  Collection<int, MemoApproval>  $visibleApprovals
     * @return Collection<int, MemoApproval>
     */
    public function legacyHistory(ServiceDeficiencyMemo $memo, User $viewer, Collection $visibleApprovals): Collection
    {
        $history = collect();
        $visibleStages = $visibleApprovals->pluck('role');

        foreach ($memo->legacyWorkflowReturns as $return) {
            $stage = WorkflowStage::tryFrom($return->after_values['stage'] ?? '');
            [$previousStage, $snapshotKey] = match ($stage) {
                WorkflowStage::LineManager => [WorkflowStage::StationManager, 'station_manager_action'],
                WorkflowStage::OperationsManager => [WorkflowStage::LineManager, 'line_manager_action'],
                default => [null, null],
            };
            if ($previousStage === null) {
                continue;
            }

            $snapshot = $return->before_values[$snapshotKey] ?? null;
            if ($snapshot !== null && $visibleStages->containsStrict($previousStage)) {
                $this->insertLegacyAction($history, (new MemoApproval([
                    ...$snapshot,
                    'role' => $previousStage,
                    'assigned_name' => $snapshot['signer_name'] ?? 'Unknown user',
                    'assigned_employee_number' => $snapshot['signer_employee_number'] ?? null,
                    'acted_at' => isset($snapshot['acted_at'])
                        ? Carbon::parse($snapshot['acted_at'])->setTimezone(config('app.timezone'))
                        : null,
                ]))->setRelation('attachments', collect()));
            }
            if ($visibleStages->containsStrict($stage)
                || ($return->after_values['returned_to'] ?? null) === $viewer->id) {
                $history->push((new MemoApproval([
                    'role' => $stage,
                    'decision' => 'returned',
                    'assigned_name' => $return->actor?->name ?? 'Unknown user',
                    'signer_name' => $return->actor?->name ?? 'Unknown user',
                    'acted_at' => $return->created_at,
                    'remarks' => $return->after_values['remarks'] ?? null,
                ]))->setRelation('attachments', collect()));
            }
        }

        foreach ($visibleApprovals as $approval) {
            if ($approval->decision === 'pending') {
                $history->push($approval);
            } else {
                $this->insertLegacyAction($history, $approval);
            }
        }

        if ($viewer->hasAnyRole([UserRole::StationManager, UserRole::AssistantManager])) {
            $history = $history->filter(fn (MemoApproval $approval): bool => in_array($approval->role, [
                WorkflowStage::StationManager, WorkflowStage::LineManager,
            ], true));
        }

        return $this->hideOnwardLineRemarks($history->values(), $viewer);
    }

    /** @param Collection<int, MemoApproval> $history */
    private function insertLegacyAction(Collection $history, MemoApproval $approval): void
    {
        $sequence = $approval->role->sequence();
        $insertAt = 0;
        // Audit IDs establish return order even when several actions share the same timestamp.
        foreach ($history as $index => $entry) {
            if ($entry->decision === 'returned' && $entry->role->sequence() <= $sequence + 1) {
                $insertAt = $index + 1;
            }
        }
        while (($entry = $history->get($insertAt)) !== null
            && $entry->decision !== 'returned'
            && $entry->role->sequence() <= $sequence) {
            $insertAt++;
        }

        $history->splice($insertAt, 0, [$approval]);
    }

    /**
     * @param  Collection<int, MemoApproval>  $visibleApprovals
     * @return list<array{label: string, author: string, remarks: string, acted_at: \DateTimeInterface|null}>
     */
    public function visibleLegacyRemarks(ServiceDeficiencyMemo $memo, User $viewer, Collection $visibleApprovals, bool $includeAll = false): array
    {
        $visibleStages = $visibleApprovals->pluck('role');
        $remarks = [];

        // Legacy returns reset the approval rows. The audit holds the previous action and the return itself.
        foreach ($memo->legacyWorkflowReturns as $return) {
            $stage = WorkflowStage::tryFrom($return->after_values['stage'] ?? '');
            [$previousStage, $snapshot, $returnLabel] = match ($stage) {
                WorkflowStage::LineManager => [WorkflowStage::StationManager, 'station_manager_action', 'Revert remarks from AM/Manager (Line)'],
                WorkflowStage::OperationsManager => [WorkflowStage::LineManager, 'line_manager_action', 'Revert remarks from AM/CMC'],
                default => [null, null, null],
            };

            if ($previousStage === null) {
                continue;
            }

            $previousRemarks = $this->explicitRemarks($previousStage, $return->before_values[$snapshot]['remarks'] ?? null);
            if (filled($previousRemarks) && ($includeAll || ($visibleStages->containsStrict($previousStage)
                && ! ($viewer->hasRole(UserRole::StationManager) && $previousStage === WorkflowStage::LineManager)))) {
                $remarks[] = [
                    'label' => $previousStage->label(),
                    'author' => $return->before_values[$snapshot]['signer_name'] ?? 'Unknown user',
                    'remarks' => $previousRemarks,
                    'acted_at' => isset($return->before_values[$snapshot]['acted_at'])
                        ? Carbon::parse($return->before_values[$snapshot]['acted_at'])
                        : null,
                ];
            }

            $returnRemarks = $return->after_values['remarks'] ?? null;
            if (filled($returnRemarks) && ($includeAll || $visibleStages->containsStrict($stage)
                || ($return->after_values['returned_to'] ?? null) === $viewer->id)) {
                $remarks[] = [
                    'label' => $returnLabel,
                    'author' => $return->actor?->name ?? 'Unknown user',
                    'remarks' => $returnRemarks,
                    'acted_at' => $return->created_at,
                ];
            }
        }

        return $remarks;
    }

    /** @return list<array{label: string, author: string, remarks: string, acted_at: \DateTimeInterface|null}> */
    public function workflowRemarks(ServiceDeficiencyMemo $memo, User $viewer): array
    {
        $current = $memo->workflow_version >= 2
            ? $memo->currentWorkflowStep
            : $memo->approvals->firstWhere('role', $memo->current_stage);
        $includeAll = ! $viewer->isStationController()
            && $current?->assigned_to === $viewer->id
            && $memo->revertedStageLabel($viewer) !== null;

        if ($memo->workflow_version >= 2) {
            $steps = $includeAll
                ? $memo->workflowSteps->where('decision', '!=', 'pending')->sortBy('sequence')->values()
                : $this->visibleSteps($memo, $viewer, forRemarks: true);

            return $this->remarks($steps);
        }

        $approvals = $includeAll
            ? $memo->approvals->where('decision', '!=', 'pending')
            : $this->visibleApprovals($memo, $viewer);

        return $this->remarks($approvals, $this->visibleLegacyRemarks($memo, $viewer, $approvals, $includeAll));
    }

    /**
     * @param  Collection<int, MemoWorkflowStep|MemoApproval>  $steps
     * @param  list<array{label: string, author: string, remarks: string, acted_at: \DateTimeInterface|null}>  $legacyRemarks
     * @return list<array{label: string, author: string, remarks: string, acted_at: \DateTimeInterface|null}>
     */
    public function remarks(Collection $steps, array $legacyRemarks = []): array
    {
        $remarks = $legacyRemarks;

        foreach ($steps as $step) {
            $stage = $step instanceof MemoWorkflowStep ? $step->stage : $step->role;
            $text = $this->explicitRemarks($stage, $step->remarks);
            if (blank($text)) {
                continue;
            }

            $remarks[] = [
                'label' => $stage->label(),
                'author' => $step instanceof MemoWorkflowStep
                    ? ($step->actor_name ?? 'Unknown user')
                    : ($step->signer_name ?? $step->actor?->name ?? 'Unknown user'),
                'remarks' => $text,
                'acted_at' => $step->acted_at,
            ];
        }

        return $remarks;
    }

    /**
     * @param  Collection<int, MemoWorkflowStep|MemoApproval>  $steps
     * @return Collection<int, MemoWorkflowStep|MemoApproval>
     */
    private function hideOnwardLineRemarks(Collection $steps, User $viewer): Collection
    {
        if (! $viewer->hasRole(UserRole::StationManager)) {
            return $steps;
        }

        return $steps->map(function (MemoWorkflowStep|MemoApproval $step): MemoWorkflowStep|MemoApproval {
            $stage = $step instanceof MemoWorkflowStep ? $step->stage : $step->role;
            if (in_array($stage, [WorkflowStepType::LineReview, WorkflowStage::LineManager], true)
                && $step->decision !== 'returned') {
                $step = clone $step;
                $step->remarks = null;
            }

            return $step;
        });
    }

    private function explicitRemarks(WorkflowStage|WorkflowStepType $stage, ?string $remarks): ?string
    {
        if (! in_array($stage, [WorkflowStage::StationManager, WorkflowStepType::StationManager], true)) {
            return $remarks;
        }

        // Workflow-generated text describes the action rather than an SM's remarks.
        if ($remarks === 'Station Manager issued and signed the SDM.'
            || $remarks === ServiceDeficiencyMemo::STATION_MANAGER_CANCELLATION_REQUEST_REMARK) {
            return null;
        }

        $prefix = ServiceDeficiencyMemo::STATION_MANAGER_CANCELLATION_REQUEST_REMARK."\n\n";

        return str_starts_with($remarks ?? '', $prefix)
            ? trim(mb_substr($remarks, mb_strlen($prefix)))
            : $remarks;
    }

    /**
     * @param  Collection<int, MemoWorkflowStep|MemoApproval>  $steps
     * @return Collection<int, MemoWorkflowStep|MemoApproval>
     */
    private function throughNextPendingStep(Collection $steps): Collection
    {
        $lastCompletedStep = $steps->last(
            fn (MemoWorkflowStep|MemoApproval $step): bool => $step->decision !== 'pending',
        );
        $nextPendingStep = $steps->first(
            fn (MemoWorkflowStep|MemoApproval $step): bool => $lastCompletedStep === null
                || $step->sequence > $lastCompletedStep->sequence,
        );
        $lastVisibleSequence = $nextPendingStep?->sequence ?? $lastCompletedStep?->sequence;

        return $lastVisibleSequence === null
            ? collect()
            : $this->throughSequence($steps, $lastVisibleSequence);
    }

    /**
     * @param  Collection<int, MemoWorkflowStep|MemoApproval>  $steps
     * @return Collection<int, MemoWorkflowStep|MemoApproval>
     */
    private function throughSequence(Collection $steps, int $sequence): Collection
    {
        return $steps->takeWhile(
            fn (MemoWorkflowStep|MemoApproval $step): bool => $step->sequence <= $sequence,
        )->values();
    }
}
