<?php

namespace App\Support;

use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class RecallLetterWorkbook
{
    public const MIME = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';

    public function write(RecallLetterContent $content, string $destination): void
    {
        $book = new Spreadsheet;
        $book->getDefaultStyle()->getFont()->setName('Arial')->setSize(10);
        $sheet = $book->getActiveSheet()->setTitle('Recall letter');
        $sheet->setShowGridlines(false);
        $sheet->getPageMargins()->setTop(2.4)->setBottom(1.2)->setLeft(0.5)->setRight(0.5)->setHeader(0)->setFooter(0);
        $sheet->getPageSetup()->setPaperSize(PageSetup::PAPERSIZE_A4)->setOrientation(PageSetup::ORIENTATION_PORTRAIT)
            ->setFitToWidth(1)->setFitToHeight(1);

        // Leave a small rounding allowance for Excel's character-based column widths.
        foreach ($content::COLUMN_PERCENT as $i => $percent) {
            $sheet->getColumnDimension(chr(65 + $i))->setWidth(7.10 * $percent / 100, 'in');
        }
        $sheet->mergeCells('A1:F1')->mergeCells('G1:H1');
        $sheet->setCellValueExplicit('A1', $content->letter->letter_number, DataType::TYPE_STRING);
        $sheet->setCellValueExplicit('G1', $content->date, DataType::TYPE_STRING);
        $sheet->getStyle('A1')->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
        $sheet->getStyle('G1')->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT)->setVertical(Alignment::VERTICAL_TOP);
        $sheet->getRowDimension(1)->setRowHeight(8 + 13 * $this->lines($content->letter->letter_number, 62));

        $row = 2;
        $this->paragraph($sheet, $row++, $content->recipient, bold: true);
        foreach (preg_split('/\R/u', (string) $content->letter->agency_address, flags: PREG_SPLIT_NO_EMPTY) as $line) {
            $this->paragraph($sheet, $row++, $line);
        }
        $this->paragraph($sheet, $row++, $content->agreement, extra: 8);
        $this->paragraph($sheet, $row++, $content::SUBJECT, bold: true);
        $this->paragraph($sheet, $row++, $content::REFERENCE, bold: true, extra: 8);
        $this->paragraph($sheet, $row++, $content::INTRO, extra: 6);

        $first = $row;
        $this->tableRow($sheet, $row++, $content::HEADINGS, true);
        foreach ($content->rows() as $values) {
            $this->tableRow($sheet, $row++, $values);
        }
        $range = 'A'.$first.':H'.($row - 1);
        $sheet->getStyle($range)->getBorders()->getAllBorders()->setBorderStyle(Border::BORDER_THIN);
        $sheet->getStyle($range)->getFont()->setSize(9);
        $sheet->getStyle($range)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        $lastEmployee = $row - 1;

        $this->paragraph($sheet, $row++, $content::CLOSING, extra: 6);
        $this->paragraph($sheet, $row++, $content::REPORT);
        $sheet->getRowDimension($row++)->setRowHeight(26);
        $this->paragraph($sheet, $row, $content::SIGNATORY, bold: true);
        $sheet->getStyle('A'.$row++)->getAlignment()->setHorizontal(Alignment::HORIZONTAL_RIGHT);
        if (filled($content->letter->copy_to)) {
            $this->paragraph($sheet, $row++, 'Copy to', bold: true);
            foreach (preg_split('/\R/u', $content->letter->copy_to) as $line) {
                // Merged cells have a maximum row height, so let very long recipient lines span rows.
                foreach (explode("\n", Str::wordWrap($line, 90, "\n", true)) as $part) {
                    $this->paragraph($sheet, $row++, $part);
                }
            }
        }
        $this->setPrintAreas($book, $sheet, $first, $lastEmployee, $row - 1);

        try {
            (new Xlsx($book))->save($destination);
        } finally {
            $book->disconnectWorksheets();
        }
    }

    private function setPrintAreas(Spreadsheet $book, Worksheet $sheet, int $heading, int $lastEmployee, int $lastRow): void
    {
        // Excel margins apply to a worksheet. Keep page one separate so print scaling
        // and printer font metrics cannot change the reserved letterhead area.
        $available = (297 / 25.4 - 2.4 - 1.2) * 72;
        $lastOnFirst = 0;
        for ($row = 1; $row <= $lastRow; $row++) {
            $available -= $sheet->getRowDimension($row)->getRowHeight();
            if ($available < 0) {
                break;
            }
            $lastOnFirst = $row;
        }
        if ($lastOnFirst === $lastRow) {
            $sheet->getPageSetup()->setPrintArea('A1:H'.$lastRow);

            return;
        }
        if ($lastOnFirst === $heading) {
            $lastOnFirst--;
        }
        $continuation = clone $sheet;
        $continuation->setTitle('Continuation');
        $book->addSheet($continuation);
        $sheet->removeRow($lastOnFirst + 1, $lastRow - $lastOnFirst);
        $sheet->getPageSetup()->setPrintArea('A1:H'.$lastOnFirst);
        $continuation->getPageMargins()->setTop(0.5);
        $setup = $continuation->getPageSetup()->setFitToHeight(0);
        if ($lastOnFirst > $heading && $lastOnFirst < $lastEmployee) {
            $continuation->removeRow($heading + 1, $lastOnFirst - $heading);
            $continuation->removeRow(1, $heading - 1);
            $setup->setRowsToRepeatAtTopByStartAndEnd(1, 1);
        } else {
            $continuation->removeRow(1, $lastOnFirst);
            if ($lastOnFirst < $heading) {
                $setup->setRowsToRepeatAtTopByStartAndEnd($heading - $lastOnFirst, $heading - $lastOnFirst);
            }
        }
        $setup->setPrintArea('A1:H'.$continuation->getHighestDataRow());
    }

    private function paragraph(Worksheet $sheet, int $row, string $text, bool $bold = false, int $extra = 0): void
    {
        $cell = 'A'.$row;
        $sheet->mergeCells($cell.':H'.$row)->setCellValueExplicit($cell, $text, DataType::TYPE_STRING);
        $sheet->getStyle($cell)->getFont()->setBold($bold);
        $sheet->getStyle($cell)->getAlignment()->setWrapText(true)->setVertical(Alignment::VERTICAL_TOP);
        $sheet->getRowDimension($row)->setRowHeight(14 * $this->lines($text, 94) + $extra);
    }

    private function tableRow(Worksheet $sheet, int $row, array $values, bool $heading = false): void
    {
        $lines = 1;
        foreach ($values as $i => $text) {
            $cell = chr(65 + $i).$row;
            $sheet->setCellValueExplicit($cell, (string) $text, DataType::TYPE_STRING);
            $lines = max($lines, $this->lines((string) $text, RecallLetterContent::COLUMN_PERCENT[$i]));
        }
        $sheet->getStyle('A'.$row.':H'.$row)->getFont()->setBold($heading);
        $sheet->getRowDimension($row)->setRowHeight(max($heading ? 27 : 40, $lines * 12 + 5));
    }

    private function lines(string $text, int $width): int
    {
        return count(explode("\n", Str::wordWrap($text, $width, "\n", true)));
    }
}
