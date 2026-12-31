<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;
use SimpleXMLElement;
use ZipArchive;

final class UserWorkbookReader
{
    /** @return list<array{number: int, values: list<string>}> */
    public function read(string $path): array
    {
        if (! is_file($path) || ! is_readable($path) || filesize($path) > 10 * 1024 * 1024) {
            $this->fail('Specify a readable XLSX file no larger than 10 MB.');
        }

        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            $this->fail('Specify a valid XLSX workbook.');
        }

        try {
            $sheetPath = 'xl/worksheets/sheet1.xml';
            if ($zip->locateName('xl/workbook.xml') !== false) {
                $sheets = $this->xml($zip, 'xl/workbook.xml')->xpath('//*[local-name()="sheet"]');
                if (empty($sheets)) {
                    $this->fail('The workbook has no worksheets.');
                }
                $id = (string) $sheets[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')->id;
                $sheetPath = '';
                foreach ($this->xml($zip, 'xl/_rels/workbook.xml.rels')->children() as $relationship) {
                    if ((string) $relationship['Id'] === $id && (string) $relationship['TargetMode'] !== 'External') {
                        $target = (string) $relationship['Target'];
                        $sheetPath = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
                    }
                }
            }

            $strings = [];
            if ($zip->locateName('xl/sharedStrings.xml') !== false) {
                foreach ($this->xml($zip, 'xl/sharedStrings.xml')->children() as $item) {
                    $strings[] = $this->cellText($item);
                }
            }
            $rows = $this->xml($zip, $sheetPath)->xpath('//*[local-name()="sheetData"]/*[local-name()="row"]');
            if (count($rows) > 10001) {
                $this->fail('Import at most 10,000 user rows at a time.');
            }

            $records = [];
            foreach ($rows as $row) {
                $values = array_fill(0, 4, '');
                foreach ($row->children() as $cell) {
                    if (! preg_match('/^([A-D])[0-9]+$/D', (string) $cell['r'], $matches)) {
                        continue;
                    }
                    if (isset($cell->f) || in_array((string) $cell['t'], ['b', 'e'], true)) {
                        $this->fail('Row '.(int) $row['r'].': formulas, boolean and error cells are not supported.');
                    }
                    $values[ord($matches[1]) - 65] = trim(match ((string) $cell['t']) {
                        's' => $strings[(int) $cell->v] ?? '',
                        'inlineStr' => $this->cellText($cell),
                        default => (string) $cell->v,
                    });
                }
                if (count(array_filter($values, fn (string $value): bool => $value !== '')) > 0) {
                    $records[] = ['number' => (int) $row['r'], 'values' => $values];
                }
            }
            $header = array_shift($records);
            if ($header === null || array_map('mb_strtolower', $header['values']) !== ['name', 'role', 'employee number', 'designation']) {
                $this->fail('The first worksheet headings must be Name, Role, Employee Number, Designation, in that order.');
            }
            if ($records === []) {
                $this->fail('The workbook contains no user records.');
            }

            return $records;
        } finally {
            $zip->close();
        }
    }

    private function xml(ZipArchive $zip, string $name): SimpleXMLElement
    {
        $stat = $zip->statName($name);
        if ($stat === false || $stat['size'] > 20 * 1024 * 1024) {
            $this->fail('The workbook is incomplete or its worksheet is too large.');
        }
        $content = $zip->getFromName($name);
        if ($content === false || stripos($content, '<!DOCTYPE') !== false || stripos($content, '<!ENTITY') !== false) {
            $this->fail('The workbook contains unsupported XML content.');
        }
        $previous = libxml_use_internal_errors(true);
        try {
            $xml = simplexml_load_string($content, SimpleXMLElement::class, LIBXML_NONET);
            if ($xml === false) {
                $this->fail('The workbook contains invalid XML.');
            }

            return $xml;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    private function cellText(SimpleXMLElement $element): string
    {
        return implode('', array_map(fn (SimpleXMLElement $text): string => (string) $text, $element->xpath('.//*[local-name()="t"]')));
    }

    private function fail(string $message): never
    {
        throw ValidationException::withMessages(['file' => $message]);
    }
}
