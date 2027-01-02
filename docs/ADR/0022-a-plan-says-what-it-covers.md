# ADR-0022: A plan says what it covers

**Status:** accepted — CSV export references superseded by [ADR-0032](0032-the-ingestion-and-export-contract.md)
**Date:** 2026-12-29
**Affects:** `optimizer/bbs.py`, `app/Import/{PythonBbsReader,BbsReader,ImportAttention,ImportPreview}.php`, `app/Http/SchedulesApi.php`, `app/Job/{OptimisationService,PlanText,PlanCsv}.php`, `app/Pdf/CuttingPlanPdf.php`, `app/Spreadsheet/CuttingPlanWorkbook.php`, `resources/api/client.ts`, `resources/components/{SchedulePreview,PlanView,RunForm}.tsx`

## Context

An operator imported the same workbook twice: once with the columns mapped by
hand, once automatically. The manual plan was the whole schedule —

> **104 pieces → 23 bars of 12 000 mm (Ø12: 16, Ø16: 7) · 94.6 % used**

— and the automatic plan of the same file was a seventh of it:

> **28 pieces → 7 bars of 12 000 mm (Ø16: 7) · 89.7 % used**

Both were labelled **"Proven optimal"**. Both were arithmetically impeccable:
the optimiser had done exactly what it was asked with what it was given. The
defect was upstream, in what the automatic import gave it, and in what the
product then claimed:

1. The workbook has two blocks. The second repeats its heading with the quantity
   name lost (`Bar mark | Bar dia | Length` over rows that still carry a count).
   Taking that block out and planning the first alone produces a plan for 28 of
   104 pieces — the Ø12 block, 76 pieces and 185.8 m of steel, simply absent.
2. A block that could not be read was a **warning**: the plan was built anyway,
   without a word on the plan itself. "Optimal" over a quarter of a schedule
   looks exactly like "optimal" over all of it.

The operator's own words set the requirement:

> The application must distinguish between: optimal cutting plan for all imported
> schedule data — optimal cutting plan for a partial import. Otherwise, an
> engineer could believe that the entire reinforcement schedule has been
> optimized when 76 pieces are missing.

This is the same rule as [ADR-0020](0020-confidence-questions-and-what-may-not-reach-a-plan.md)
(never let uncertain engineering data enter an optimisation silently), applied to
a place that had escaped it: the *absence* of data is also a kind of uncertainty,
and the plan is where it must stop.

## Decision

**Importing a block is the reader's job; leaving one out is the operator's
decision; and a plan carries the statement of what it covers everywhere it is
shown, printed or downloaded.**

1. **A block that cannot be read is a question, not a warning.**
   `table_incomplete` arrives with `severity: "action"`, a `question` in plain
   English and one answer, `include_rest` ("plan the rest of the schedule"). Until
   it is answered the plan is refused with `E2009`, exactly like an uncertain
   column. Answering it turns the note into a `warn` and is echoed in
   `answers.incomplete`, so it is asked once.
2. **The answer travels.** `--incomplete include_rest` on the reader, `incomplete`
   on `POST /api/preview` and `POST /api/optimisations`, and `answers.incomplete`
   on every preview. A block is never read from; nothing is invented for it.
3. **The plan records its coverage.** `coverage` — rows, flagged rows, tables,
   pieces and `blocks_unread` — is stored with the plan and returned by
   `GET /api/optimisations/{id}`.
4. **"Proven optimal" is scoped in words.** When `coverage.blocks_unread > 0` the
   screen shows *"Proven optimal for the pieces read"* in a warning tone and a
   banner saying the plan covers part of the schedule; `optimality` itself stays
   `PROVEN_OPTIMAL`, because it is proven for the pieces in the plan. The same
   sentence (`PlanText::coverageNote()`) is printed by the PDF, written into the
   Excel workbook, and carried in the CSV.
5. **The reader still gets the whole schedule when the schedule is readable.**
   The Ø12 block was recovered by [ADR-0021](0021-a-sheet-that-explains-itself.md)'s
   borrowed heading: the second block's quantity heading is printed four rows
   above it, in the same column, and the values agree. That is not a guess and it
   is not a question — it is a heading the sheet contains.
6. **A stated heading is judged on its own column.** `judge_columns()` compared a
   named column's values to the rest of the sheet (`_column_values` reads 12 rows
   from the heading), so a workbook with a second block below could make a
   perfectly good `Length` column "medium" and ask about it. It now judges the
   values inside the table (`_data_values`), which is what "the heading says so,
   do the values disagree?" was always meant to mean.

## Alternatives considered

- **Refuse the workbook until every block is readable.** Rejected: a sheet may
  hold a block that is not this plan's business, and refusing the whole file
  would make a messy workbook unplannable. The operator is asked once, and the
  answer is remembered.
- **Ask on every plan request.** Rejected: it is an answer, so it travels in
  `answers` like the unit and the repeats decision.
- **Keep it a warning and only label the plan afterwards.** Rejected: the operator
  who presses "Confirm and optimise" has already built a plan over part of a
  schedule. The question belongs *before* the plan, the label *on* it.
- **Change `optimality` to something weaker when partial.** Rejected: the
  mathematical claim is true of the input. Weakening it would blur the one thing
  the solver does prove; saying *what it was proven over* is the honest fix.
- **Print the caveat only on screen.** Rejected: the PDF is what goes to the
  printer and the workbook is what goes to the office. A plan that is partial on
  paper and complete on screen is worse than either.
- **Guess the second block's quantity column** (76 pieces is an obvious count).
  Tempting, and wrong in general: the same column shape can be a spacing, a bar
  mark or a weight. It is read only when the sheet says what it is, or when a
  person answers ([ADR-0019](0019-read-the-values-when-the-heading-is-not-a-heading.md)).

## Consequences

- `E2009` now also covers an unread block, and `tables_incomplete[]` carries
  `has` so the message can say *"no quantity column (it has diameter, cutting
  length)"*.
- `stats.blocks_unread` and `preview.summary.blocks_unread` count blocks that were
  found and not read, on every preview and every plan.
- `stats.warnings` now means "entries with severity warn" — a block the operator
  agreed to leave out is one of them.
- A plan stored by an older build has no `coverage`; `planView` fills it with
  zeros, which reads as a complete schedule — the same thing the old plan
  claimed, and no worse.
- The regression test is the operator's own comparison, reproduced:
  `tests/test_bbs.py::ReportedWorkbookTests` builds the workbook (title, two
  blocks, the repeated short header, two subtotals, the legend lines), asserts
  **104 pieces / 261 180 mm / 0 questions / 0 blocks unread** from the automatic
  path, and then runs the real optimiser to assert **23 bars, Ø12 16 and Ø16 7,
  94.63 %** — the manual plan, to the bar.
- Thresholds and shapes will change; the rule will not: *an import may leave a
  block out only when a person said so, and a plan may never look bigger than
  what it read.*
