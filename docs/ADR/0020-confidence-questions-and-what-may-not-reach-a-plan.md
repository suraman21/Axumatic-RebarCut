# ADR-0020: Confidence, questions, and what may not reach a plan

**Status:** accepted
**Date:** 2026-12-28
**Affects:** `optimizer/bbs.py`, `app/Import/{PythonBbsReader,ImportPreview,ImportAttention,RowValidator,ImportPreview}.php`, `app/Job/OptimisationService.php`, `app/Http/SchedulesApi.php`, `app/Support/ErrorCatalog.php`, `resources/api/client.ts`, `resources/components/{SchedulePreview,RunForm}.tsx`

## Context

ADR-0019 taught the reader to read a column's **values** when its heading is not a
heading it knows. That fixed one workbook and created a general problem: the
reader can now decide what a column is without any word saying so, and a column
of `12, 16, 20` is a bar diameter on one sheet, a spacing on another and a count
on a third. Values alone never prove anything.

The owner of the workbook set the standard for the whole product, not for that
file:

> Use confidence levels and evidence from neighbouring columns, headings, units,
> and table structure … never allow uncertain engineering data to enter an
> optimisation silently.

Four things must therefore hold for **any** workbook, in **any** Axumatic import:

1. uncertainty is detected and put to the user as a question;
2. a row missing a required value is kept out of the plan;
3. a conflict is never resolved by picking one reading;
4. a workbook with several worksheets is read across all of them.

## Decision

**An import may read anything it can defend, and may not act on anything it
cannot. Confidence is computed from several kinds of evidence; anything below
"high" becomes a question; the plan waits for the answer; rows with missing
values never reach the plan at all.**

Concretely, and deliberately product-wide:

1. **Evidence, not words, and never one source.** Every required column is judged
   by `judge_columns()` on four independent signals — the heading, the values in
   the column, the neighbouring headings (a `Dia` column next to a
   `Cutting Length` column is a diameter column), and the table structure
   (position, unit banner, the block the column belongs to). Each signal returns
   a score; the verdict is `high` (≥ 2.0), `medium` (≥ 1.5) or `low`. A whole
   number below the threshold is not a verdict, it is a lack of one.
2. **A conflict is a verdict too.** If two columns would serve the same field, or
   one column would serve two required fields, the margin between them decides:
   under 0.25 the field is *contested*. Contested is reported, never resolved by
   taking the higher score.
3. **Anything below `high` is a question.** `_column_questions()` emits one
   `attention` entry per required field that is not `high`, with `severity:
   "action"`, a plain-English `question`, the columns that would also do
   (`options`, chosen first, each with its heading and sample values), the
   competing fields (`rivals`), and the table it came from. The payload is
   answerable by a person reading the JSON — not only by the screen that renders
   it.
4. **The plan waits.** `OptimisationService::plan()` refuses to build a job while
   *any* unanswered question exists (`E2009`, HTTP 422), with the reader's own
   question as the message. This replaces the single unit-only check: the rule is
   "no plan over an unanswered question", not "no plan over an unstated unit".
5. **Answers are carried, not re-asked.** The reader returns `answers` — the
   mapping it was given, the unit a human chose, the repeats decision — and the
   preview echoes them; the next request and the plan request carry them back.
   A confirmed column becomes `match: "confirmed"`, `confidence: "high"` and stops
   being asked.
6. **A missing value excludes its row, out loud.** A row with no diameter, no
   cutting length or no quantity is kept visible in the preview with the reason
   per field, counted (`stats.excluded_rows`, `summary.flagged_rows`), and left
   out of `importableRows()` — which is the only source the job builder reads.
   Its pieces are counted separately (`stats.pieces_flagged`) so the totals never
   quietly include steel that will not be cut.
7. **Every worksheet with a table is read.** `parse_file()` scans the whole
   workbook, resolves columns per table (a different layout on a different sheet
   is a different table), marks each table with `sheet_index`/`sheet_name`, and
   summarises the workbook in `sheet.sheets[]`. The chosen sheet is the best
   score, but nothing is dropped silently: sheets with no table are listed with
   `tables_read: 0`, and incomplete tables are named with their sheet.
8. **Repeated bars across sheets are a question.** A summary sheet beside a
   schedule doubles the steel if both are imported. The reader only claims a
   repeat when member, mark, diameter, length, quantity *and* grade agree, and
   then asks: import once (`dedupe: "drop"`, the second copy listed as skipped
   with `reason: "repeat"`) or keep both (`"keep"`, announced). Answering
   `drop`/`keep` is a decision, so it travels in `answers.dedupe` like any other.
9. **Warnings are not questions.** A block that could not be read
   (`table_incomplete`), or rows that were excluded (`rows_need_attention`), are
   things a person must *see*; they do not block the plan, because the rest of
   the file is still plannable. `stats.questions` counts only what must be
   answered; `stats.warnings` counts the rest. This distinction is why the
   preview's "Confirm and optimise" button is disabled by a question and not by
   a note.

## Alternatives considered

- **Guess, then let the totals be checked later.** Rejected by the instruction
  and by arithmetic: a wrong diameter does not change the total length, so no
  total would ever reveal it.
- **Refuse the whole workbook until every column is confirmed.** Rejected: it
  makes a normal, well-headed schedule as much work as a bad one, and contradicts
  *automatic import first*. High confidence must stay silent.
- **Ask about everything ("confirm the quantity column" on every import).**
  Rejected: an operator who is asked four questions every time answers without
  reading, which is a silent guess with extra steps.
- **Resolve a contested field by picking the top-scoring column.** Rejected
  explicitly: that is the silent choice the requirement forbids. The scores are
  shown, so the operator can see why both were plausible.
- **Drop rows with missing values without showing them.** Rejected: the row is
  exactly what the operator needs to see — it is the workbook's error, and the
  preview is where it gets fixed.
- **Import every worksheet unconditionally.** Rejected: it is how steel gets
  counted twice. Reading all of them and asking about the overlap is the honest
  version.

## Consequences

- The importer now has three states per column rather than two: known, uncertain
  (asked), and absent — and only "known" is silent.
- `E2009` no longer means "the unit is ambiguous"; it means "an import question
  is unanswered", with the question as the message. The catalogue text changed
  with it, and `docs/API.md` documents the new message.
- The tests are the enforcement, not the thresholds. `tests/test_bbs.py::
  AdversarialWorkbookTests` reads five workbooks — a professional schedule, a
  badly formatted contractor file, three worksheets with different layouts, a
  table with missing *and* conflicting values, and one with merged cells,
  formulas, subtotals and blank rows — and, for every one, asserts the same two
  invariants: no uncertain column without a question, and no total that counts a
  flagged row. New fixtures are built in the test, not committed, so a fix
  generalises instead of tuning the reader to one binary file.
- Thresholds will drift as evidence functions improve; the invariants will not.
  That is the point of testing the invariants rather than the numbers.
- A workbook can now legitimately require two answers (a column and a repeat).
  The preview asks them one at a time — the first `check` note is the open
  question — and each answer is echoed back, so answering the second cannot
  re-open the first.
