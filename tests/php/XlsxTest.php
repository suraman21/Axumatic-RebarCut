<?php

declare(strict_types=1);

use App\Spreadsheet\Xlsx;
use App\Spreadsheet\Zip;
use Tests\Assert;

require_once __DIR__ . '/Support/Archive.php';

use function Tests\Support\entries;

return [
    'the zip carries every entry back byte for byte' => static function (): void {
        $zip = Zip::store([
            '[Content_Types].xml' => '<Types/>',
            'xl/workbook.xml' => '<workbook/>',
            'xl/worksheets/sheet1.xml' => str_repeat('<row/>', 50),
        ]);

        $entries = entries($zip);

        Assert::same(['[Content_Types].xml', 'xl/workbook.xml', 'xl/worksheets/sheet1.xml'], array_keys($entries));
        Assert::same(str_repeat('<row/>', 50), $entries['xl/worksheets/sheet1.xml']);
        Assert::same('<Types/>', $entries['[Content_Types].xml']);
    },

    'column letters go past Z the way Excel counts' => static function (): void {
        Assert::same('A', Xlsx::column(0));
        Assert::same('Z', Xlsx::column(25));
        Assert::same('AA', Xlsx::column(26));
        Assert::same('AZ', Xlsx::column(51));
        Assert::same('BA', Xlsx::column(52));
        Assert::same('AB', Xlsx::column(27));
    },

    'XML is escaped and control characters are dropped' => static function (): void {
        Assert::same('Block &amp; &lt;B&gt; &quot;2&quot;', Xlsx::escape('Block & <B> "2"'));
        Assert::same('abc', Xlsx::escape("a\x00\x01\x1Fbc"));
        Assert::same('Ø12 — B500BWR', Xlsx::escape('Ø12 — B500BWR'));
    },

    'a workbook declares its sheets, styles and content types' => static function (): void {
        $book = new Xlsx();
        $first = $book->sheet('Summary');
        $first->cell(1, 1, 'Axumatic', ['bold' => true]);
        $second = $book->sheet('Cutting plan');
        $second->cell(1, 1, 23, ['numFmt' => '#,##0']);

        $entries = entries($book->bytes());

        Assert::same(
            [
                '[Content_Types].xml',
                '_rels/.rels',
                'docProps/core.xml',
                'docProps/app.xml',
                'xl/workbook.xml',
                'xl/_rels/workbook.xml.rels',
                'xl/styles.xml',
                'xl/worksheets/sheet1.xml',
                'xl/worksheets/sheet2.xml',
            ],
            array_keys($entries)
        );

        Assert::contains('<sheet name="Summary" sheetId="1"', $entries['xl/workbook.xml']);
        Assert::contains('<sheet name="Cutting plan" sheetId="2"', $entries['xl/workbook.xml']);
        Assert::contains('/xl/worksheets/sheet2.xml', $entries['[Content_Types].xml']);
        Assert::contains('<c r="A1" s="1" t="inlineStr"><is><t xml:space="preserve">Axumatic</t></is></c>', $entries['xl/worksheets/sheet1.xml']);
        Assert::contains('<c r="A1" s="2"><v>23</v></c>', $entries['xl/worksheets/sheet2.xml']);
        Assert::contains('<b/>', $entries['xl/styles.xml']);
        // '#,##0' is a built-in Excel format (id 3), so it needs no numFmt entry.
        Assert::contains('<xf numFmtId="3"', $entries['xl/styles.xml']);
        Assert::contains('applyNumberFormat="1"', $entries['xl/styles.xml']);
    },

    'fills are de-duplicated and colours are normalised' => static function (): void {
        $book = new Xlsx();
        $sheet = $book->sheet('Strip');
        $sheet->cell(1, 1, '', ['fill' => '#2B4CFF']);
        $sheet->cell(1, 2, '', ['fill' => '2b4cff']);
        $sheet->cell(1, 3, '', ['fill' => '#FF6A2B']);

        $entries = entries($book->bytes());
        $styles = $entries['xl/styles.xml'];

        // 2 mandatory fills (none, gray125) + exactly two solid colours.
        Assert::contains('<fills count="4">', $styles);
        Assert::contains('<fgColor rgb="FF2B4CFF"/>', $styles);
        Assert::contains('<fgColor rgb="FFFF6A2B"/>', $styles);
        // The two spellings of the same colour share one fill.
        Assert::same(1, substr_count($styles, '<fgColor rgb="FF2B4CFF"/>'));
    },

    'frozen headers and column widths reach the sheet' => static function (): void {
        $book = new Xlsx();
        $sheet = $book->sheet('Plan');
        $sheet->width(1, 12.5)->freeze(3, 1)->cell(4, 1, 'Bar');

        $xml = entries($book->bytes())['xl/worksheets/sheet1.xml'];

        Assert::contains('<pane xSplit="1" ySplit="3" topLeftCell="B4" activePane="bottomRight" state="frozen"/>', $xml);
        Assert::contains('<col min="1" max="1" width="12.5" customWidth="1"/>', $xml);
        // Gridlines stay on: a workbook without them reads as a white page.
        Assert::false(strpos($xml, 'showGridLines="0"') !== false, 'gridlines must be on by default');
    },

    'merges are written once and referenced in the sheet' => static function (): void {
        $book = new Xlsx();
        $sheet = $book->sheet('Summary');
        $sheet->cell(1, 1, 'Title')->merge(1, 1, 1, 6);

        $xml = entries($book->bytes())['xl/worksheets/sheet1.xml'];

        Assert::contains('<mergeCells count="1"><mergeCell ref="A1:F1"/></mergeCells>', $xml);
        Assert::contains('<dimension ref="A1:F1"/>', $xml);
    },
];
