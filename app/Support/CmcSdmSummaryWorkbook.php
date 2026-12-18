<?php

namespace App\Support;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class CmcSdmSummaryWorkbook
{
    public const MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public function write(array $report, string $destination): void
    {
        $book = new Spreadsheet;
        try {
            $sheet = $book->getActiveSheet();
            $sheet->setTitle('CMC SDM Summary');
            $pendingEnd = Coordinate::stringFromColumnIndex(count($report['columns']) + 2);
            $processed = Coordinate::stringFromColumnIndex(count($report['columns']) + 3);
            $last = Coordinate::stringFromColumnIndex(count($report['columns']) + 4);
            $sheet->mergeCells("A1:{$last}1")->setCellValue('A1', 'Summary of SDM — CMC');
            $sheet->mergeCells("A2:{$last}2")->setCellValue('A2', 'Submitted months: '.implode(', ', $report['months']));
            $sheet->mergeCells("A3:{$last}3")->setCellValue('A3', 'Types: '.implode(', ', $report['type_labels']).' | Generated: '.$report['generated_at']->format('d M Y H:i T').' | Drafts excluded.');
            foreach (['A' => 'SDM raised in month', 'B' => 'SDM type', $processed => 'Processed', $last => 'Total SDM'] as $column => $label) {
                $sheet->mergeCells("{$column}4:{$column}5")->setCellValue($column.'4', $label);
            }
            $sheet->mergeCells("C4:{$pendingEnd}4")->setCellValue('C4', 'Pending');
            $sheet->fromArray(array_values($report['columns']), null, 'C5');
            $row = 6;
            foreach ($report['periods'] as $period) {
                if ($period['rows'] === []) {
                    $sheet->setCellValueExplicit('A'.$row, $period['label'], DataType::TYPE_STRING);
                    $sheet->mergeCells("B{$row}:{$last}{$row}")->setCellValue('B'.$row, 'No SDMs for the selected types.');
                    $row++;
                }
                foreach ($period['rows'] as $record) {
                    $sheet->setCellValueExplicit('A'.$row, $record['month_label'], DataType::TYPE_STRING);
                    $sheet->setCellValueExplicit('B'.$row, $record['type'], DataType::TYPE_STRING);
                    $sheet->fromArray([...array_values($record['pending']), $record['processed'], $record['total']], null, 'C'.$row, true);
                    $row++;
                }
            }
            $sheet->mergeCells("A{$row}:B{$row}")->setCellValue('A'.$row, 'Grand total');
            $sheet->fromArray([...array_values($report['totals']['pending']), $report['totals']['processed'], $report['totals']['total']], null, 'C'.$row, true);
            $sheet->getStyle("A{$row}:{$last}{$row}")->getFont()->setBold(true);
            $sheet->getStyle("A4:{$last}{$row}")->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
            $sheet->getStyle("A4:{$last}5")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('356854');
            $sheet->getStyle("A4:{$last}5")->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
            $sheet->getStyle("A1:{$last}1")->getFont()->setBold(true)->setSize(16);
            $sheet->getStyle("A4:{$last}{$row}")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $sheet->getStyle("A1:{$last}{$row}")->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_CENTER);
            $sheet->getStyle("C6:{$last}{$row}")->getNumberFormat()->setFormatCode('0');
            foreach (range(1, count($report['columns']) + 4) as $column) {
                $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($column))->setWidth($column === 1 ? 19 : 16);
            }
            $sheet->getRowDimension(1)->setRowHeight(28);
            $sheet->getRowDimension(5)->setRowHeight(42);
            foreach (range(6, $row) as $number) {
                $sheet->getRowDimension($number)->setRowHeight(24);
            }
            $notes = [
                'Raised month uses the first submission date. Counts show the current workflow position, not a historical month-end snapshot.',
                'Processed = SDMs with any recorded Dy. HOD/CMC action, counted once, including returned, forwarded, approved or cancelled SDMs.',
                'Total SDM = all pending columns + processed. Drafts and deleted SDMs are excluded.',
                'Cancelled before Dy. HOD/CMC action: '.$report['totals']['excluded_cancelled'].' (excluded from pending and total).',
            ];
            foreach ($notes as $note) {
                $row++;
                $sheet->mergeCells("A{$row}:{$last}{$row}")->setCellValue('A'.$row, $note);
                $sheet->getStyle("A{$row}")->getAlignment()->setWrapText(true);
                $sheet->getRowDimension($row)->setRowHeight(30);
            }
            $sheet->freezePane('C6');
            $sheet->getPageSetup()->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)->setPaperSize(PageSetup::PAPERSIZE_A4)
                ->setFitToWidth(1)->setFitToHeight(0)->setPrintArea("A1:{$last}{$row}")
                ->setRowsToRepeatAtTopByStartAndEnd(4, 5);
            $sheet->getPageMargins()->setLeft(0.25)->setRight(0.25)->setTop(0.4)->setBottom(0.4);
            (new Xlsx($book))->save($destination);
        } finally {
            $book->disconnectWorksheets();
        }
    }
}
