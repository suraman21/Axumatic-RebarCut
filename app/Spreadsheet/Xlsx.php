<?php

declare(strict_types=1);

namespace App\Spreadsheet;

/**
 * A small, dependency-free .xlsx writer.
 *
 * Scope is deliberate: this app exports one kind of document — a cutting plan —
 * and it must do so on shared hosting where `ext-zip`, `ext-xml` and Composer
 * packages may be missing. So the file is assembled from strings: a stored zip
 * (`Zip`), inline strings, solid fills, thin borders, frozen headers, merged
 * title cells, column widths, and drawn rectangles for the bar layout. No
 * shared-string table, no themes, no charts, no formulas.
 *
 * The result is standards-based OOXML. `tests/php` checks the XML/package
 * relationships, `tools/export_check.py` opens the real file with openpyxl, and
 * independent readers such as Calamine can read its cells. Visual rendering in
 * Excel, LibreOffice and Google Sheets still needs an application-level check.
 */
final class Xlsx
{
    /** @var list<Sheet> */
    private array $sheets = [];

    private StyleBook $styles;

    /** Fixed document stamp; null means "now" (a generated, not a stored, report). */
    private ?string $createdAt = null;

    public function __construct(private string $creator = 'Axumatic RebarCut')
    {
        $this->styles = new StyleBook();
    }

    /**
     * Stamp the file with the moment the plan was made instead of the moment it
     * was exported.
     *
     * Two exports of the same stored plan must be byte-identical — otherwise a
     * workbook emailed to a client cannot be compared with the one on the
     * server, and `tools/export_check.py` cannot prove reproducibility. The
     * only part of the package that used to follow the clock was this stamp.
     */
    public function createdAt(string $iso): self
    {
        $timestamp = strtotime($iso);
        if ($timestamp !== false) {
            $this->createdAt = gmdate('Y-m-d\TH:i:s\Z', $timestamp);
        }
        return $this;
    }

    /** @param array{rows?:int,cols?:int} $options */
    public function sheet(string $name, array $options = []): Sheet
    {
        $sheet = new Sheet($this->styles, $name, (int) ($options['rows'] ?? 0), (int) ($options['cols'] ?? 0));
        // The first sheet is the one Excel shows when the file opens.
        $sheet->defaultTab($this->sheets === []);
        $this->sheets[] = $sheet;
        return $sheet;
    }

    public function bytes(): string
    {
        if ($this->sheets === []) {
            throw new \LogicException('a workbook needs at least one sheet');
        }

        $entries = [
            '[Content_Types].xml' => $this->contentTypes(),
            '_rels/.rels' => $this->rootRels(),
            'docProps/core.xml' => $this->coreProps(),
            'docProps/app.xml' => $this->appProps(),
            'xl/workbook.xml' => $this->workbookXml(),
            'xl/_rels/workbook.xml.rels' => $this->workbookRels(),
            'xl/styles.xml' => $this->styles->toXml(),
        ];

        $drawings = 0;
        foreach ($this->sheets as $index => $sheet) {
            $entries['xl/worksheets/sheet' . ($index + 1) . '.xml'] = $sheet->toXml();
            if (!$sheet->hasShapes()) {
                continue;
            }
            // A drawing is a part, and the sheet reaches it through its own
            // relationship file — one per sheet that draws something.
            $drawings++;
            $entries['xl/drawings/drawing' . $drawings . '.xml'] = $sheet->drawingXml();
            $entries['xl/worksheets/_rels/sheet' . ($index + 1) . '.xml.rels'] = $this->sheetRels($drawings);
        }

        return Zip::store($entries);
    }

    /** The relationship from a sheet to the drawing it displays. */
    private function sheetRels(int $drawing): string
    {
        return self::declaration()
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing"'
            . ' Target="../drawings/drawing' . $drawing . '.xml"/>'
            . '</Relationships>';
    }

    private function contentTypes(): string
    {
        $overrides = '';
        $drawings = 0;
        foreach ($this->sheets as $index => $sheet) {
            $overrides .= sprintf(
                '<Override PartName="/xl/worksheets/sheet%d.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>',
                $index + 1
            );
            if ($sheet->hasShapes()) {
                $overrides .= sprintf(
                    '<Override PartName="/xl/drawings/drawing%d.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/>',
                    ++$drawings
                );
            }
        }

        return self::declaration()
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
            . '<Override PartName="/docProps/core.xml" ContentType="application/vnd.openxmlformats-package.core-properties+xml"/>'
            . '<Override PartName="/docProps/app.xml" ContentType="application/vnd.openxmlformats-officedocument.extended-properties+xml"/>'
            . $overrides
            . '</Types>';
    }

    private function rootRels(): string
    {
        return self::declaration()
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/package/2006/relationships/metadata/core-properties" Target="docProps/core.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/extended-properties" Target="docProps/app.xml"/>'
            . '</Relationships>';
    }

    private function coreProps(): string
    {
        $now = $this->createdAt ?? gmdate('Y-m-d\TH:i:s\Z');

        return self::declaration()
            . '<cp:coreProperties xmlns:cp="http://schemas.openxmlformats.org/package/2006/metadata/core-properties"'
            . ' xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:dcterms="http://purl.org/dc/terms/"'
            . ' xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance">'
            . '<dc:title>' . self::escape($this->creator . ' — cutting plan') . '</dc:title>'
            . '<dc:creator>' . self::escape($this->creator) . '</dc:creator>'
            . '<cp:lastModifiedBy>' . self::escape($this->creator) . '</cp:lastModifiedBy>'
            . '<dcterms:created xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:created>'
            . '<dcterms:modified xsi:type="dcterms:W3CDTF">' . $now . '</dcterms:modified>'
            . '</cp:coreProperties>';
    }

    private function appProps(): string
    {
        return self::declaration()
            . '<Properties xmlns="http://schemas.openxmlformats.org/officeDocument/2006/extended-properties"'
            . ' xmlns:vt="http://schemas.openxmlformats.org/officeDocument/2006/docPropsVTypes">'
            . '<Application>' . self::escape($this->creator) . '</Application>'
            . '<AppVersion>1.0</AppVersion>'
            . '</Properties>';
    }

    private function workbookXml(): string
    {
        $sheets = '';
        foreach ($this->sheets as $index => $sheet) {
            $sheets .= sprintf(
                '<sheet name="%s" sheetId="%d" r:id="rId%d"/>',
                self::escape($sheet->name),
                $index + 1,
                $index + 1
            );
        }

        return self::declaration()
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"'
            . ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . $sheets . '</sheets>'
            . '<calcPr calcId="171027" fullCalcOnLoad="1"/>'
            . '</workbook>';
    }

    private function workbookRels(): string
    {
        $rels = '';
        foreach ($this->sheets as $index => $sheet) {
            $rels .= sprintf(
                '<Relationship Id="rId%d" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet%d.xml"/>',
                $index + 1,
                $index + 1
            );
        }
        $styleId = count($this->sheets) + 1;

        return self::declaration()
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . $rels
            . sprintf(
                '<Relationship Id="rId%d" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>',
                $styleId
            )
            . '</Relationships>';
    }

    public static function declaration(): string
    {
        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
    }

    public static function escape(string $value): string
    {
        // Excel rejects a handful of control characters outright; drop them
        // rather than hand the user a file that will not open.
        $clean = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value) ?? '';

        return htmlspecialchars($clean, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
    }

    /** 0-based column index → `A`, `B`, … `AA`. */
    public static function column(int $index): string
    {
        $letters = '';
        $index++;
        while ($index > 0) {
            $remainder = ($index - 1) % 26;
            $letters = chr(65 + $remainder) . $letters;
            $index = intdiv($index - 1, 26);
        }
        return $letters;
    }
}
