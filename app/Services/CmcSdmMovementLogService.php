<?php

namespace App\Services;

use App\Contracts\Repositories\CmcSdmMovementLogRepositoryInterface;
use App\Enums\MemoStatus;
use App\Enums\SdmType;
use App\Enums\WorkflowStepType;
use App\Models\AuditLog;
use App\Models\MemoApproval;
use App\Models\MemoWorkflowStep;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

final class CmcSdmMovementLogService
{
    public const COLUMNS = [
        'serial_number' => 'SDM serial number',
        'received_at' => 'Date received',
        'sent_to' => 'Sent to',
        'sent_at' => 'Date sent',
    ];

    public function __construct(private CmcSdmMovementLogRepositoryInterface $movements) {}

    /** @return Collection<int, array<string, mixed>> */
    public function for(User $user, CarbonInterface $from, CarbonInterface $to, ?SdmType $serviceType = null, ?MemoStatus $status = null, ?string $serialNumber = null, string $sort = 'received_at', string $direction = 'desc'): Collection
    {
        $rows = collect();
        foreach ($this->movements->memosFor($user, $serviceType, $status, $serialNumber)->chunk(200) as $batch) {
            $memos = $batch->collect();
            $ids = $memos->flatMap(fn (ServiceDeficiencyMemo $memo) => $memo->auditLogs)
                ->flatMap(fn (AuditLog $audit): array => [
                    $audit->before_values['cmc_staff_id'] ?? null, $audit->after_values['cmc_staff_id'] ?? null,
                    $audit->before_values['cmc_team_lead_id'] ?? null, $audit->after_values['cmc_team_lead_id'] ?? null,
                ])->filter()->unique()->values()->all();
            $people = $ids === [] ? collect() : $this->movements->recipients($ids);
            foreach ($memos as $memo) {
                $rows = $rows->concat($this->receipts($memo, $user, $people)->filter(
                    fn (array $row): bool => $row['received_at']->betweenIncluded($from, $to),
                ));
            }
        }

        return $rows->sort(function (array $left, array $right) use ($sort, $direction): int {
            $a = $left[$sort];
            $b = $right[$sort];
            // Missing onward handoffs stay at the bottom in either direction.
            if ($a === null || $b === null) {
                return $a === $b ? $left['key'] <=> $right['key'] : ($a === null ? 1 : -1);
            }
            $comparison = $a instanceof CarbonInterface ? $a->getTimestamp() <=> $b->getTimestamp() : strnatcasecmp($a, $b);

            return ($comparison ?: $left['key'] <=> $right['key']) * ($direction === 'desc' ? -1 : 1);
        })->values();
    }

    /** @return Collection<int, array<string, mixed>> */
    private function receipts(ServiceDeficiencyMemo $memo, User $user, Collection $people): Collection
    {
        $versionTwo = $memo->workflow_version >= 2;
        $rounds = $versionTwo ? $memo->workflowSteps->groupBy('round')->values() : collect([$memo->approvals]);
        $rows = collect();
        $receivedAt = $memo->submitted_at;

        foreach ($rounds as $roundIndex => $steps) {
            $steps = $steps->values();
            foreach ($steps as $index => $step) {
                // A round starts on submission or the preceding round's return.
                // Pre-created future stages are never treated as receipts.
                if ($receivedAt === null) {
                    break;
                }
                $next = $step->decision === 'returned'
                    ? $rounds->get($roundIndex + 1)?->first()
                    : $steps->get($index + 1);
                $sent = $step->acted_by === $user->id && $step->acted_at !== null
                    && in_array($step->decision, $versionTwo ? ['forwarded', 'returned'] : ['approved'], true)
                    && $next !== null;

                $assignee = $this->assigneeAt($memo, $step, $receivedAt, $people);
                foreach ($this->reassignments($memo, $step)->filter(fn (AuditLog $audit): bool => $audit->created_at->gte($receivedAt)) as $audit) {
                    $prefix = $this->assignmentPrefix($step);
                    $recipient = $this->auditedPerson($audit->after_values, $prefix, $people);
                    $reassignedByUser = $audit->actor_id === $user->id;
                    if ($assignee['id'] === $user->id) {
                        $rows->push($this->row($memo, $step->id.':'.$audit->id, $receivedAt,
                            $reassignedByUser ? $recipient['label'] : null, $reassignedByUser ? $audit->created_at : null));
                    } elseif ($reassignedByUser && ($priorReceipt = $rows->last()) !== null) {
                        $rows->push($this->row($memo, 'reassignment:'.$audit->id, $priorReceipt['received_at'], $recipient['label'], $audit->created_at));
                    }
                    $receivedAt = $audit->created_at;
                    $assignee = $recipient;
                }
                if ($assignee['id'] === $user->id) {
                    $recipient = $sent ? $this->assigneeAt($memo, $next, $step->acted_at, $people) : null;
                    $rows->push($this->row($memo, (string) $step->id, $receivedAt,
                        $recipient['label'] ?? null, $sent ? $step->acted_at : null));
                }

                $receivedAt = $step->acted_at;
                if (! in_array($step->decision, $versionTwo ? ['forwarded'] : ['approved'], true)) {
                    if ($step->decision !== 'returned') {
                        $receivedAt = null;
                    }
                    break;
                }
            }
        }

        return $rows;
    }

    private function row(ServiceDeficiencyMemo $memo, string $key, CarbonInterface $receivedAt, ?string $sentTo, ?CarbonInterface $sentAt): array
    {
        return [
            'key' => $memo->id.':'.$key, 'memo_id' => $memo->id,
            'serial_number' => $memo->serial_number ?? 'SDM #'.$memo->id,
            'received_at' => $receivedAt, 'sent_to' => $sentTo, 'sent_at' => $sentAt,
        ];
    }

    private function assignmentPrefix(MemoWorkflowStep|MemoApproval $step): ?string
    {
        return $step instanceof MemoWorkflowStep ? match ($step->stage) {
            WorkflowStepType::CmcAssessment => 'cmc_staff',
            WorkflowStepType::CmcAssignment, WorkflowStepType::CmcVerification => 'cmc_team_lead',
            default => null,
        } : null;
    }

    /** @return Collection<int, AuditLog> */
    private function reassignments(ServiceDeficiencyMemo $memo, MemoWorkflowStep|MemoApproval $step): Collection
    {
        $prefix = $this->assignmentPrefix($step);

        return $prefix === null ? collect() : $memo->auditLogs->filter(fn (AuditLog $audit): bool => $audit->event === 'memo.'.$prefix.'.reassigned'
                && ($step->acted_at === null || $audit->created_at->lte($step->acted_at)));
    }

    private function assigneeAt(ServiceDeficiencyMemo $memo, MemoWorkflowStep|MemoApproval $step, CarbonInterface $at, Collection $people): array
    {
        $laterReassignment = $this->reassignments($memo, $step)->first(fn (AuditLog $audit): bool => $audit->created_at->gt($at));
        if ($laterReassignment !== null) {
            return $this->auditedPerson($laterReassignment->before_values, $this->assignmentPrefix($step), $people);
        }

        return ['id' => $step->assigned_to, 'label' => $this->personLabel($step->assigned_name, $step->assigned_employee_number)];
    }

    private function auditedPerson(array $values, string $prefix, Collection $people): array
    {
        $id = (int) ($values[$prefix.'_id'] ?? 0);
        $person = $people->get($id);

        return ['id' => $id, 'label' => $this->personLabel(
            $values[$prefix.'_name'] ?? $person?->name ?? 'User #'.$id,
            $values[$prefix.'_employee_number'] ?? $person?->employee_number,
        )];
    }

    private function personLabel(?string $name, ?string $employeeNumber): string
    {
        return ($name ?? 'Unassigned').(filled($employeeNumber) ? ' ('.$employeeNumber.')' : '');
    }
}
