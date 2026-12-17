<?php

namespace App\Support;

use DateTimeImmutable;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class TableWorkbook
{
    public const MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    /** @param array{title: string, columns: list<string>, rows: list<list<mixed>>, types?: list<'text'|'date'|'integer'|'money'>} $table */
    public function write(array $table, string $destination): void
    {
        $book = new Spreadsheet;
        try {
            $book->getProperties()->setTitle($table['title'])->setDescription('Selected table columns.');
            $sheet = $book->getActiveSheet();
            $sheet->setTitle('Table');
            $lastColumn = Coordinate::stringFromColumnIndex(count($table['columns']));
            $lastRow = count($table['rows']) + 1;
            foreach ($table['columns'] as $index => $label) {
                $column = Coordinate::stringFromColumnIndex($index + 1);
                $sheet->setCellValueExplicit($column.'1', $label, DataType::TYPE_STRING);
                [$width, $format] = match ($table['types'][$index] ?? 'text') {
                    'integer' => [9, '0'],
                    'date' => [16, 'dd-mmm-yyyy'],
                    'money' => [19, '#,##0.00'],
                    default => [24, null],
                };
                $sheet->getColumnDimension($column)->setWidth($width);
                if ($format !== null && $lastRow > 1) {
                    $sheet->getStyle("{$column}2:{$column}{$lastRow}")->getNumberFormat()->setFormatCode($format);
                }
            }
            foreach ($table['rows'] as $rowIndex => $row) {
                foreach ($row as $columnIndex => $value) {
                    // Only server-specified numeric columns opt in. IDs and formula-like text stay literal.
                    $cell = $this->cellValue((string) $value, $table['types'][$columnIndex] ?? 'text');
                    $sheet->setCellValueExplicit([$columnIndex + 1, $rowIndex + 2], $cell, is_string($cell) ? DataType::TYPE_STRING : DataType::TYPE_NUMERIC);
                }
            }
            $sheet->getStyle("A1:{$lastColumn}1")->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
            $sheet->getStyle("A1:{$lastColumn}1")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('356854');
            $sheet->getStyle("A1:{$lastColumn}{$lastRow}")->getAlignment()->setWrapText(true);
            $sheet->freezePane('A2');
            $sheet->setAutoFilter("A1:{$lastColumn}{$lastRow}");
            $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
                ->setFitToWidth(1)->setFitToHeight(0)->setRowsToRepeatAtTopByStartAndEnd(1, 1);
            (new Xlsx($book))->save($destination);
        } finally {
            $book->disconnectWorksheets();
        }
    }

    private function cellValue(string $value, string $type): int|float|string
    {
        if ($type === 'date') {
            $date = DateTimeImmutable::createFromFormat('!d-M-Y', $value);

            return $date && $date->format('d-M-Y') === $value ? Date::dateTimeToExcel($date) : $value;
        }

        return match (true) {
            $type === 'integer' && ctype_digit($value) => (int) $value,
            $type === 'money' && is_numeric($value) => (float) $value,
            default => $value,
        };
    }
}
