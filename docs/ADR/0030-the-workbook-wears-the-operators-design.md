# ADR-0030: The workbook wears the operator's design

**Status:** accepted
**Date:** 2026-12-29
**Affects:** `app/Spreadsheet/{CuttingPlanWorkbook,StyleBook,Palette}.php`, `resources/lib/layout.ts`, `tests/php/PlanWorkbookTest.php`, `tools/export_check.py`
**Supersedes:** [ADR-0029](0029-the-workbook-is-a-dashboard.md) in part

## Context

ADR-0029 redrew the export as a dashboard from a generic reference. The operator
then supplied a workbook of their own — `Rebar_Cutting_Plan_Styled_Final_v3.xlsx`,
the same four sheets, the same sentences, a different skin — and one instruction:

> clone this exact excel design end to end for our system everything end to end
> have to be this design … only the exported excel cuz even the design is the
> excel so we clone and make our excel exactly like this excel

The file is the specification, so it was read cell by cell (values, fonts, sizes,
fills, borders, alignments, number formats, merges, widths, row heights, freeze
panes) rather than looked at. It is committed as
[`docs/design/Rebar_Cutting_Plan_Styled_Final_v3.xlsx`](../design/Rebar_Cutting_Plan_Styled_Final_v3.xlsx)
so the next person can diff a new export against the thing it is supposed to
look like.

## The design, as read from the file

| Element | The file's answer |
|---|---|
| Type | `Aptos` 10 pt body, `Aptos` 9 pt labels and headings, `Aptos Display` 24 pt sheet title and 20 pt KPI numbers |
| Header | Four rows on **every** sheet: kicker · title (+ gauge) · context line · one sentence |
| Bands | Brand `#075B4B` for the banner, the section tiles and the group bands; `#0F806A` for a table's column headings |
| Surfaces | `#E7F2EE` context, `#F4F8F6` answer, `#E6F3ED` cards/totals, `#ECF5F0` panel, `#F3F8F5` zebra, `#FFFFFF` |
| Text | `#233A32` body, `#557168` muted, `#587067` labels, `#075B4A` brand text, `#16866B` keep, `#C65B55` lose, `#6F5A2E` on `#F3E7C8` warning |
| Borders | One hairline `#CADAD2` box around **every** cell, `#9BCDB9` around the KPI tiles, white separators inside a drawn bar |
| Rhythm | Row heights 24/42/23/32 for the header, 23/36 for the cards, 25 for a data row, 22 for a key row, 30–32 for small print |
| Summary | Banner + gauge, answer, four mint KPI tiles, a soft panel with *where the steel goes*, **BARS BY DIAMETER** (with a block-character bar per row), **COLOUR KEY** with solid swatches, balance · rules · verified |
| Cutting plan | Group band per diameter, ink header row, one row per bar, per-bar stripes in the colour of the pieces, `Total for Ø…` row, frozen rows 1–3 |
| Patterns | One row per run, `Total · 23 bars`, frozen rows 1–6 |
| Offcuts | Per diameter: rows, then `Keep` / `Scrap` answers, then a gap |

## Decision

**Adopt it whole.** The workbook's look is now a fixed house style owned by
`CuttingPlanWorkbook`, with its colours named for their job (`self::BRAND`,
`self::BAND`, `self::CARD`, `self::ZEBRA`, `self::HAIRLINE`) rather than their
hue, so the next change is a change of one constant and not a hunt through 900
lines.

Two supporting changes made the design expressible:

* `StyleBook` learned a **typeface** (`font`) and a **border colour**
  (`borderColor`). Without them the design was not writable: it uses one
  hairline for tables and another for cards, and two cuts of one typeface.
* `Palette::PIECES` now starts with the file's four swatches
  (`#315FE8`, `#E98243`, `#159B83`, `#8560C7`), and `resources/lib/layout.ts`
  was moved with it — a length is one colour on screen, in the workbook and in
  the PDF, which is the invariant that made the palette a shared constant in the
  first place.

> **Superseded in part by [ADR-0031](0031-the-bars-are-drawn-and-the-grid-stays-on.md).**
> Two of the differences below were rejected by the operator when they saw the
> rendered sheet: **gridlines stay off** (difference 1) is reversed — the sheet
> is a spreadsheet first — and the bars are no longer a stacked run of cells at
> all but **drawn rectangles** in column G, one per cut. Everything else here
> still stands.

### The stacked bar, retired

ADR-0029 drew *where the steel goes* as nine filled cells. This design has no
such bar: it has a soft panel and the sentence. It was not restored, for a
measurable reason — the Summary's columns are 18/27/12/12/14/13/30 wide, so a
bar drawn across them would show the 1.1 % scrap segment **wider** than the
3.9 % offcut beside it. A picture that misstates proportion is worse than a line
that states it, and the design already carries a measured bar where it can be
honest: the 20-character `████…░ 96.8%` in every table row.

### Deliberate differences from the file

1. ~~**Gridlines stay off.**~~ **Reversed** by
   [ADR-0031](0031-the-bars-are-drawn-and-the-grid-stays-on.md): an operator who
   opens a white page cannot tell a table from a margin, so the gridlines stay
   on and the hairline boxes sit on top of them.
2. **Two 9 pt spacers became one 18 pt spacer.** Same gap in pixels, one row
   fewer, so the Summary stays inside its 26-row budget.
3. **The gauge is right-aligned** in the title band (the file leaves it
   left-aligned inside its column, which reads as a stray word).
4. **`scrap` is red and bold on the Offcuts sheet**, in the class column and in
   the summary row, as it is on the Cutting plan; the file prints one of them in
   ink at 10 pt and the other in red at 9 pt for the same fact.
5. **The `Used` cell follows its row's stripe.** In the file two of them are
   white inside a mint row, which reads as a gap in the table.
6. **`Pcs/bar` is blank in the Patterns total**, as in the file — a total of a
   rate is a number with no meaning.

## Consequences

* The four sheets look like one document, and the design is one constant table.
* `PlanWorkbookTest` now also holds the style: typefaces, the five surfaces, the
  hairline, the group-band wording, the kicker on all four sheets.
* `tools/export_check.py` checks the design through openpyxl (banner fill, KPI
  tile fill, the header band above `BARS BY DIAMETER`, a swatch beside the first
  colour-key line), so a future refactor cannot quietly drop it.
* The PDF and the app screens keep their own look. They were out of scope by
  instruction; the piece colours are now shared, so the strips still match.
* The bar layout described here as a stacked strip did not survive contact with
  the operator: see [ADR-0031](0031-the-bars-are-drawn-and-the-grid-stays-on.md)
  for the drawn version and the geometry it is built from.

## Evidence

PHP suite **274 tests / 1 965 assertions, 0 failures** (wasm PHP 8.4.1).
`tools/export_check.py` on a real export: four sheets, 23 bars drawn, 1 104
coloured strip cells, 25-row Summary (26 with a grade note), five patterns
covering 23 bars. `tsc --noEmit`, `npm run build`, `check_frontend.py`,
`check_docs.py`, `pytest` — all clean.
