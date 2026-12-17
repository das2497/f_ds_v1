<?php

namespace App\Services\Spreadsheets;

use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

/**
 * Reads the cell values of every tab of an .xlsx file — just enough of the
 * format for an admin's uploaded product sheet (no formulas, styles or
 * dates are interpreted; a number cell comes back as its stored text).
 * Built on PHP's zip and SimpleXML extensions so no spreadsheet library is
 * needed on the host.
 */
class XlsxReader
{
    private const MAIN_NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const PACKAGE_REL_NS = 'http://schemas.openxmlformats.org/package/2006/relationships';

    private const REL_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /**
     * @return array<string, array<int, array<int, string>>> tab title => rows => cells (indexed by column, gaps filled with '')
     *
     * @throws RuntimeException with an admin-readable reason when the file isn't a readable .xlsx
     */
    public function readAllTabs(string $path): array
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('That file couldn\'t be opened — upload an Excel workbook (.xlsx).');
        }

        try {
            $workbook = $this->xml($zip, 'xl/workbook.xml');
            $rels = $this->xml($zip, 'xl/_rels/workbook.xml.rels');
            $sharedStrings = $zip->locateName('xl/sharedStrings.xml') !== false ? $this->sharedStrings($this->xml($zip, 'xl/sharedStrings.xml')) : [];

            $targets = [];

            foreach ($rels->children(self::PACKAGE_REL_NS)->Relationship as $rel) {
                $target = ltrim($this->attribute($rel, 'Target'), '/');
                $targets[$this->attribute($rel, 'Id')] = str_starts_with($target, 'xl/') ? $target : "xl/{$target}";
            }

            $tabs = [];

            foreach ($workbook->children(self::MAIN_NS)->sheets->sheet as $sheet) {
                $relId = (string) $sheet->attributes(self::REL_NS)['id'];

                if (isset($targets[$relId]) && $zip->locateName($targets[$relId]) !== false) {
                    $tabs[$this->attribute($sheet, 'name')] = $this->rows($this->xml($zip, $targets[$relId]), $sharedStrings);
                }
            }

            return $tabs;
        } finally {
            $zip->close();
        }
    }

    private function xml(ZipArchive $zip, string $name): SimpleXMLElement
    {
        $contents = $zip->getFromName($name);
        $xml = $contents === false ? false : @simplexml_load_string($contents, SimpleXMLElement::class, LIBXML_NONET);

        if ($xml === false) {
            throw new RuntimeException('That file couldn\'t be read as an Excel workbook (.xlsx). Save it from Excel or Google Sheets as .xlsx and try again.');
        }

        return $xml;
    }

    /**
     * @return array<int, string>
     */
    private function sharedStrings(SimpleXMLElement $xml): array
    {
        $strings = [];

        foreach ($xml->children(self::MAIN_NS)->si as $item) {
            $strings[] = $this->text($item);
        }

        return $strings;
    }

    /**
     * @param  array<int, string>  $sharedStrings
     * @return array<int, array<int, string>>
     */
    private function rows(SimpleXMLElement $sheet, array $sharedStrings): array
    {
        $rows = [];
        $sheetData = $sheet->children(self::MAIN_NS)->sheetData;

        foreach ($sheetData->row ?? [] as $row) {
            $cells = [];
            $nextColumn = 0;

            foreach ($row->children(self::MAIN_NS)->c as $cell) {
                $reference = $this->attribute($cell, 'r');
                $column = $reference !== '' ? $this->columnIndex($reference) : $nextColumn;
                $cells[$column] = $this->cellValue($cell, $sharedStrings);
                $nextColumn = $column + 1;
            }

            $filled = $cells === [] ? [] : array_replace(array_fill(0, max(array_keys($cells)) + 1, ''), $cells);
            $rowNumber = $this->attribute($row, 'r') !== '' ? (int) $this->attribute($row, 'r') - 1 : count($rows);
            $rows[$rowNumber] = $filled;
        }

        return $rows === [] ? [] : array_replace(array_fill(0, max(array_keys($rows)) + 1, []), $rows);
    }

    /**
     * @param  array<int, string>  $sharedStrings
     */
    private function cellValue(SimpleXMLElement $cell, array $sharedStrings): string
    {
        $children = $cell->children(self::MAIN_NS);
        $value = isset($children->v) ? (string) $children->v : '';

        return match ($this->attribute($cell, 't')) {
            's' => $sharedStrings[(int) $value] ?? '',
            'inlineStr' => isset($children->is) ? $this->text($children->is) : '',
            'b' => $value === '1' ? 'TRUE' : 'FALSE',
            default => $value,
        };
    }

    /**
     * Plain or rich text: every `<t>` run joined, phonetic hints (`<rPh>`) left out.
     */
    private function text(SimpleXMLElement $item): string
    {
        $children = $item->children(self::MAIN_NS);

        if (isset($children->t)) {
            return (string) $children->t;
        }

        $text = '';

        foreach ($children->r as $run) {
            $text .= (string) $run->children(self::MAIN_NS)->t;
        }

        return $text;
    }

    /**
     * An unprefixed attribute — read through attributes(), since `$element['x']`
     * looks in the element's namespace once it was reached via children(NS).
     */
    private function attribute(SimpleXMLElement $element, string $name): string
    {
        return (string) ($element->attributes()[$name] ?? '');
    }

    /** "C7" => 2 */
    private function columnIndex(string $reference): int
    {
        $letters = strtoupper(preg_replace('/[^A-Za-z]/', '', $reference));
        $index = 0;

        foreach (str_split($letters) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }

        return max(0, $index - 1);
    }
}
