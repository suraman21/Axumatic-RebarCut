# ADR-0018: Automatic import first, manual mapping by exception

**Status:** accepted
**Date:** 2026-12-28
**Affects:** `optimizer/bbs.py`, `app/Import/{BbsReader,PythonBbsReader,ImportPreview,ImportAttention,RowValidator,ImportException}.php`, `app/Job/OptimisationService.php`, `app/Http/SchedulesApi.php`, `app/Support/ErrorCatalog.php`, `resources/components/{SchedulePreview,MappingForm,RunForm}.tsx`, `resources/pages/Schedules.tsx`, `resources/api/client.ts`

## Context

The import screen asked the operator to do the reader's job. After an upload it
showed **eight dropdowns** — member, bar mark, diameter, cutting length,
quantity, spacing, grade, notes — each defaulting to "not mapped", plus a default
grade and a length unit, and left the operator to check a chip row against the
workbook. The screen was technically a mapping tool with an upload button
attached, and that is the wrong shape for the person using it: a site engineer or
a quantity surveyor holding a schedule the steel fixer already understands.

The customer's direction was unambiguous:

> **Automatic Excel Import first. Manual Mapping only when necessary.**

The reader, not the operator, should work out the workbook. Three specific
failures made that impossible, and all three were visible in the customer's own
file:

| What the reader did | What it cost |
|---|---|
| Read **sheet 0 only** | a workbook whose schedule is on the second sheet imported nothing |
| Found **one header per sheet** | a worksheet split into two structures lost half its steel |
| Took **one unit per sheet** from the CLI (`--length-unit`, default `mm`) | `120 cm` in one row and `2 450` in the next became 120 mm and 2 450 mm |
| `break` on the first `TOTAL` row | a second table below a subtotal was silently dropped |
| Had **no notion of "I am not sure"** | the only escape hatch was `missing_columns` → the mapping form |

Meanwhile the mapping form was the *normal* path, not the exception, because the
one thing the reader could not resolve (a missing column) was also the thing it
threw the user at.

## Decision

**The import does the work and shows its work. It asks a question only where the
answer changes every bar in the plan, and asks it inline in the preview.**

1. **Automatic, on upload.** `POST /api/uploads` reads the workbook with no sheet
   index, no mapping and no unit. The reader chooses the worksheet with the most
   schedule on it (`best_sheet`), reads **every table** on that sheet, and
   normalises units per column and per cell.
2. **Interpretation is evidence-based, not keyword-based.** A heading is matched
   by name (`Dia|Diameter|Bar Ø`, `Length|Cut Length|L`, `Qty|Quantity|No.`),
   and then *checked against the values below it*: a "Size" column of 12/16/20 is
   a diameter, a "Size" column of 2 350 is a cutting length, a "Size" column of
   quantities is neither. That is what lets real schedules through without a
   mapping form.
3. **Uncertainty is data, not an error.** `parse` returns
   `attention: [{code, kind, …}]` — `length_unit_ambiguous`, `duplicate_rows`,
   `rows_need_attention`, `several_tables`, `columns_interpreted`. PHP turns the
   codes into sentences (`ImportAttention`), the preview shows them, and only
   `length_unit_ambiguous` blocks the plan.
4. **One question, with the numbers.** A bare `2.45` is 2 mm or 2 450 mm. The
   preview asks *"Which unit is 2.45 in?"* with the three readings beside each
   other (`2.45 m = 2 450 mm`), and the answer is sent back as `length_unit` so
   the engine re-reads. Without an answer `POST /api/optimisations` refuses with
   `E2009` rather than picking one.
5. **Duplicates are reported, never removed.** A line the worksheet repeats
   *verbatim* — every cell equal, not just the three fields we read — may be a
   second pour or a copy-paste accident; the preview lists the rows and keeps
   both copies in the totals. (The first version compared only the mapped
   fields and flagged the customer's own F2 lines, four layers that differ in a
   column the import does not read. That is the false alarm this rule prevents.)
6. **The dropdowns move behind "Advanced: manual column mapping"** — a closed
   `<details>` block that opens itself only for `E2002` (a required column truly
   absent), where it is the honest last resort and says which columns *were*
   found.
7. **Three fields are required** — diameter, cutting length, quantity. The other
   five (member/footing ID, bar mark, spacing, grade, notes) are used when the
   file has them and never invented, never asked for, and never shown as work to
   do.

## Consequences

* An engineer uploads, reads one sentence ("Import preview — everything was
  read" or "…1 item needs attention") and presses **Confirm and optimise**. The
  mapping form is no longer on the happy path.
* A workbook whose lengths are bare numbers under 1 000 is *slower* to import:
  one question must be answered. That is deliberate — the alternative is a wrong
  cutting list with no warning.
* `--length-unit` changed meaning: it is an answer, not a default. `--sheet`
  became optional. Both are honoured exactly as given, so `tools/pipeline.php`
  and the stopgap mapping path keep working.
* The reader is now doing more work per upload (all sheets, 400 rows scanned per
  sheet, all tables). The 2 000-row benchmark is unchanged in magnitude because
  `parse` still reads one chosen sheet in full; `inspect` reads 400 rows per
  sheet.
* `E2002` is no longer a dead end: its `context.found` names the columns that
  were recognised.
* A worksheet holding two structures reports `several_tables` as **information**
  (`state: ok`) — the operator sees "2 tables found · 96 rows read from all of
  them" rather than being asked to choose.

## Alternatives rejected

| Alternative | Why not |
|---|---|
| Keep the mapping form, add a "detect" button | the technical screen stays the product; the customer asked for the opposite |
| Guess the unit from the numbers and warn afterwards | the plan is already built from the wrong bar lengths; a warning after the fact is too late |
| Drop duplicate rows automatically | "duplicate" is a judgement about pours, which the app cannot make |
| Ask about every field the file lacks | the five optional fields are genuinely optional; asking is the same work moved, not removed |
| One unit per workbook (as before) | real schedules mix `120 cm`, `2.45 m` and `2450` in one column — the customer's own file mixes suffixes and bare cells |
