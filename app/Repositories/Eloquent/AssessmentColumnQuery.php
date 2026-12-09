<?php

namespace App\Repositories\Eloquent;

use App\Models\HistoricalSdm;
use App\Models\MemoAssessment;
use App\Support\AssessmentColumnFilters;
use App\Support\CmcSdmTableRow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

final class AssessmentColumnQuery
{
    public static function apply(Builder $query, array $filters): Builder
    {
        $filters = array_filter(array_intersect_key($filters, CmcSdmTableRow::ASSESSMENT_COLUMNS), filled(...));
        if ($filters === []) {
            return $query;
        }

        $values = self::values($query);
        foreach ($filters as $field => $value) {
            if ($value === AssessmentColumnFilters::UNAVAILABLE) {
                $values->whereNull($field);
            } elseif ($field === 'proposed_action') {
                $values->whereRaw("LOWER(REPLACE(proposed_action, '_', ' ')) = ?", [mb_strtolower(str_replace('_', ' ', $value))]);
            } else {
                $values->whereRaw("{$field} = CAST(? AS DECIMAL(20, 2))", [$value]);
            }
        }

        return $query->whereIn($query->qualifyColumn('id'), $values->select('id'));
    }

    public static function options(Builder $query): array
    {
        $values = self::values($query);
        $options = [];
        foreach (CmcSdmTableRow::ASSESSMENT_COLUMNS as $field => $label) {
            $options[$field] = AssessmentColumnFilters::options(
                (clone $values)->select($field)->distinct()->pluck($field), $field, ! ($query->getModel() instanceof HistoricalSdm),
            );
        }

        return $options;
    }

    private static function values(Builder $query): QueryBuilder
    {
        $imported = $query->getModel() instanceof HistoricalSdm;
        $table = $query->getModel()->getTable();
        $source = (clone $query)->reorder()->setEagerLoads([])->select([$table.'.id', $table.'.contractor_id', $table.'.employee_number']);

        if ($imported) {
            $source->addSelect('incident_date')->selectRaw('ROUND(contractor_penalty, 0) AS proposed_penalty_amount, negative_points AS proposed_negative_points, recommended_action AS proposed_action');
            CmcSdmTableQuery::forImportedMemos($source);
        } else {
            foreach (['proposed_penalty_amount' => 'proposed_total', 'proposed_negative_points' => 'negative_points', 'proposed_action' => 'staff_action'] as $field => $column) {
                $source->addSelect([$field => MemoAssessment::query()
                    ->selectRaw($field === 'proposed_penalty_amount' ? 'ROUND(proposed_total, 0)' : $column)
                    ->whereColumn('memo_id', $table.'.id')->orderByDesc('version')->limit(1)]);
            }
            CmcSdmTableQuery::withLiveMemoHistory($source);
        }

        $guard = $imported ? 'incident_date IS NOT NULL' : 'contractor_id IS NOT NULL';

        $values = $query->getConnection()->query()->fromSub($source->toBase(), 'assessment_columns')
            ->select(['id', 'proposed_penalty_amount', 'proposed_negative_points', 'proposed_action'])
            ->selectRaw("CASE WHEN {$guard} AND employee_number IS NOT NULL AND TRIM(employee_number) != '' THEN ROUND(cumulative_negative_points, 2) END AS cumulative_negative_points");

        return $query->getConnection()->query()->fromSub($values, 'assessment_values');
    }
}
