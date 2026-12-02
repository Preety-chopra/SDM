<?php

namespace App\Support;

use PhpOffice\PhpWord\Element\Table;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\Settings;

final class RecallLetterWord
{
    public const MIME = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    // A4 width minus two half-inch margins, in twentieths of a point.
    private const WIDTH = 10466;

    public function write(RecallLetterContent $content, string $destination): void
    {
        $document = new PhpWord;
        $document->setDefaultFontName('Arial');
        $document->setDefaultFontSize(10);
        $document->setDefaultParagraphStyle(['spaceAfter' => 0, 'spaceBefore' => 0]);
        $section = $document->addSection(['pageSizeW' => 11906, 'pageSizeH' => 16838, 'marginTop' => 720, 'marginBottom' => 1728, 'marginLeft' => 720, 'marginRight' => 720]);

        // Word has one margin per section. Reserve the extra 1.9 inches once, before the letter.
        $section->addText(' ', null, ['spacing' => 2736, 'spacingLineRule' => 'exact', 'spaceAfter' => 0]);
        $header = $section->addTable(['layout' => 'fixed']);
        $header->addRow();
        $header->addCell(7850)->addText($content->letter->letter_number);
        $header->addCell(self::WIDTH - 7850)->addText($content->date, null, ['alignment' => 'right']);
        $section->addText($content->recipient, ['bold' => true], ['spaceBefore' => 120]);
        foreach (preg_split('/\R/u', (string) $content->letter->agency_address, flags: PREG_SPLIT_NO_EMPTY) as $line) {
            $section->addText($line);
        }
        $section->addText($content->agreement);
        $section->addText($content::SUBJECT, ['bold' => true], ['spaceBefore' => 160, 'keepNext' => true]);
        $section->addText($content::REFERENCE, ['bold' => true]);
        $section->addText($content::INTRO, null, ['spaceBefore' => 160, 'spaceAfter' => 120, 'alignment' => 'both']);

        $table = $section->addTable(['layout' => 'fixed', 'borderSize' => 5, 'borderColor' => '222222', 'cellMargin' => 55]);
        $this->row($table, $content::HEADINGS, true);
        foreach ($content->rows() as $values) {
            $this->row($table, $values);
        }

        $section->addText($content::CLOSING, null, ['spaceBefore' => 100, 'alignment' => 'both']);
        $section->addText($content::REPORT, null, ['spaceBefore' => 90]);
        $section->addText($content::SIGNATORY, ['bold' => true], ['spaceBefore' => 520, 'alignment' => 'right']);
        if (filled($content->letter->copy_to)) {
            $section->addText('Copy to', ['bold' => true], ['spaceBefore' => 100, 'keepNext' => true]);
            foreach (preg_split('/\R/u', $content->letter->copy_to) as $line) {
                $section->addText($line);
            }
        }

        $previous = Settings::isOutputEscapingEnabled();
        try {
            Settings::setOutputEscapingEnabled(true);
            IOFactory::createWriter($document, 'Word2007')->save($destination);
        } finally {
            Settings::setOutputEscapingEnabled($previous);
        }
    }

    private function row(Table $table, array $values, bool $heading = false): void
    {
        $table->addRow($heading ? null : 740, ['tblHeader' => $heading, 'cantSplit' => true]);
        foreach ($values as $i => $text) {
            $width = (int) round(self::WIDTH * RecallLetterContent::COLUMN_PERCENT[$i] / 100);
            $table->addCell($width, ['valign' => 'center'])->addText((string) $text,
                ['bold' => $heading, 'size' => 9], ['alignment' => 'center', 'spaceAfter' => 0]);
        }
    }
}
