# ADR-0016: A PDF without dependencies — the app writes the file

**Status:** accepted
**Date:** 2026-12-28
**Affects:** `app/Pdf/PdfDocument.php`, `app/Pdf/PdfPage.php`, `app/Pdf/CuttingPlanPdf.php`, `public/index.php`, `tools/export_pdf.php`

## Context

[ADR-0015](0015-the-printed-plan.md) makes a generated PDF a deliverable of the
MVP, and the deployment target is cPanel shared hosting where the app runs from
an uploaded directory. Every PDF library available to PHP would have to arrive
through Composer:

| Library | What it would give us | What it costs |
|---|---|---|
| Dompdf | HTML → PDF, CSS, page breaks | ~12 MB of PHP, `mbstring` + `gd` recommended, 60–120 ms per document |
| TCPDF | Everything, including barcodes | ~30 MB, its own API, no real HTML |
| mPDF | Best HTML support | ~50 MB, `mbstring` + `gd` + `zlib` required |
| wkhtmltopdf | Great fidelity | A 100 MB binary and an X server on the host |

None of them installs here: `composer install` times out against
`repo.packagist.org` in this environment, so any choice of library would be a
dependency the build cannot verify — the same trap that made
[ADR-0002](0002-on-demand-cli-no-resident-worker.md) refuse a resident worker.

What the report actually needs is narrow: **A4, one font family in two weights,
text at known positions, filled rectangles.** No images, no flow layout, no
tables, no links. That is a few hundred lines, not a library.

## Decision

**The app writes the PDF itself, in `app/Pdf/`, with no dependency and no
extensions beyond the PHP core: PDF 1.4, the two standard Helvetica fonts, one
uncompressed content stream per page, and a byte-accurate xref table.**

The writer is deliberately the smallest thing that satisfies ADR-0015:

- **A4 only** (595.28 × 841.89 pt), portrait, one page size, no rotation.
- **Two core fonts**, Helvetica and Helvetica-Bold, referenced by their standard
  names so nothing is embedded. Their widths are a 256-entry table in
  `PdfDocument::textWidth()` — that is what makes right-aligned columns line up.
- **WinAnsi (CP1252) text only**, transcoded by hand because this PHP has no
  `mbstring` and no `iconv`. `Ø`, `·`, `—`, `×`, `›` are in CP1252; an arrow is
  not, so `→` is written as `->` rather than silently lost.
- **Uncompressed streams** — roughly 2.2× bigger than Flate, and greppable:
  the tests read the operators (`re f`, `Tj`) straight out of the file, and a
  support engineer can too.
- **Deterministic**: `/CreationDate` comes from the plan's `created_at`, never
  from the clock, so the same plan exports to the same bytes (P3-05).
- **Page coordinates from the top**, flipped once in `PdfPage` — the report is
  laid out in the order it is read.

## Consequences

**Positive:** no Composer, no `vendor/`, no extensions, nothing to break on a
shared host — the same rule as the rest of the app. The writer is three files and
1 118 lines of thin geometry, fully covered by tests that do not need a PDF
reader. Rendering is fast even in the slow runtime we can measure in: the 12 m
fixture plan (3 pages) builds in **114–221 ms** and a 2 000-bar plan (73 pages,
2.1 MB) in **1.6 s** under php-wasm. The sandbox has no native PHP, so no native
figure is claimed; both sit far inside the request budget either way.

**Negative / accepted costs:** we own the bugs. There is no compression, so a
2 000-bar file is 2.1 MB where Flate would be ~600 KB — acceptable, and the file
opens instantly. No Unicode beyond CP1252, no images, no HTML-to-PDF — if the
report ever needs a logo bitmap or Amharic text, this decision has to be
revisited rather than extended. Font metrics are the standard-14 approximations;
the advance widths are exact, so right-aligned numbers align, but there is no
kerning.

**Neutral:** a real reader is still the judge — `tools/pdf_check.py` opens the
file with pypdf, which is an independent implementation, and the rendered pages
are in `docs/images/`. The PHP tests assert our own structure; the Python check
asserts that a *stranger* can read it.

## Alternatives considered

| Alternative | Why rejected |
|---|---|
| Composer + Dompdf | Cannot install here, so it cannot be verified; 12 MB for 3 pages of text |
| Generate the PDF in the Python engine | Moves a presentation concern into the solver, and the engine has no report of its own |
| Serve the workbook and tell the user to "Print to PDF" | Depends on Excel and a print driver; pagination becomes the driver's decision |
| Compress the streams with `gzcompress` | Present on most hosts but not guaranteed in this sandbox; breaks the greppable tests and the 2.1 MB is not a problem |
| A PDF/A conformance library | Archival conformance is not a site requirement |

## Evidence

- `tests/php/PdfDocumentTest.php` — header, xref offsets point at their objects,
  media box, escaping, WinAnsi, widths, determinism, the top-left flip.
- `tests/php/PlanPdfTest.php` — the report itself, including 2 000 bars.
- `tools/pdf_check.py` — pypdf: `%PDF-1.4`, A4, text with `Ø12`, `Page 1 of 3`.
- `tools/export_pdf.php` — `--bars 2000`: 73 pages, 2 113 901 bytes.
