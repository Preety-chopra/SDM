<?php

namespace App\Repositories\Eloquent;

use App\Enums\MemoStatus;
use App\Enums\StaffAction;
use App\Enums\UserRole;
use App\Enums\WorkflowStepType;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;

final class CmcSdmTableQuery
{
    public static function withStaffProposal(Builder $query): Builder
    {
        // Use the assignee from the assessment round even if the SDM was later reassigned.
        $proposal = $query->getConnection()->table('memo_assessments as assessment')
            ->leftJoin('memo_workflow_steps as scrutiny', function (JoinClause $join): void {
                $join->on('scrutiny.memo_id', '=', 'assessment.memo_id')
                    ->on('scrutiny.round', '=', 'assessment.round')
                    ->on('scrutiny.stage', '=', 'assessment.source_stage')
                    ->where('scrutiny.decision', 'forwarded');
            })
            ->whereColumn('assessment.memo_id', 'service_deficiency_memos.id')
            ->where('assessment.source_stage', WorkflowStepType::CmcAssessment->value)
            ->orderByDesc('assessment.version')
            ->limit(1)
            ->selectRaw('CASE WHEN (scrutiny.id IS NULL OR scrutiny.role = ?)
                AND assessment.proposed_by = COALESCE(scrutiny.assigned_to, service_deficiency_memos.cmc_staff_id)
                THEN assessment.staff_action END', [UserRole::CmcStaff->value]);

        return $query->addSelect(['cmc_staff_proposal' => $proposal]);
    }

    public static function forLiveMemos(Builder $query): Builder
    {
        return self::withLiveMemoHistory($query)
            ->withExists(['workflowSteps as cmc_staff_initiated' => fn (Builder $steps) => $steps
                ->where('metadata->initiated_by_cmc_staff', true)])
            ->with(['deficiencies:id,memo_id,type', 'cashCheck:id,memo_id,difference_amount,hidden_cash_amount', 'latestAssessment']);
    }

    public static function withLiveMemoHistory(Builder $query, bool $countFinalWarnings = false): Builder
    {
        // Submission is when a live SDM is raised. Creation is the fallback for legacy rows.
        $raisedAt = 'COALESCE(service_deficiency_memos.submitted_at, service_deficiency_memos.created_at)';
        $priorRaisedAt = 'COALESCE(prior_memos.submitted_at, prior_memos.created_at)';
        $live = self::priorAwardedAssessments($query, 'service_deficiency_memos')
            ->whereRaw("({$priorRaisedAt}, prior_memos.id) < ({$raisedAt}, service_deficiency_memos.id)");
        $historical = self::priorImportedRecords($query, 'service_deficiency_memos')
            ->whereRaw("prior_imports.incident_date < DATE({$raisedAt})");

        if ($countFinalWarnings) {
            $query->addSelect([
                'live_final_warnings' => (clone $live)->whereIn('awarded.staff_action', StaffAction::FINAL_WARNINGS)->selectRaw('COUNT(*)'),
                'imported_final_warnings' => (clone $historical)->whereIn(
                    $query->getConnection()->raw('LOWER(TRIM(prior_imports.recommended_action))'),
                    array_map(fn (string $action): string => str_replace('_', ' ', $action), StaffAction::FINAL_WARNINGS),
                )->selectRaw('COUNT(*)'),
                'live_final_warning_level' => (clone $live)->selectRaw(
                    'MAX(CASE awarded.staff_action WHEN ? THEN 1 WHEN ? THEN 2 WHEN ? THEN 3 ELSE 0 END)',
                    [StaffAction::FinalWarning1->value, StaffAction::FinalWarning2->value, StaffAction::FinalWarning3->value],
                ),
                'imported_final_warning_level' => (clone $historical)->selectRaw(
                    'MAX(CASE LOWER(TRIM(prior_imports.recommended_action)) WHEN ? THEN 1 WHEN ? THEN 2 WHEN ? THEN 3 ELSE 0 END)',
                    ['final warning 1', 'final warning 2', 'final warning 3'],
                ),
            ]);
        }

        return self::withCumulativePoints($query, $live, $historical);
    }

    public static function forImportedMemos(Builder $query): Builder
    {
        $live = self::priorAwardedAssessments($query, 'historical_sdms')
            ->whereRaw('DATE(COALESCE(prior_memos.submitted_at, prior_memos.created_at)) < historical_sdms.incident_date');
        $historical = self::priorImportedRecords($query, 'historical_sdms')
            ->whereRaw('(prior_imports.incident_date, prior_imports.id) < (historical_sdms.incident_date, historical_sdms.id)');

        return self::withCumulativePoints($query, $live, $historical);
    }

    private static function priorAwardedAssessments(Builder $query, string $table): QueryBuilder
    {
        return $query->getConnection()->table('service_deficiency_memos as prior_memos')
            ->join('memo_assessments as awarded', 'awarded.memo_id', '=', 'prior_memos.id')
            ->whereColumn('prior_memos.contractor_id', $table.'.contractor_id')
            ->whereColumn('prior_memos.employee_number', $table.'.employee_number')
            ->whereNull('prior_memos.deleted_at')
            ->whereNotIn('prior_memos.status', [MemoStatus::Draft->value, MemoStatus::Cancelled->value])
            ->where('awarded.status', 'approved')
            ->where('awarded.version', '=', fn (QueryBuilder $versions) => $versions
                ->from('memo_assessments')
                ->selectRaw('MAX(version)')
                ->whereColumn('memo_id', 'prior_memos.id')
                ->where('status', 'approved'));
    }

    private static function priorImportedRecords(Builder $query, string $table): QueryBuilder
    {
        return $query->getConnection()->table('historical_sdms as prior_imports')
            ->whereColumn('prior_imports.contractor_id', $table.'.contractor_id')
            ->whereColumn('prior_imports.employee_number', $table.'.employee_number');
    }

    private static function withCumulativePoints(Builder $query, QueryBuilder $live, QueryBuilder $historical): Builder
    {
        $live->selectRaw('SUM(awarded.negative_points)');
        $historical->selectRaw('SUM(prior_imports.negative_points)');

        return $query->selectRaw(
            "COALESCE(({$live->toSql()}), 0) + COALESCE(({$historical->toSql()}), 0) AS cumulative_negative_points",
            [...$live->getBindings(), ...$historical->getBindings()],
        );
    }
}
