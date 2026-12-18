<?php

namespace App\Services;

use App\Contracts\Repositories\CmcSdmSummaryRepositoryInterface;
use App\Enums\SdmType;
use App\Models\User;
use Carbon\CarbonImmutable;

final class CmcSdmSummaryService
{
    public function __construct(private CmcSdmSummaryRepositoryInterface $summary, private AuditService $audit) {}

    /** @param list<string> $months
     * @param  list<SdmType>|null  $types
     * @return array<string, mixed>
     */
    public function forMonths(array $months, ?array $types = null): array
    {
        $types ??= SdmType::cases();
        $counts = $this->summary->counts($months, $types);
        $columns = [
            'station_controller' => 'Station Controller', 'station_manager' => 'Station Manager (Line)',
            'line_manager' => 'Line Manager', 'cmc_manager' => 'CMC Manager',
            'cmc_sm' => 'SM CMC', 'cmc_staff' => 'CMC Staff', 'dgm_cmc' => 'Dy. HOD/CMC',
        ];
        foreach (['dgm_aft' => 'Dy. HOD/AFT', 'unclassified' => 'Unclassified stage'] as $key => $label) {
            if ($counts->contains('bucket', $key)) {
                $columns[$key] = $label;
            }
        }
        $empty = ['pending' => array_fill_keys(array_keys($columns), 0), 'processed' => 0, 'total' => 0, 'excluded_cancelled' => 0];
        $totals = $empty;
        $rows = $counts->groupBy(fn (object $row): string => $row->period.'|'.$row->service_type)
            ->map(function ($group) use ($empty): array {
                $first = $group->first();
                $row = [
                    'month' => $first->period,
                    'month_label' => CarbonImmutable::createFromFormat('!Y-m', $first->period)->format('M-y'),
                    'type' => SdmType::from($first->service_type)->code(), ...$empty,
                ];
                foreach ($group as $count) {
                    if (array_key_exists($count->bucket, $row['pending'])) {
                        $row['pending'][$count->bucket] = (int) $count->aggregate;
                    } else {
                        $row[$count->bucket] = (int) $count->aggregate;
                    }
                }
                $row['total'] = array_sum($row['pending']) + $row['processed'];

                return $row;
            })->values()->all();
        foreach ($rows as $row) {
            foreach ($columns as $key => $label) {
                $totals['pending'][$key] += $row['pending'][$key];
            }
            foreach (['processed', 'total', 'excluded_cancelled'] as $key) {
                $totals[$key] += $row[$key];
            }
        }

        $rowsByMonth = collect($rows)->groupBy('month');

        return [
            'months' => $months, 'columns' => $columns, 'rows' => $rows, 'totals' => $totals,
            'types' => array_column($types, 'value'),
            'type_labels' => array_map(fn (SdmType $type): string => $type->code(), $types),
            'services' => SdmType::cases(),
            'periods' => array_map(fn (string $month): array => [
                'month' => $month,
                'label' => CarbonImmutable::createFromFormat('!Y-m', $month)->format('M-y'),
                'rows' => $rowsByMonth->get($month, collect())->all(),
            ], $months),
            'generated_at' => CarbonImmutable::now(),
        ];
    }

    public function recordReportAccess(array $report, User $actor, string $format): void
    {
        $this->audit->record($actor, $actor, 'cmc.sdm_summary.'.$format, after: [
            'months' => $report['months'], 'types' => $report['types'],
            'row_count' => count($report['rows']), 'total_sdms' => $report['totals']['total'],
        ]);
    }
}
