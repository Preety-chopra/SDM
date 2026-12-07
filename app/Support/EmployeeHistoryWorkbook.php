<?php

namespace App\Support;

use DateTimeInterface;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class EmployeeHistoryWorkbook
{
    public const MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public function write(EmployeeHistoryReport $report, string $destination): void
    {
        $book = new Spreadsheet;
        try {
            $book->getDefaultStyle()->getFont()->setName('Calibri')->setSize(11);
            $sheet = $book->getActiveSheet()->setTitle('Previous working record');
            $sheet->setShowGridlines(false);
            $sheet->mergeCells('A1:I1')->setCellValueExplicit('A1', $report->heading, DataType::TYPE_STRING);
            $widths = [7, 12, 9, 12, 28, 20, 17, 16, 17];
            foreach ($widths as $index => $width) {
                $sheet->getColumnDimension(chr(65 + $index))->setWidth($width);
            }

            foreach (['name', 'number', 'aadhaar', 'contractor', 'contract'] as $index => $key) {
                $detailRow = $index < 3 ? $index + 2 : $index - 1;
                $labelRange = $index < 3 ? "A{$detailRow}:C{$detailRow}" : "F{$detailRow}:G{$detailRow}";
                $valueRange = $index < 3 ? "D{$detailRow}:E{$detailRow}" : "H{$detailRow}:I{$detailRow}";
                $sheet->mergeCells($labelRange)->mergeCells($valueRange);
                $sheet->setCellValueExplicit(explode(':', $labelRange)[0], $report::DETAIL_LABELS[$key], DataType::TYPE_STRING);
                $value = filled($report->details[$key]) ? $report->details[$key] : '—';
                $sheet->setCellValueExplicit(explode(':', $valueRange)[0], $value, DataType::TYPE_STRING);
                $sheet->getStyle($valueRange)->getFont()->setBold(true);
                $sheet->getStyle($valueRange)->getNumberFormat()->setFormatCode('@');
                $sheet->getStyle($valueRange)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
                $sheet->getRowDimension($detailRow)->setRowHeight(max(
                    $sheet->getRowDimension($detailRow)->getRowHeight(),
                    16 * $this->lines($value, $index < 3 ? 38 : 31) + 4,
                ));
            }
            $sheet->getRowDimension(5)->setRowHeight(16);
            $sheet->fromArray(array_values($report::COLUMNS), null, 'A6');

            $row = 6;
            foreach ($report->rows as $record) {
                $row++;
                $lines = 1;
                foreach (array_keys($report::COLUMNS) as $index => $key) {
                    $cell = chr(65 + $index).$row;
                    $value = $record[$key];
                    if ($key === 'cumulative') {
                        $pointsCell = ($record['pending'] ?? false) ? '0' : 'H'.$row;
                        $sheet->setCellValue($cell, $row === 7 ? '=SUM('.$pointsCell.')' : '=SUM(I'.($row - 1).','.$pointsCell.')');
                    } elseif ($value instanceof DateTimeInterface) {
                        $sheet->setCellValue($cell, Date::PHPToExcel($value));
                    } elseif (is_string($value)) {
                        $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);
                    } elseif ($value !== null) {
                        $sheet->setCellValue($cell, $value);
                    }
                    if (is_string($value)) {
                        $lines = max($lines, $this->lines($value, $widths[$index] - 2));
                    }
                }
                $sheet->getRowDimension($row)->setRowHeight(16 * $lines + 4);
            }

            $sheet->getStyle("A1:I{$row}")->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_CENTER);
            $sheet->getStyle("A2:I{$row}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('E8EBF5');
            foreach ($report->rows->values() as $index => $record) {
                if ($record['pending'] ?? false) {
                    $number = $index + 7;
                    $sheet->getStyle("A{$number}:I{$number}")->getFill()->getStartColor()->setRGB('FEF9C3');
                }
            }
            $sheet->getStyle("A6:I{$row}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
            $sheet->getStyle('A2:I5')->getBorders()->getOutline()->setBorderStyle(Border::BORDER_THIN);
            $sheet->getStyle('A1:I1')->getFont()->setBold(true)->setUnderline('single');
            $sheet->getStyle('A6:I6')->getFont()->setBold(true);
            $sheet->getStyle('A1:I1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle('A6:I6')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            if ($row > 6) {
                $sheet->getStyle("A7:I{$row}")->getAlignment()->setVertical(Alignment::VERTICAL_BOTTOM);
                foreach (['A', 'B', 'G'] as $column) {
                    $sheet->getStyle("{$column}7:{$column}{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                }
                $sheet->getStyle("B7:B{$row}")->getNumberFormat()->setFormatCode('dd-mmm-yy');
                $sheet->getStyle("C7:D{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
                $sheet->getStyle("G7:G{$row}")->getNumberFormat()->setFormatCode('0');
            }
            $sheet->getRowDimension(1)->setRowHeight(22);
            $sheet->getRowDimension(6)->setRowHeight(78);
            $sheet->freezePane('A7');
            $sheet->getPageSetup()->setPaperSize(PageSetup::PAPERSIZE_A4)
                ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setFitToWidth(1)->setFitToHeight(0)
                ->setRowsToRepeatAtTopByStartAndEnd(1, 6)->setPrintArea("A1:I{$row}");
            $sheet->getPageMargins()->setTop(0.4)->setBottom(0.4)->setLeft(0.3)->setRight(0.3);
            (new Xlsx($book))->save($destination);
        } finally {
            $book->disconnectWorksheets();
        }
    }

    private function lines(string $value, int $width): int
    {
        return array_sum(array_map(
            fn (string $line): int => max(1, (int) ceil(mb_strwidth($line) / $width)),
            preg_split('/\R/u', $value),
        ));
    }
}
