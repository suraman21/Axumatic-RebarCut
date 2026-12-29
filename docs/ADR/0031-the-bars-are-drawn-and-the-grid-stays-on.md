# 0031 — The bars are drawn, and the grid stays on

**Date:** 2026-12-29 · **Status:** accepted · **Supersedes:** [ADR-0030](0030-the-workbook-wears-the-operators-design.md) in part (its first deliberate difference and its stacked-cell bar)

## Context

[ADR-0030](0030-the-workbook-wears-the-operators-design.md) restyled the workbook to the
operator's own file, `docs/design/Rebar_Cutting_Plan_Styled_Final_v3.xlsx`, and recorded six
deliberate differences. The operator then opened the export beside that file and rejected two
things:

> "It is full of white — it must look like a normal Excel. Visible gridlines, a border on every
> cell, clear rows and columns."

> "The bar layout is not copied correctly."

The first was a design decision we had made against them: ADR-0030 turned Excel's gridlines off
so the sheet would read as a printed report. The operator does not want a report. They want a
spreadsheet that happens to be well designed.

The second was a mistake in mechanism, not taste. Our bars were 48 filled cells in columns 7–54,
each 1.35 characters wide. The design draws its bars: `xl/drawings/drawing1.xml` in the reference
holds **127 `oneCellAnchor` rectangles**, one per cut plus one tail per bar, all anchored in column
G, each 15 px tall with a 1.4 px white outline, sized at 360.7 EMU per millimetre. Cells snap to
the column grid; a 2 350 mm piece and a 2 560 mm offcut cannot be told apart by colouring cells.
That is why ours looked wrong however carefully the fills were chosen.

## Decision

**1. Gridlines stay on, and every cell keeps its box.** A workbook is a spreadsheet before it is a
report. With the grid off, every gap between two blocks becomes a white hole the reader has to
interpret, and a table stops looking like a table. `Sheet` now defaults to gridlines on; nothing in
the workbook turns them off. The hairline `#CADAD2` box on every styled cell stays, so the tables
read as tables on top of the grid rather than instead of it.

**2. The bar layout is drawn, not painted.** `Sheet::rect()` collects rectangles and `Sheet` emits a
drawing part (`xl/drawings/drawingN.xml`), a sheet relationship file, a `<drawing r:id>` element and
a content-type override — the same four pieces Excel itself writes, and the same four the reference
carries. `CuttingPlanWorkbook::segments()` turns one stock bar into the stretches to draw (every cut
in order, then the tail), and `drawBar()` places them:

| | |
|---|---|
| Column | one 64-character layout column, `G` (the reference's width) |
| Track | the whole column, filled `#F0F4F2` with a `#D9E5E0` box |
| Scale | 8 px of padding, then the stock length across 445 px (a 64-character column at 7 px per character plus 5) |
| Bar height | 15 px, 5 px from the top of a 25 pt row |
| Tail | green `#239B73` when reusable, red `#E45A52` when scrap, never thinner than 8 px |
| Outline | 1.4 px white (`w="13335"`) round every shape — this is the cut mark now |

Geometry was checked against the reference, not eyeballed: all 127 shapes match the reference's
position and width to within 0.8 %, and the 8 px minimum tail is the reference's own rule.

**3. The 48-cell strip survives only in the PDF.** `CuttingPlanWorkbook::strip()` still cuts a bar
into cells because `App\Pdf\CuttingPlanPdf` draws with filled rectangles and has no drawing
support (the PDF is out of scope for this design). Both functions read the same plan, so the two
pictures agree even though the mechanisms differ.

## Consequences

- The writer now owns a drawing part. Anything else that wants to draw on a sheet — a highlight
  round a problem bar, a stamp — can, without inventing a new package format.
- `openpyxl` cannot see the drawing: it reports those cells as empty. `tools/export_check.py`
  therefore reads `xl/drawings/drawing1.xml` out of the zip and counts rectangles; an
  openpyxl-only diff must never be trusted for the cutting plan.
- `tools/render_workbook.py` grew the same two things the sheet grew — gridlines and an anchored
  shape painter — because a design aid that cannot show the design is worse than none.
- Two of ADR-0030's six deliberate differences are gone (gridlines off; the stacked bar in cells).
  The other four stand: the merged spacer, the right-aligned gauge, red `scrap` on Offcuts, the
  `Used` cell following its row's stripe, and the blank `Pcs/bar` total.
