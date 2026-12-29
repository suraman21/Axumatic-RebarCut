# ADR-0021: A sheet that explains itself — notes, borrowed headings, and one row per file

**Status:** accepted
**Date:** 2026-12-28
**Affects:** `optimizer/bbs.py`, `app/Import/{PythonBbsReader,ImportAttention}.php`, `app/Http/SchedulesApi.php`, `resources/api/client.ts`, `resources/components/SchedulePreview.tsx`, `resources/pages/Schedules.tsx`

## Context

[ADR-0020](0020-confidence-questions-and-what-may-not-reach-a-plan.md) made
uncertainty loud: anything the reader is not sure of becomes a question, and the
plan waits. That rule is right, and it produced a new failure mode, visible on a
real messy workbook (`Axumatic-RebarCut-Messy-Import-Test.xlsx`, "Workshop
Register"):

- The sheet explains itself in three legend lines printed under the table —

  > `1) Lengths are not all in the same unit.`
  > `2) Quantities may contain text such as "pcs".`
  > `3) A repeated header appears before the second block.`

  The reader took each of them for a bar, so the preview showed bar marks
  `1)`, `2)`, `3)` and three rows "needing attention". The legend about the unit
  was then quoted back as the *reason* the diameter column could not be read:
  *"Diameter is not a number ("Lengths are not all in the same unit."…)"*.
- The second block repeated its heading with the quantity name lost
  (`Bar mark | Bar dia | Length`). The block still held the quantity in the next
  column, so the reader asked about a column whose heading was printed **four
  rows above it, in the same column, in the block above**.
- A `SUB TOTAL` row directly above the next block's heading was merged into that
  heading, inventing a column headed `28` and reporting the table as starting on
  the totals row.
- The column note said things the sheet contradicted: `Diameter is not a number`
  beside a column of `16 mm` values, and it named the column `column D` while a
  `Qty` heading sat in the same column one block up.
- The same file, uploaded again while the operator fixed the preview, appeared
  three times in the import history.

Each one is an instance of the same defect: **the preview told the operator
something that was not true about their own sheet**, which is the failure the
confidence rules exist to prevent. A question is only honest if it is the *right*
question.

## Decision

**A line that is a sentence is commentary, not a bar; a heading that exists in
the sheet is read from the sheet; a total is never a heading; and a question may
only be asked about something the sheet does not answer — in the sheet's own
words.**

1. **Notes are not bars.** A row with no measurement anywhere in it and at least
   one sentence (`_prose`: ≥ 4 words, ≥ 15 characters, not ending in a number) is
   a note line. It is listed in `skipped[]` with `reason: "note"`
   (`note_rows_skipped`, an info note), never parsed as a row, never asked about.
   Notes are collected inside each table's span **and** in the gaps between
   tables (`_gap_notes`), so the same legend is counted whether it follows the
   last bar immediately, sits one blank row down, or follows a totals row. The
   preview lists them under "N note lines skipped — show them" with the reason
   *"a note printed inside the table, not a bar"*.
2. **A subtotal is arithmetic, not a heading.** A row carrying a footer label
   (`SUB TOTAL`, `GRAND TOTAL`, `S/Total`, `Σ`) may not be part of a heading
   block, so it cannot contribute a column name or move the table's start row.
3. **A heading present in the sheet is used, not asked about.** When a block
   repeats its heading and loses a name, `borrow_headings()` looks one block up
   for a heading in the *same column*, requires at least two headings that line
   up and evidence ≥ 1.3 from the values below, and adopts it with
   `match: "assumed"`, `confidence: "high"` and `borrowed_from_row`. The preview
   says so once: *"“Qty” completed from the block above (heading row 4)"*. A
   borrowed column is not also reported as "read from the values" — one column,
   one story.
4. **The question is written about the column, in the sheet's words.** A question
   carries the heading from any readable block on the sheet (`heading_at`), not
   the bare letter, and `heading_known` says whether that heading *names* the
   field. The sentence then follows the facts:
   - the heading names the field, the values do not agree →
     *"the heading “Bar dia” says this is the diameter, and its values do not all
     agree with it"*;
   - the heading is not a name the reader knew →
     *"is not a name the reader knew, so the column was read from its values
     (16, 12), which look like bar diameters"*;
   - there is no heading at all → *"the column has no heading"*.
   Never *"Diameter is not a number"* about a column of numbers.
5. **A field with an open question is not also described as read.** It appears in
   `columns_interpreted` only when it was not asked about and not borrowed.
6. **An incomplete table says what it has.** `tables_incomplete[]` carries `has`
   as well as `missing` (*"The table starting on row 4 has no cutting length or
   quantity column (it has diameter)"*).
7. **A question offers real choices.** Every option carries the column's heading
   and its sample values, `PythonBbsReader` keeps both, and when two columns would
   both do the sentence names them: *"The column is not picked for you: “X” or
   “Y” (16, 12) would do."* A choice between "column E" and "column F" is not a
   choice.
8. **One file is one row.** `GET /api/uploads` groups by the SHA-256 of the bytes:
   `copies`, `copy_ids`, and `bars_needed` found across all copies. The screen
   says *"the same file was imported 3 times"*. Re-importing while fixing a
   preview is normal; being shown three identical rows and asked to guess is not.

## Alternatives considered

- **Require every legend line to be deleted from the workbook.** Rejected: it is
  the operator's sheet, the legend is useful, and the philosophy is to support any
  workbook, not a tidy one.
- **Treat a sentence as a bar with three problems and let the operator skip it.**
  Rejected — that is exactly what produced the screenshot: three false rows, three
  false problems, and a plan total the operator had to reason about.
- **Ask about the repeated block's quantity column** (it has no heading). Rejected:
  the heading is in the sheet, in the same column, one block above. Asking is not
  cautious, it is noise — and it teaches the operator to answer without reading.
- **Borrow the heading silently.** Rejected: the reader's job is to say what it
  did. The borrowing is announced once, with the row the heading came from, and
  the values still have to agree with it.
- **Merge a totals row into the next heading** (the behaviour that invented
  column `28`). Rejected: a total is arithmetic; the row above a heading is not
  the heading.
- **Delete the duplicate uploads from history.** Rejected: one copy may be the one
  with the plan. Folding them into one row and keeping every id keeps the plan
  reachable and the list honest.
- **Deduplicate at upload time** (return the existing record for the same bytes).
  Deferred: folding is enough for the visible problem and keeps every id stable;
  storage compaction is a separate concern (`TASKS.md` P4).

## Consequences

- `skipped[]` now has three reasons — `summary`, `note`, `repeat` — and the
  preview renders each with the sentence that explains it.
- `stats.rows` is the number of rows read, not the row span, so a file with one
  subtotal no longer reports *"4 summary rows skipped"* against a table of four
  bars.
- The two new info notes (`note_rows_skipped`, `columns_borrowed`) are registered
  in `ImportAttention`, so a payload from an older reader degrades to "no such
  note" rather than a crash.
- The regression tests are built from the reported workbook's *shapes*, not the
  file: the legend inside a block, one blank row below a block, under a totals
  row; a repeated short header; a totals row above the next heading; two columns
  that would both do. Six Python tests and seven PHP tests hold the behaviour
  (`tests/test_bbs.py::AdversarialWorkbookTests`, `tests/php/{RowValidator,
  PythonBbsReader,SchedulesApi}Test.php`).
- The baseline workbook must not move: `footing-schedule.xlsx` still reads 8 rows,
  104 pieces, 261 180 mm, zero questions, every column `high`.
