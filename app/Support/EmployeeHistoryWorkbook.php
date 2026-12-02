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
            $sheet->mergeCells('A1:L1')->setCellValueExplicit('A1', $report->heading, DataType::TYPE_STRING);
            $sheet->fromArray(array_values($report::COLUMNS), null, 'A2');
            $widths = [7, 14, 14, 9, 12, 21, 14, 20, 38, 22, 14, 13, 16];
            foreach ($widths as $index => $width) {
                $sheet->getColumnDimension(chr(65 + $index))->setWidth($width);
            }

            $row = 2;
            foreach ($report->rows as $record) {
                $row++;
                foreach (array_keys($report::COLUMNS) as $index => $key) {
                    $cell = chr(65 + $index).$row;
                    $value = $record[$key];
                    if ($key === 'cumulative') {
                        $formula = $row === 3 ? '=SUM(L3)' : '=SUM(M'.($row - 1).',L'.$row.')';
                        $sheet->setCellValue($cell, $formula);
                    } elseif ($value instanceof DateTimeInterface) {
                        $sheet->setCellValue($cell, Date::PHPToExcel($value));
                    } elseif (is_string($value)) {
                        $sheet->setCellValueExplicit($cell, $value, DataType::TYPE_STRING);
                    } elseif ($value !== null) {
                        $sheet->setCellValue($cell, $value);
                    }
                }
            }

            $sheet->getStyle('A1:L1')->getBorders()->getOutline()->setBorderStyle(Border::BORDER_THIN);
            $sheet->getStyle("A2:M{$row}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
            $sheet->getStyle('A1:M2')->getFont()->setBold(true);
            $sheet->getStyle('A1:M2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)
                ->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
            $sheet->getStyle('A2:L2')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('C0C0C0');
            $sheet->getStyle('M2')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
            $sheet->getStyle("A3:M{$row}")->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_BOTTOM);
            foreach (['A', 'B', 'K'] as $column) {
                $sheet->getStyle("{$column}3:{$column}{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            }
            $sheet->getStyle("B3:B{$row}")->getNumberFormat()->setFormatCode('dd-mmm-yy');
            foreach (['C', 'G'] as $column) {
                $sheet->getStyle("{$column}3:{$column}{$row}")->getNumberFormat()->setFormatCode('@');
                $sheet->getStyle("{$column}3:{$column}{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
            }
            $sheet->getRowDimension(1)->setRowHeight(20 * max(1, (int) ceil(mb_strwidth($report->heading) / 175)));
            $sheet->getRowDimension(2)->setRowHeight(45);
            $sheet->freezePane('A3');
            $sheet->getPageSetup()->setPaperSize(PageSetup::PAPERSIZE_LETTER)
                ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setFitToWidth(1)->setFitToHeight(0)
                ->setRowsToRepeatAtTopByStartAndEnd(1, 2)->setPrintArea("A1:M{$row}");
            $sheet->getPageMargins()->setTop(0.4)->setBottom(0.4)->setLeft(0.3)->setRight(0.3);
            (new Xlsx($book))->save($destination);
        } finally {
            $book->disconnectWorksheets();
        }
    }
}
