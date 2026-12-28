# ADR-0012: Cut the workbook back to one screen

**Status:** accepted — amends [ADR-0010](0010-workbook-is-a-report.md) and the presentation in [ADR-0011](0011-three-verification-levels.md)
**Date:** 2026-12-28
**Affects:** `app/Spreadsheet/CuttingPlanWorkbook.php`, `resources/components/PlanView.tsx`, `resources/styles/app.css`, `tools/export_check.py`

## Context

ADR-0010 turned the export from a grid into a report, and ADR-0011 added what a
review asked for: two masses and three verification levels. Each decision was
right on its own; added together the Summary grew to **51 rows across six
sections** — `THE ORDER`, `BY DIAMETER`, `WHERE THE STEEL GOES`,
`MATERIAL MASS`, `COLOUR KEY`, `WHAT IS VERIFIED — AND WHAT IS NOT`.

The customer opened it and said the thing a designer should have caught first:

> "and also what about making it more simplistic and clean instead of adding many
> unnecessary informations and things"

Fair. The sheet had become a document that answers every question ever asked of
it, in the order the questions were asked. The plan screen drifted the same way:
four KPI cards, a composition bar, a legend panel duplicating the composition
legend, five mini-stat chips per diameter, and a verification panel.

Nothing on the sheet was wrong. There was simply too much of it, and importance
had stopped being visible.

## Decision

**The Summary answers one question — how many bars do I buy and how are they
cut — and everything else is a line of small print.**

| Was | Now |
|---|---|
| `THE ORDER` (4 rows: file, plan id, rules, optimality) | folded into the *Rules* line |
| `BY DIAMETER` (8 columns) | `BARS BY DIAMETER`, 5 columns: bars, pieces, cut, used |
| `WHERE THE STEEL GOES` (6-row table) | one *Balance* line: `276.00 = 261.18 + 10.90 + 2.94 + 0.52 + 0.46` |
| `MATERIAL MASS` (table of 6 numbers) | one line under the cards: `303.4 kg bought · 284.3 kg of it cut into pieces` |
| `COLOUR KEY` (header + 4 rows + 2 tail rows) | `COLOUR KEY` without a header row, one swatch per length |
| `WHAT IS VERIFIED — AND WHAT IS NOT` (3-row ledger) | the *Verified* line, still all three levels, still honest |
| 51 rows, 6 sections | **25 rows, 3 blocks, 3 lines** |

The plan screen loses the duplicate legend panel, the five per-diameter chips and
the verification panel; the bar drawings now show eight bars before "and N more"
instead of sixteen. What was checked, what is proven and what is the customer's
own check is one sentence under the drawings — the content of ADR-0011 is kept,
the furniture around it is not.

**Rules that keep it from growing again:**

1. A new fact earns a place only if it changes a decision on site. If it explains
   a number already on the sheet, it is small print, not a table.
2. At most three blocks. The fourth idea becomes a line.
3. The Summary must fit one screen — asserted in the test suite (≤ 26 rows) so a
   table cannot creep back in unnoticed.
4. Machine identifiers (the plan id) drop to six characters of small print; they
   are for support, not for reading.

## Consequences

* The sheet is legible from a metre away: answer, four numbers, table, key,
  three lines.
* Nothing was *removed* from the product, only from the first screen: the waste
  breakdown is still the balance line, the mass reconciliation is still two
  numbers that add up, the verification states are still three named claims, and
  the per-diameter detail is still on the `Cutting plan` and `Offcuts` sheets.
* The test suite now holds the shape, not just the content: `PlanWorkbookTest`
  fails if the Summary grows past 26 rows, if a filter arrow or gridline returns,
  or if any of the three verification claims disappears from the small print.
* `tools/export_check.py` asserts the same on the file openpyxl opens.
* Cost accepted: a reader who wants kerf/trim per diameter has to subtract, and
  the plan id is shortened. Both are details, not decisions.

## Alternatives rejected

* **Keep the ledger and drop the tables.** The ledger said the same thing as the
  Verified line; a panel of three rows to state three words is furniture.
* **One sheet per level of detail** (summary / detail / verification). Three tabs
  is already the right number; a fourth would undo the point.
* **Hide detail behind an autofilter or grouped rows.** That is the spreadsheet
  texture ADR-0010 removed.
