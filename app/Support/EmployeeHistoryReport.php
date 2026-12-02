<?php

namespace App\Support;

use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

final readonly class EmployeeHistoryReport
{
    public const COLUMNS = [
        'sequence' => 'Sr.No.',
        'date' => 'Date',
        'memo' => 'Memo No',
        'line' => 'Line',
        'station' => 'Station',
        'name' => 'Employee Name',
        'number' => 'Emp No',
        'aadhaar' => 'Aadhar Number',
        'discrepancies' => 'Discrepancies',
        'action' => 'Recommended Action',
        'penalty' => 'Penalty (in Rs)',
        'points' => 'Negative Points',
        'cumulative' => 'Cumulative Negative Points',
    ];

    public function __construct(public string $heading, public Collection $rows) {}

    public function paginate(int $page, array $options): LengthAwarePaginator
    {
        $perPage = 25;
        $count = $this->rows->count();
        $page = max(1, min($page, (int) ceil($count / $perPage)));

        return new LengthAwarePaginator($this->rows->forPage($page, $perPage), $count, $perPage, $page, $options);
    }
}
