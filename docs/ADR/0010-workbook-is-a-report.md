# ADR-0010: The Excel export is a designed report, not a printed grid

**Status:** accepted
**Date:** 2026-12-28
**Affects:** `app/Spreadsheet/CuttingPlanWorkbook.php`, `app/Spreadsheet/{Sheet,StyleBook,Palette}.php`, `tools/export_check.py`, `tools/render_workbook.py`, `docs/API.md` §2.6

## Context

The first workbook worked: three sheets, one row per stock bar, a bar drawn to
scale out of 48 painted cells, real numbers in real cells, opened and verified
with openpyxl. The customer opened it and rejected it anyway:

> "the excel needs improvements it doesn't look like excel we need a clean
> interface, header and easy to instantly see and catch the necessary things"

The screenshot showed what was wrong, and none of it was a data bug:

1. **The answer was not first.** The bar count, the utilisation and the waste
   were scattered through a fact table and a waste table, so a reader had to
   scan to find the one number they opened the file for.
2. **Merged cells left debris.** A title merged across the sheet, then an
   autofilter over a table whose header row had merges, produced truncated text
   ("PROVEN_OPTIMAL · every diameter at its certified lower bo…") and arrows
   that suggest a data region where there is none.
3. **Grid, not sections.** Every table carried a full light box, so five blocks
   of different importance all looked equally important. Nothing said "this
   section ends here".
4. **Machine words on the page.** `PROVEN_OPTIMAL` is the label the engine
   stores; it is not something a site engineer reads.
5. **Waste shares without a denominator.** `0.9 %` next to `0.0 %` reads as an
   error until you know both are shares of the steel *bought*.

## Decision

Structure the workbook as a report and keep the design rules few enough to hold:

1. **Every sheet opens with a banner** — brand kicker, sheet title, one context
   line (file, stock, date) — filled in the ink colour so the first thing on the
   page is a header, not a cell. It is one merge per line, no nested merges.
2. **Answer first, at the top.** The plain-language answer line ("104 pieces →
   23 bars of 12 000 mm … 94.6 % used") sits under the banner in brand ink, and
   four KPI figures follow on one soft band: bars to buy (the loud one, 26 pt),
   utilisation, reusable offcut, mass. A caption under the band explains what
   the numbers are shares of.
3. **Sections, not a grid.** Each block gets a small-caps heading with a single
   hairline rule under it (`THE ORDER`, `BY DIAMETER`, `WHERE THE STEEL GOES`,
   `COLOUR KEY`, `CHECKED BEFORE IT WAS STORED`) and one blank row between
   blocks. Tables use a bottom rule per row, never a box.
4. **No autofilter, no gridlines, no cell borders as decoration.** Those are the
   three things that made the old sheet read as a spreadsheet.
5. **One colour language.** A cut length has one colour in the summary key, on
   the screen, and in the strip drawn beside each bar. Only three other colours
   appear: brand soft for the KPI band and group banners, pale green for a
   reusable offcut, pale red for scrap.
6. **Machine labels are translated.** `PROVEN_OPTIMAL` → "proven optimal ·
   every diameter at its proven minimum number of bars". The raw label stays in
   the JSON, where a machine reads it.
7. **A cut mark on the drawing.** Equal pieces of one length share one colour,
   so a bar of four 2 350 mm pieces used to read as a single block. The strip now
   paints a white right edge wherever one piece ends and the next begins — the
   bar is still drawn to scale, but it can be counted by eye.
8. **Print settings per sheet.** Summary and Offcuts print portrait, Cutting
   plan landscape, each fitted to one page wide and as many pages tall as it
   needs; the first sheet is the selected tab.

The writer grew three things to make this possible, all of them generic:
`StyleBook` gained border variants `all|bottom|right` (with a white separator
colour for cut marks), and `Sheet` gained `printSetup()`, `defaultTab()` and
`zoom()`. Nothing customer-specific lives in the writer.

## What it looks like

Both images are approximations painted by `tools/render_workbook.py` from the
12 m fixture — close enough to judge hierarchy and colour, not a substitute for
opening the file in Excel.

![Summary sheet: ink banner, answer line, four KPI figures, then named sections](../images/workbook-summary.png)

![Cutting plan: one row per bar, each drawn to scale with a white cut mark between pieces](../images/workbook-cutting-plan.png)

## Consequences

* The workbook is judged by looking at it, and this sandbox has no Excel and no
  LibreOffice. `tools/render_workbook.py` paints the sheets from openpyxl —
  fills, merges, widths, heights, alignment, bold, font size, number formats —
  into a PNG so layout can be seen and iterated. It is a design aid, not a test:
  it does not wrap text the way Excel does, and it is never quoted as proof that
  Excel renders correctly.
* `tools/export_check.py` now asserts the design, not just the data: banner and
  title in place, answer above the tables, four KPI cards present, the named
  sections present, no autofilter, no gridlines, landscape cutting plan, and
  every bar still drawn.
* Tests assert the same invariants in the XML (`tests/php/PlanWorkbookTest.php`
  — 6 new assertions across 3 new tests), so a refactor that reintroduces an
  autofilter or flattens the sections fails the suite rather than the customer.
* A report has a shape the data does not force: when a plan has 52 bars the
  layout must not change. The 6 m fixture is exported and checked for that.
* Cost accepted: the summary is no longer a flat machine-readable table. If a
  later feature needs one (a CSV of the summary), it should be built from the
  plan, not by reading this sheet.

## Alternatives rejected

* **PhpSpreadsheet styles.** Not installed, needs `ext-zip`, and cannot run in
  this sandbox — the same reason the writer is hand-rolled at all.
* **Charts (a bar chart per diameter).** Excel charts would need chart XML and
  a drawing part; the painted strip already shows the bar to scale, and it
  survives being copy-pasted into an email or a printed sheet.
* **One sheet instead of three.** The cutting list is 52 rows on 6 m stock; put
  on one page it buries the summary. Three tabs, each with a job.
