<?php

namespace Tests\Unit;

use App\Support\TableWorkbook;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\TestCase;

class TableWorkbookTest extends TestCase
{
    public function test_report_columns_store_editable_dates_and_amounts_and_preserve_identifiers_as_text(): void
    {
        $table = [
            'title' => 'Pending SDMs',
            'columns' => ['S.No.', 'Date', 'File No.', 'Penalty', 'Discrepancies'],
            'types' => ['integer', 'date', 'text', 'money', 'text'],
            'rows' => [
                ['1', '10-Oct-2026', '00123', '1200.50', '=1+2'],
                ['2', '—', '00000', '0', null],
                ['3', null, '00234', '—', ''],
            ],
        ];
        $file = tempnam(sys_get_temp_dir(), 'sdm-table-');

        try {
            (new TableWorkbook)->write($table, $file);
            $book = IOFactory::load($file);
            $sheet = $book->getActiveSheet();

            $this->assertSame(1, $sheet->getCell('A2')->getValue());
            $this->assertSame(DataType::TYPE_NUMERIC, $sheet->getCell('B2')->getDataType());
            $this->assertSame('10-Oct-2026', $sheet->getCell('B2')->getFormattedValue());
            $this->assertSame('00123', $sheet->getCell('C2')->getValue());
            $this->assertSame(1200.5, $sheet->getCell('D2')->getValue());
            $this->assertSame(DataType::TYPE_STRING, $sheet->getCell('E2')->getDataType());
            $this->assertSame('=1+2', $sheet->getCell('E2')->getValue());
            $this->assertSame('—', $sheet->getCell('B3')->getValue());
            $this->assertSame('0.00', $sheet->getCell('D3')->getFormattedValue());
            $this->assertSame('', $sheet->getCell('B4')->getFormattedValue());
            $this->assertSame('—', $sheet->getCell('D4')->getValue());
            $book->disconnectWorksheets();
        } finally {
            unlink($file);
        }
    }
}
