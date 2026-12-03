<?php

namespace App\Support;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

final readonly class EmployeeHistoryReport
{
    public const COLUMNS = [
        'sequence' => 'Sr.No.',
        'date' => 'Incident Date',
        'line' => 'Line',
        'station' => 'Station',
        'discrepancies' => 'Discrepancies',
        'action' => 'Proposed Action on outsourced Staff',
        'penalty' => 'Proposed Penalty Amount on Contractor',
        'points' => 'Proposed Negative Points on Outsourced staff',
        'cumulative' => 'Cumulative Negative Points on staff',
    ];

    public const DETAIL_LABELS = [
        'name' => 'Outsourced staff Name:',
        'number' => 'Outsourced staff Emp. No:',
        'aadhaar' => 'Aadhaar:',
        'contractor' => 'Contractor Name:',
        'contract' => 'Contract no:',
    ];

    /** @param array{name: string, number: string, aadhaar: ?string, contractor: string, contract: string} $details */
    public function __construct(public string $heading, public Collection $rows, public array $details) {}

    public function paginate(int $page, array $options): LengthAwarePaginator
    {
        $perPage = 25;
        $count = $this->rows->count();
        $page = max(1, min($page, (int) ceil($count / $perPage)));

        return new LengthAwarePaginator($this->rows->forPage($page, $perPage), $count, $perPage, $page, $options);
    }
}
