<?php

declare(strict_types=1);

use App\Pdf\PdfDocument;
use App\Pdf\PdfPage;
use Tests\Assert;

/**
 * The PDF container itself: is it a file a PDF reader will accept, and does the
 * text survive the trip? The layout is tested in `PlanPdfTest`.
 */
return [
    'a document is a complete PDF: header, objects, xref, trailer, EOF' => static function (): void {
        $document = new PdfDocument();
        $page = $document->addPage();
        $page->text(40, 40, 'Cutting plan');
        $bytes = $document->bytes();

        Assert::true(str_starts_with($bytes, "%PDF-1.4\n"), 'a PDF 1.4 header');
        Assert::true(str_ends_with($bytes, "%%EOF\n"), 'the file must end with %%EOF');
        Assert::contains('/Type /Catalog', $bytes);
        Assert::contains('/Type /Pages', $bytes);
        Assert::contains('/Type /Page ', $bytes);
        Assert::contains('/BaseFont /Helvetica', $bytes);
        Assert::contains('/Encoding /WinAnsiEncoding', $bytes);
        Assert::contains('endstream', $bytes);
        Assert::contains('trailer', $bytes);
    },

    'every xref offset points at the object it claims' => static function (): void {
        // A PDF whose xref is off by a byte is refused by strict readers and
        // "repaired" (silently) by lenient ones. Parse it ourselves: if the
        // arithmetic is wrong, this test fails rather than Excel/Chrome coping.
        $document = new PdfDocument();
        $document->addPage()->text(40, 40, 'page one');
        $document->addPage()->text(40, 40, 'page two');
        $bytes = $document->bytes();

        Assert::same(1, preg_match('/startxref\s+(\d+)\s+%%EOF/', $bytes, $match), 'startxref is present');
        $xref = (int) $match[1];
        Assert::same('xref', substr($bytes, $xref, 4), 'startxref must point at the xref table');

        Assert::same(1, preg_match('/xref\s+0\s+(\d+)\s/', $bytes, $count), 'the xref declares its size');
        $size = (int) $count[1];
        Assert::true($size >= 8, 'two pages means at least eight objects');

        $table = substr($bytes, $xref);
        preg_match_all('/^(\d{10}) (\d{5}) ([nf]) $/m', $table, $entries, PREG_SET_ORDER);
        Assert::same($size, count($entries), 'one entry per object plus the free head');

        for ($number = 1; $number < $size; $number++) {
            $offset = (int) $entries[$number][1];
            Assert::same(
                $number . ' 0 obj',
                substr($bytes, $offset, strlen($number . ' 0 obj')),
                'object ' . $number . ' must start where the xref says'
            );
        }
    },

    'the page count and the media box describe the pages' => static function (): void {
        $document = new PdfDocument();
        $document->addPage();
        $document->addPage();
        $document->addPage();
        $bytes = $document->bytes();

        Assert::contains('/Count 3', $bytes);
        Assert::same(3, substr_count($bytes, '/MediaBox [0 0 595.28 841.89]'));
    },

    'text is escaped, so a bracket cannot break the stream' => static function (): void {
        Assert::same('a \\(b\\) c\\\\d', PdfDocument::escapeText('a (b) c\\d'));
        Assert::same('no newline', PdfDocument::escapeText("no\nnewline"));
    },

    'WinAnsi keeps Ø and ·, and never emits a broken glyph' => static function (): void {
        Assert::same("\xD8" . '12', PdfDocument::toWinAnsi('Ø12'));
        Assert::same("\xB7", PdfDocument::toWinAnsi('·'));
        Assert::same("\xD7", PdfDocument::toWinAnsi('×'));
        Assert::same("\x97", PdfDocument::toWinAnsi('—'));
        Assert::same('B500BWR', PdfDocument::toWinAnsi('B500BWR'));

        // No core-font glyph for these: an arrow becomes "->", anything else "?".
        Assert::same('104 pieces -> 23 bars', PdfDocument::toWinAnsi('104 pieces → 23 bars'));
        Assert::same('?', PdfDocument::toWinAnsi('☃'));
        // A truncated multi-byte sequence must not throw.
        Assert::same('?', PdfDocument::toWinAnsi("\xE2\x82"));
    },

    'widths are Helvetica: digits are equal, letters are not' => static function (): void {
        // Every number in the document is right-aligned, so the digit width is
        // the one that has to be exactly uniform.
        $size = 10.0;
        Assert::same(
            PdfDocument::textWidth('1111', $size),
            PdfDocument::textWidth('8888', $size)
        );
        Assert::true(PdfDocument::textWidth('MMMM', $size) > PdfDocument::textWidth('iiii', $size));
        Assert::same(22.24, round(PdfDocument::textWidth('5555', $size), 2), 'four 556-unit digits at 10 pt');
        Assert::true(PdfDocument::textWidth('Ø12', $size) > PdfDocument::textWidth('12', $size));
    },

    'the same document built twice is byte-identical' => static function (): void {
        // A report is not a build artefact (P3-05): no clock, no random id.
        $build = static function (): string {
            $document = (new PdfDocument())->title('test')->createdAt('2026-12-28T09:15:04Z');
            $page = $document->addPage();
            $page->text(40, 40, 'Ø12 · 2 350 mm — 94.6 %');
            $page->rect(40, 60, 100, 7, [43, 76, 255]);
            return $document->bytes();
        };

        Assert::same(hash('sha256', $build()), hash('sha256', $build()));

        // The stamp follows the plan, not the moment of export.
        $document = (new PdfDocument())->createdAt('2026-12-28T09:15:04Z');
        $document->addPage()->text(40, 40, 'x');
        Assert::contains('/CreationDate (D:20261228091504Z)', $document->bytes());
    },

    'the document title is UTF-16, so an em dash is a dash and not a Š' => static function (): void {
        // Page text is WinAnsi, but /Title is a PDF *text string*: readers
        // decode it as PDFDocEncoding, where 0x97 is "Š". Writing WinAnsi bytes
        // here titled the file "Axumatic RebarCut Š cutting plan".
        $document = (new PdfDocument())->title('Axumatic RebarCut — cutting plan');
        $document->addPage()->text(40, 40, 'x');
        $bytes = $document->bytes();

        Assert::contains('/Title <FEFF0041', $bytes);
        Assert::contains('2014', $bytes, 'the em dash is U+2014');
        Assert::false(strpos($bytes, '/Title (') !== false, 'a literal WinAnsi title is the bug this replaces');
    },

    'UTF-16BE metadata needs no mbstring and keeps Ø and a surrogate pair' => static function (): void {
        Assert::same('<FEFF0041>', PdfDocument::utf16Text('A'));
        Assert::same('<FEFF00D8>', PdfDocument::utf16Text('Ø'));
        Assert::same('<FEFF2014>', PdfDocument::utf16Text('—'));
        Assert::same('<FEFF00B7>', PdfDocument::utf16Text('·'));
        // Outside the BMP: a surrogate pair, not one wide codepoint.
        Assert::same('<FEFFD83DDE00>', PdfDocument::utf16Text('😀'));
        // Malformed input still yields a valid string.
        Assert::same('<FEFF003F>', PdfDocument::utf16Text("\xE2\x82"));
    },

    'a page counts from the top, the file counts from the bottom' => static function (): void {
        // The single most likely place for a sign error: a rectangle 40 pt from
        // the top must become 801.89 pt from the bottom of an A4 page.
        $document = new PdfDocument();
        $page = $document->addPage();
        $page->rect(40, 40, 10, 7, [1, 2, 3]);
        $content = $page->content();

        Assert::contains('40.00 794.89 10.00 7.00 re f', $content);
    },

    'colours come from the palette, not from a second copy of the hex codes' => static function (): void {
        Assert::same([43, 76, 255], PdfPage::rgb('#2B4CFF'));
        Assert::same([217, 222, 234], PdfPage::rgb('D9DEEA'));
        // A malformed colour must not print as black-on-black or divide by zero.
        Assert::same([10, 16, 32], PdfPage::rgb('not-a-colour'));
    },
];
