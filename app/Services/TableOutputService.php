<?php

namespace App\Services;

use App\Models\User;
use App\Support\TableWorkbook;

final class TableOutputService
{
    public function __construct(private TableWorkbook $workbook, private AuditService $audit) {}

    public function recordOutput(array $table, User $actor, string $format): void
    {
        $this->audit->record($actor, $actor, $format === 'print' ? 'table.print_requested' : 'table.exported', after: [
            'column_count' => count($table['columns']),
            'row_count' => count($table['rows']),
        ]);
    }

    public function writeWorkbook(array $table, string $destination): void
    {
        $this->workbook->write($table, $destination);
    }
}
