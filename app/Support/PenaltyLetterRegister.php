<?php

namespace App\Support;

use App\Enums\StaffAction;
use App\Models\ServiceDeficiencyMemo;
use DateTimeImmutable;
use Illuminate\Support\Str;

final class PenaltyLetterRegister
{
    public const COLUMNS = [
        'sequence' => 'S.No.',
        'date' => 'Date',
        'memo' => 'Memo No.',
        'line' => 'Line',
        'station' => 'Station',
        'name' => 'Employee Name (Mr./Ms.)',
        'number' => 'File No.',
        'aadhaar' => 'Aadhaar Number',
        'discrepancies' => 'Discrepancies',
        'action' => 'Recommended Action',
        'penalty' => 'Penalty on Contractor (in Rs.)',
    ];

    public const TYPES = ['sequence' => 'integer', 'date' => 'date', 'penalty' => 'money'];

    /** Move exact matches into the database query before searching formatted column values. */
    public static function searchCriteria(array $criteria): array
    {
        $filters = $criteria['filters'];
        if (isset($filters['date']) && preg_match('/^\d{2}-[a-z]{3}-(\d{2}|\d{4})$/i', $filters['date'], $matches)) {
            $format = strlen($matches[1]) === 2 ? '!d-M-y' : '!d-M-Y';
            $date = DateTimeImmutable::createFromFormat($format, $filters['date']);
            if ($date && ! DateTimeImmutable::getLastErrors()) {
                $criteria['submitted_on'] = $date->format('Y-m-d');
                unset($filters['date']);
            }
        }

        $aadhaar = OutsourcedStaffIdentifier::aadhaar($filters['aadhaar'] ?? '');
        if ($aadhaar !== null) {
            $criteria['aadhaar_hash'] = OutsourcedStaffIdentifier::hash($aadhaar);
            $filters['aadhaar'] = $aadhaar;
        }

        $criteria['penalty'] = $filters['penalty'] ?? null;
        unset($filters['penalty']);
        $criteria['filters'] = $filters;

        return $criteria;
    }

    public static function row(ServiceDeficiencyMemo $memo, int $sequence): array
    {
        $assessment = $memo->latestApprovedAssessment;
        $action = $assessment->staff_action;
        $number = trim((string) $memo->employee_number);
        $legacyStaff = $memo->legacyStaff ?? null;
        $isAadhaar = OutsourcedStaffIdentifier::aadhaar($number) !== null || preg_match('/^X{4}[\s-]*X{4}[\s-]*\d{4}$/i', $number);

        return [
            'id' => $memo->id,
            'sequence' => $sequence,
            'date' => $memo->submitted_at?->format('d-M-Y') ?? '—',
            'memo' => $memo->serial_number ?: 'SDM #'.$memo->id,
            'line' => LineCode::display($memo->line_code) ?: ($memo->line_name ?: '—'),
            'station' => $memo->station_name ?: '—',
            'name' => self::employeeName($memo->staff_name ?: ($memo->employee_name ?? $legacyStaff?->name), $memo->employee_gender ?? $legacyStaff?->gender),
            'number' => $memo->file_number ?? $legacyStaff?->employee_id ?? ($isAadhaar || $number === '' ? '—' : $number),
            'aadhaar' => $memo->employee_aadhaar ?? ($legacyStaff ? OutsourcedStaffIdentifier::aadhaar($number) : '—'),
            'discrepancies' => $memo->discrepancyDescription() ?: '—',
            'action' => filled($action) ? (StaffAction::tryFrom($action)?->label() ?? Str::headline($action)) : '—',
            'penalty' => $assessment->proposed_total,
        ];
    }

    private static function employeeName(?string $name, ?string $gender): string
    {
        $name = trim((string) $name);
        if ($name === '') {
            return '—';
        }
        if (preg_match('/^(mr|ms|mrs)\.?\s+/i', $name)) {
            return $name;
        }

        return match (mb_strtolower(trim((string) $gender))) {
            'male', 'm' => 'Mr. '.$name,
            'female', 'f' => 'Ms. '.$name,
            default => $name,
        };
    }

    public static function matches(array $row, array $filters): bool
    {
        foreach ($filters as $key => $value) {
            $matches = match ($key) {
                'aadhaar' => str_contains($row[$key], str_replace([' ', '-'], '', $value)),
                default => mb_stripos($row[$key], $value) !== false,
            };
            if (! $matches) {
                return false;
            }
        }

        return true;
    }
}
