<?php

namespace App\Support;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class TableWorkbook
{
    public const MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public function write(array $table, string $destination): void
    {
        $book = new Spreadsheet;
        try {
            $book->getProperties()->setTitle($table['title'])->setDescription('Displayed rows only; selected columns.');
            $sheet = $book->getActiveSheet();
            $sheet->setTitle('Table');
            foreach ([$table['columns'], ...$table['rows']] as $rowIndex => $row) {
                foreach ($row as $columnIndex => $value) {
                    // Preserve IDs/leading zeros and never interpret user text as formulas.
                    $sheet->setCellValueExplicit([$columnIndex + 1, $rowIndex + 1], $value ?? '', DataType::TYPE_STRING);
                }
            }
            $lastColumn = Coordinate::stringFromColumnIndex(count($table['columns']));
            $lastRow = count($table['rows']) + 1;
            $sheet->getStyle("A1:{$lastColumn}1")->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
            $sheet->getStyle("A1:{$lastColumn}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('356854');
            $sheet->getStyle("A1:{$lastColumn}{$lastRow}")->getAlignment()->setWrapText(true);
            foreach (range(1, count($table['columns'])) as $column) {
                $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($column))->setWidth(24);
            }
            $sheet->freezePane('A2');
            $sheet->setAutoFilter("A1:{$lastColumn}{$lastRow}");
            $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
                ->setFitToWidth(1)->setFitToHeight(0)->setRowsToRepeatAtTopByStartAndEnd(1, 1);
            (new Xlsx($book))->save($destination);
        } finally {
            $book->disconnectWorksheets();
        }
    }
}
