<?php

namespace App\Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;

final class AssessmentColumnFilters
{
    public const UNAVAILABLE = '__unavailable__';

    public const REPORT_FIELDS = [
        'proposed_penalty_amount' => 'penalty',
        'cumulative_negative_points' => 'cumulative',
        'proposed_negative_points' => 'points',
        'proposed_action' => 'action',
    ];

    public static function rules(): array
    {
        $rules = [];
        foreach (CmcSdmTableRow::ASSESSMENT_COLUMNS as $field => $label) {
            $rules[$field] = $field === 'proposed_action'
                ? ['nullable', 'string', 'max:255']
                : ['nullable', 'string', 'max:30', 'regex:/^(?:__unavailable__|\d{1,12}(?:\.\d{1,2})?)$/'];
        }

        return $rules;
    }

    public static function value(string $field, mixed $value): string
    {
        if ($value === null || $value === '' || $value === self::UNAVAILABLE) {
            return self::UNAVAILABLE;
        }

        return $field === 'proposed_action'
            ? (string) $value
            : rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }

    public static function options(Collection $values, string $field, bool $live = false): Collection
    {
        return $values->map(fn ($value): string => self::value($field, $value))
            ->unique()->sortBy(fn (string $value): float|string => $field === 'proposed_action' ? $value : (float) $value)
            ->map(fn (string $value): array => [
                'value' => $live && $field === 'proposed_action' && $value !== self::UNAVAILABLE ? Str::headline($value) : $value,
                'label' => match (true) {
                    $value === self::UNAVAILABLE => 'Not available',
                    $field === 'proposed_penalty_amount' => '₹'.WholeRupees::format($value),
                    $live && $field === 'proposed_action' => Str::headline($value),
                    default => $value,
                },
            ])->values();
    }

    public static function workingRecord(EmployeeHistoryReport $report, array $filters): EmployeeHistoryReport
    {
        $rows = $report->rows->filter(function (array $row) use ($filters): bool {
            foreach (self::REPORT_FIELDS as $field => $key) {
                if (filled($filters[$field] ?? null) && self::value($field, $row[$key]) !== self::value($field, $filters[$field])) {
                    return false;
                }
            }

            return true;
        })->values();

        return new EmployeeHistoryReport($report->heading, $rows, $report->details);
    }
}
