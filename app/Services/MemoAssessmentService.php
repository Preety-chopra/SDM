<?php

namespace App\Services;

use App\Contracts\Repositories\EmployeeHistoryRepositoryInterface;
use App\Contracts\Repositories\ServiceDeficiencyMemoRepositoryInterface;
use App\Enums\DeficiencyType;
use App\Enums\PenaltyCalculationType;
use App\Enums\StaffAction;
use App\Enums\WorkflowStepType;
use App\Models\ContractPenaltyClause;
use App\Models\MemoAssessment;
use App\Models\MemoWorkflowStep;
use App\Models\ServiceDeficiencyMemo;
use App\Models\User;
use App\Support\CashMismatchPenalty;
use App\Support\DeficiencyCatalog;
use App\Support\LateReportingPenalty;
use App\Support\NegativePointCatalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class MemoAssessmentService
{
    public function __construct(
        private EmployeeHistoryRepositoryInterface $history,
        private ServiceDeficiencyMemoRepositoryInterface $memos,
        private AuditService $audit,
    ) {}

    public function updateStaffAction(ServiceDeficiencyMemo $memo, User $actor, MemoWorkflowStep $step, string $staffAction): MemoAssessment
    {
        $assessment = $this->memos->latestCmcAssessmentForUpdate($memo);
        if ($assessment === null || $assessment->status !== 'proposed') {
            throw ValidationException::withMessages(['staff_action' => 'No proposed CMC assessment is available to update.']);
        }

        $staffAction = $this->resolveStaffAction($memo, $staffAction, $assessment->staff_action);
        if ($staffAction === $assessment->staff_action) {
            return $assessment;
        }

        $before = ['staff_action' => $assessment->staff_action];
        $assessment = $this->memos->updateAssessmentStaffAction($assessment, $staffAction);
        $this->audit->record($memo, $actor, 'memo.assessment.staff_action.updated', $before, [
            'assessment_id' => $assessment->id,
            'version' => $assessment->version,
            'round' => $assessment->round,
            'staff_action' => $assessment->staff_action,
            'stage' => $step->stage->value,
            'step_id' => $step->id,
        ]);

        return $assessment;
    }

    private function resolveStaffAction(ServiceDeficiencyMemo $memo, string $staffAction, ?string $currentAction = null): string
    {
        if ($staffAction !== 'final_warning') {
            return $staffAction;
        }
        if (in_array($currentAction, StaffAction::FINAL_WARNINGS, true)) {
            return $currentAction;
        }

        $level = min(3, $this->history->priorTotalsForMemo($memo->id)['final_warning_level'] + 1);

        return 'final_warning_'.$level;
    }

    public function additionalDeficiencyOptions(ServiceDeficiencyMemo $memo): array
    {
        $recorded = $memo->deficiencies->pluck('type')->map->value->all();

        return collect(DeficiencyCatalog::for($memo->service_type, $memo->hasLegacyTomDeficiency()))
            ->map(fn (array $option): array => [
                ...$option,
                'recorded' => in_array($option['value'], $recorded, true),
                'clause_id' => $memo->serviceContract?->penaltyClauses->firstWhere('serial_number', $option['serial_number'])?->id,
                'points' => NegativePointCatalog::for(DeficiencyType::from($option['value'])),
            ])->filter(fn (array $option): bool => $option['serial_number'] === null || $option['clause_id'] !== null)
            ->values()->all();
    }

    /** @return array<int, string> */
    public function recordedClauseLabels(ServiceDeficiencyMemo $memo): array
    {
        return collect($this->additionalDeficiencyOptions($memo))
            ->filter(fn (array $option): bool => $option['recorded'] && $option['clause_id'] !== null)
            ->groupBy('clause_id')
            ->map(fn (Collection $options): string => $options->pluck('label')->join('; '))
            ->all();
    }

    public function clauseInputOptions(ServiceDeficiencyMemo $memo): array
    {
        $memo->loadMissing(['deficiencies.lateReporting', 'cashCheck']);

        return $memo->serviceContract?->penaltyClauses->mapWithKeys(fn (ContractPenaltyClause $clause): array => [
            $clause->id => [
                'amount' => $clause->wholeRupeeMaximum() ?? $clause->suggestedAmount([]),
                'maximum' => $clause->wholeRupeeMaximum(),
                'base_amount' => $clause->base_amount,
                'calculation_type' => $clause->calculation_type->value,
                'calculated_amount' => $this->lateReportingPenalty($memo, $clause) ?? $this->cashMismatchPenalty($memo, $clause),
                'inputs' => [],
                'cash_amounts' => $clause->parameters['cash_mismatch_penalty_amounts'] ?? CashMismatchPenalty::defaultAmounts(),
            ],
        ])->all() ?? [];
    }

    public function proposedStaffAction(ServiceDeficiencyMemo $memo): StaffAction
    {
        if (! $memo->contractor_id || blank($memo->employee_number)) {
            return StaffAction::Warning;
        }

        $history = $this->history->priorTotalsForMemo($memo->id);

        if ($history['points'] <= 100) {
            return StaffAction::Warning;
        }

        return match ($history['final_warning_level']) {
            0 => StaffAction::FinalWarning1,
            1 => StaffAction::FinalWarning2,
            2 => StaffAction::FinalWarning3,
            default => StaffAction::Recall,
        };
    }

    public function bulkVerificationData(ServiceDeficiencyMemo $memo): array
    {
        $latest = $memo->latestAssessment;
        $items = $latest?->items ?? $this->lineReviewPrefill($memo);
        $data = [
            'items' => $items->map(fn ($item): array => [
                'contract_penalty_clause_id' => data_get($item, 'contract_penalty_clause_id'),
                'proposed_amount' => data_get($item, 'proposed_amount'),
                'calculation_inputs' => data_get($item, 'calculation_inputs'),
                'justification' => data_get($item, 'justification'),
            ])->values()->all(),
            'proposed_total' => $latest?->proposed_total ?? $items->sum('proposed_amount'),
            'negative_points' => $latest?->negative_points ?? $this->negativePointsPrefill($memo),
            'staff_action' => $this->proposedStaffAction($memo)->value,
            'bill_month' => $latest?->bill_month?->format('Y-m'),
            'monthly_bill_value' => $latest?->monthly_bill_value,
        ];

        Validator::make($data, [
            'items' => ['required', 'array', 'min:1'],
            'items.*.contract_penalty_clause_id' => ['required', 'integer', 'distinct'],
            'items.*.proposed_amount' => ['required', 'numeric', 'min:0', 'multiple_of:1'],
            'proposed_total' => ['required', 'numeric', 'min:0', 'multiple_of:1'],
            'negative_points' => ['required', 'integer', 'min:0'],
            'staff_action' => ['required', Rule::enum(StaffAction::class)],
        ])->validate();

        $clauseIds = $memo->serviceContract?->penaltyClauses->modelKeys() ?? [];
        if (array_diff(array_column($data['items'], 'contract_penalty_clause_id'), $clauseIds) !== []) {
            throw ValidationException::withMessages(['items' => 'The proposal must use clauses from the SDM contract.']);
        }

        return $data;
    }

    /** @return Collection<int, array{contract_penalty_clause_id: int, calculation_inputs: array|null, proposed_amount: string|null, justification: string|null}> */
    public function lineReviewPrefill(ServiceDeficiencyMemo $memo): Collection
    {
        $latest = $memo->relationLoaded('assessments')
            ? $memo->assessments->last()
            : $memo->latestAssessment;

        $memo->loadMissing(['deficiencies.lateReporting', 'cashCheck']);

        $serialNumbers = $memo->deficiencies
            ->map(fn ($deficiency): ?int => DeficiencyCatalog::serialNumberFor($memo->service_type, $deficiency->type))
            ->filter()
            ->unique();

        $recordedItems = ($memo->serviceContract?->penaltyClauses ?? collect())
            ->whereIn('serial_number', $serialNumbers)
            ->mapWithKeys(function (ContractPenaltyClause $clause) use ($memo): array {
                $calculated = $this->lateReportingPenalty($memo, $clause)
                    ?? $this->cashMismatchPenalty($memo, $clause)
                    ?? match ($clause->calculation_type) {
                        PenaltyCalculationType::Maximum => $clause->wholeRupeeMaximum(),
                        PenaltyCalculationType::Fixed, PenaltyCalculationType::FixedPlusCost => $clause->suggestedAmount([]),
                        default => null,
                    };

                return [$clause->id => [
                    'contract_penalty_clause_id' => $clause->id,
                    'calculation_inputs' => null,
                    'proposed_amount' => $calculated === null ? null : number_format($clause->wholeRupeeProposal($calculated), 0, '.', ''),
                    'justification' => null,
                ]];
            });

        if ($latest === null) {
            return $recordedItems;
        }

        $items = $latest->items->mapWithKeys(fn ($item): array => [
            $item->contract_penalty_clause_id => $item->only([
                'contract_penalty_clause_id', 'calculation_inputs', 'proposed_amount', 'justification',
            ]),
        ]);

        // Apply only recorded selection changes made after this assessment. Unchanged
        // deficiencies must not undo clauses deliberately added or removed by a reviewer.
        foreach ($this->memos->deficiencyEditsAfterAssessment($memo, $latest) as $edit) {
            if (! array_key_exists('deficiencies', $edit->before_values ?? [])
                || ! array_key_exists('deficiencies', $edit->after_values ?? [])) {
                continue;
            }

            $serials = fn (array $values): Collection => collect($values['deficiencies'])
                ->map(fn (array $deficiency): ?int => DeficiencyCatalog::serialNumberFor(
                    $memo->service_type, DeficiencyType::from($deficiency['type']),
                ))->filter()->unique();
            $before = $serials($edit->before_values);
            $after = $serials($edit->after_values);
            $clauses = $memo->serviceContract->penaltyClauses;
            $items = $items->except($clauses->whereIn('serial_number', $before->diff($after))->modelKeys())
                ->union($recordedItems->only($clauses->whereIn('serial_number', $after->diff($before))->modelKeys()));
        }

        return $items;
    }

    public function negativePointsPrefill(ServiceDeficiencyMemo $memo): ?int
    {
        $points = $memo->deficiencies
            ->flatMap(function ($deficiency) use ($memo): array {
                if ($deficiency->type !== DeficiencyType::CashCheck) {
                    return [NegativePointCatalog::for($deficiency->type)];
                }

                return [
                    NegativePointCatalog::forCashMismatch((float) ($memo->cashCheck?->difference_amount ?? 0)),
                    NegativePointCatalog::forHiddenCash(
                        $memo->cashCheck?->hidden_cash_amount === null
                            ? null
                            : (float) $memo->cashCheck->hidden_cash_amount,
                    ),
                ];
            })
            ->filter(fn (?int $value): bool => $value !== null);

        return $points->isEmpty() ? null : $points->max();
    }

    public function create(
        ServiceDeficiencyMemo $memo,
        User $actor,
        WorkflowStepType $stage,
        int $round,
        array $data,
    ): MemoAssessment {
        $items = collect($data['items'] ?? []);

        if ($items->isEmpty()) {
            throw ValidationException::withMessages(['items' => 'At least one contractual clause is required.']);
        }

        $version = ((int) $memo->assessments()->max('version')) + 1;
        $monthlyBill = isset($data['monthly_bill_value']) ? (float) $data['monthly_bill_value'] : null;
        $memo->loadMissing(['deficiencies.lateReporting', 'cashCheck']);
        $prepared = $items->map(function (array $item) use ($memo): array {
            $clause = ContractPenaltyClause::query()
                ->whereBelongsTo($memo->serviceContract, 'contract')
                ->findOrFail($item['contract_penalty_clause_id']);
            $inputs = $item['calculation_inputs'] ?? [];
            $lateReportingPenalty = $this->lateReportingPenalty($memo, $clause);
            $calculated = $lateReportingPenalty
                ?? $this->cashMismatchPenalty($memo, $clause)
                ?? $clause->suggestedAmount($inputs);
            $suggested = $calculated === null ? null : round($calculated);
            $proposed = (float) $item['proposed_amount'];
            $maximum = $clause->wholeRupeeMaximum();

            if ($proposed < 0) {
                throw ValidationException::withMessages(['items' => 'Penalty amounts cannot be negative.']);
            }

            if ($clause->calculation_type === PenaltyCalculationType::Maximum
                && $maximum !== null
                && $proposed > $maximum) {
                throw ValidationException::withMessages([
                    'items' => "Clause {$clause->serial_number} cannot exceed ₹".number_format($maximum).'.',
                ]);
            }

            if (in_array($clause->calculation_type, [
                PenaltyCalculationType::Fixed,
                PenaltyCalculationType::PerDayPerWorker,
                PenaltyCalculationType::FixedPlusCost,
            ], true) && $suggested !== null && $proposed !== $suggested) {
                throw ValidationException::withMessages([
                    'items' => "Clause {$clause->serial_number} must use the contractual calculation of ₹".number_format($suggested).'.',
                ]);
            }

            return [
                'contract_penalty_clause_id' => $clause->id,
                'clause_serial_number' => $clause->serial_number,
                'clause_description' => $clause->description,
                'calculation_type' => $clause->calculation_type->value,
                'base_amount' => $clause->base_amount,
                'maximum_amount' => $clause->maximum_amount,
                'cap_applicable' => $clause->cap_applicable,
                'calculation_inputs' => $inputs === [] ? null : $inputs,
                'suggested_amount' => $suggested,
                'proposed_amount' => $proposed,
                'justification' => $item['justification'] ?? null,
            ];
        });

        $calculatedTotal = $prepared->sum('proposed_amount');
        $total = $stage === WorkflowStepType::CmcAssessment && array_key_exists('proposed_total', $data)
            ? (float) $data['proposed_total']
            : $calculatedTotal;
        $cappedTotal = $prepared->where('cap_applicable', true)->sum('proposed_amount');
        $capPercentage = $monthlyBill && $monthlyBill > 0 ? round(($cappedTotal / $monthlyBill) * 100, 3) : null;
        $staffAction = $data['staff_action'] ?? null;
        if ($stage === WorkflowStepType::CmcAssessment && $staffAction !== null) {
            $staffAction = $this->resolveStaffAction($memo, $staffAction);
        }

        $history = null;
        if ($stage === WorkflowStepType::CmcAssessment) {
            $original = $this->memos->firstCmcAssessment($memo);
            $history = $original !== null
                ? ['points' => $original->cumulative_negative_points, 'final_warnings' => $original->previous_final_warning_count]
                : ($memo->contractor_id && filled($memo->employee_number) ? $this->history->priorTotalsForMemo($memo->id) : null);
        }

        return $this->memos->createAssessment($memo, [
            'round' => $round,
            'version' => $version,
            'source_stage' => $stage->value,
            'proposed_by' => $actor->id,
            'negative_points' => $data['negative_points'] ?? null,
            'cumulative_negative_points' => $history['points'] ?? null,
            'previous_final_warning_count' => $history['final_warnings'] ?? null,
            'staff_action' => $staffAction,
            'bill_month' => isset($data['bill_month']) ? Carbon::createFromFormat('Y-m', $data['bill_month'])->startOfMonth() : null,
            'monthly_bill_value' => $monthlyBill,
            'proposed_total' => $total,
            'cap_percentage' => $capPercentage,
            'cap_warning' => $capPercentage !== null && $capPercentage >= 10,
            'status' => 'proposed',
        ], $prepared->all());
    }

    private function lateReportingPenalty(ServiceDeficiencyMemo $memo, ContractPenaltyClause $clause): ?int
    {
        $lateReportingDeficiency = $memo->deficiencies->first(
            fn ($deficiency): bool => $deficiency->type === DeficiencyType::LateReporting
                && DeficiencyCatalog::serialNumberFor($memo->service_type, $deficiency->type) === $clause->serial_number,
        );

        return $lateReportingDeficiency?->lateReporting
            ? LateReportingPenalty::forDelay($lateReportingDeficiency->lateReporting->delayInMinutes())
            : null;
    }

    private function cashMismatchPenalty(ServiceDeficiencyMemo $memo, ContractPenaltyClause $clause): ?float
    {
        $hasCashCheckDeficiency = $memo->deficiencies->contains(
            fn ($deficiency): bool => $deficiency->type === DeficiencyType::CashCheck
                && DeficiencyCatalog::serialNumberFor($memo->service_type, $deficiency->type) === $clause->serial_number,
        );

        if (! $hasCashCheckDeficiency || $memo->cashCheck?->difference_amount === null) {
            return null;
        }

        return CashMismatchPenalty::forMismatch(
            (float) $memo->cashCheck->difference_amount,
            $clause->parameters['cash_mismatch_penalty_amounts'] ?? null,
        );
    }
}
