# ADR-0029: The workbook is a dashboard, not a table with a title

**Status:** accepted
**Date:** 2026-12-29
**Affects:** `app/Spreadsheet/CuttingPlanWorkbook.php`, `tests/php/PlanWorkbookTest.php`
**Extends:** [ADR-0010](0010-workbook-is-a-report.md), [ADR-0012](0012-cut-the-report-back-to-one-screen.md)
**Superseded in part by:** [ADR-0030](0030-the-workbook-wears-the-operators-design.md) — the operator's own styled
workbook replaced the look; the stacked utilisation strip is gone (see ADR-0030's reason), the
block-character bar per row survives.

## Context

The exported workbook already had a header band, four KPI cards, a bars-by-
diameter table, a colour key and three lines of small print. The operator's note
was blunt: *"we need to completely recreate the excel file design from scratch"*,
with a reference — a budget dashboard: a dark banner, a strip of big numbers, a
panel per section, donuts and bars, tables with dark header rows.

The reference's *language* is what is being asked for, and it is the right one
for a document read by a foreman: a number you can see beats a number you have to
find.

## Decision

Redraw the Summary as a dashboard in that language, using the primitives an
`.xlsx` always has — fills, borders, merges, widths, number formats, block
characters — and **no chart parts**:

* **The banner carries the verdict**: `94.6% used` in the top-right of the dark
  band, at 22 pt, before a single cell of the table is read.
* **Section headings are tiles** (white caps on the brand blue), and **column
  headers are ink bands** — one header language across all four sheets, so a
  table is recognisable before it is read.
* **A stacked bar, *Where the steel goes***: nine cells shared out between cut,
  reusable offcut, scrap and kerf/trim by largest remainder, with at least one
  cell for any segment that exists. One glance shows that 94.6 % of the steel
  leaves as bars and 1.1 % as scrap — which is what the reference's donut is for.
* **A bar next to every percentage**: `███████████████████░ 96.8%` in the
  bars-by-diameter table and on the total line. A column of percentages is read;
  this is seen.
* The two masses stay on the line under the bar, in the words the tests and the
  PDF already use ("303.4 kg bought · 284.3 kg of it cut into pieces").

### Why not real charts

A chart in an `.xlsx` is not a style: it is a drawing part, a chart part, two
relationship files and a content-type entry, and it has to survive Excel,
LibreOffice, Google Sheets and the offline viewers used on site. This writer is a
zip of strings with no dependencies by design
([ADR-0016](0016-a-pdf-without-dependencies.md), and `Xlsx`'s own contract). A
chart part would be the first thing in the package that any of those four could
silently drop. Cell fills and block characters cannot be dropped, print exactly
as they look, and are byte-identical between exports — which
`tools/export_check.py` relies on.

## Consequences

* The Summary is still one screen: **26 rows**, the contract asserted by
  `PlanWorkbookTest` and `tools/export_check.py`.
* Nothing is computed in the workbook: every visual is derived from numbers the
  plan already stores, so a screenshot of the workbook and the app cannot
  disagree.
* The design language (ink band, brand tiles, accent KPI cards, bars) is now
  shared by the Summary and the three data sheets, so the four tabs look like one
  document.

## Evidence

`PlanWorkbookTest` (four sheets, order, headings, the summary stays ≤ 26 rows,
mass wording), `tests/php/XlsxTest` (the writer still emits valid parts),
`tools/export_check.py` (opens the real file with openpyxl: sheets, title,
headings, row budget). Regenerated `tests/fixtures/bbs` untouched — the workbook
is not a fixture.
