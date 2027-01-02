# ADR-0017: A plan names what the schedule did not

**Status:** accepted — CSV export references superseded by [ADR-0032](0032-the-ingestion-and-export-contract.md)
**Date:** 2026-12-29
**Affects:** `app/Job/PlanText.php`, `app/Pdf/CuttingPlanPdf.php`, `app/Spreadsheet/CuttingPlanWorkbook.php`, `app/Job/PlanCsv.php`, `resources/components/PlanView.tsx`

## Context

The customer's own schedule has no grade column. The engine planned it correctly
— [ADR-0006](0006-group-by-diameter-and-grade-one-stock.md) makes the grade part
of the group key, and an empty grade is simply its own group — and the plan came
out as **7 bars of Ø16, 89.7 % used, proven optimal**. A second AI then audited
that plan and, reading the PDF, put its finger on the one thing that mattered:

> "Even if the cutting plan is mathematically correct, the application should not
> silently mix reinforcement with different grades… The optimizer should treat
> material compatibility as a hard constraint, not a preference."

The constraint *is* hard. The reporting was not. Three artefacts did three
different things with the same missing value:

| Surface | What it printed |
|---|---|
| PDF, group band | `grade not given` — the words, in passing, inside a table whose header row had **no Grade column at all**, so the bar counts sat under a heading meant for the grade |
| Workbook, Summary | `Ø12  ` — an empty cell, beside a grade column that exists |
| CSV | an empty field between two commas |
| Screen | nothing at all: the grade was simply omitted from the card |

A blank beside a grade is not neutral. On a schedule where one diameter has a
grade and the next does not, `Ø12 B500BWR` over `Ø16 (blank)` reads as "Ø16 is
B500BWR too". That is exactly the mix-up a reinforcement plan must not invite.

Nothing about the *plan* was wrong. What was wrong is that an assumption was
rendered as an absence.

## Decision

**When a schedule does not say something the plan depends on, the plan says so —
in the same words, on every surface, and once per artefact it is worth a
warning.**

1. **One wording, one place.** `App\Job\PlanText::grade()` returns the grade or
   the literal `grade not given`; `PlanText::gradeNote()` returns the warning
   sentence or an empty string. The PDF, the workbook, the CSV and the screen all
   call it. They cannot drift because there is nothing to drift.
2. **A missing grade is named, never blank.** Blank cells are for "nothing here";
   a missing grade is "we do not know", and those are different facts.
3. **The artefacts warn; the JSON does not.** `SchedulesApi` keeps the empty
   string as data — the plan must not pretend to know a grade it was not given,
   and a consumer that wants to treat blank as "unknown" can. The *rendering*
   carries the sentence.
4. **The warning is a sentence, not a colour.** "No grade is given for Ø12 and
   Ø16 — each is planned as one group by diameter only. Confirm the grade before
   ordering: two grades of the same diameter must not be mixed in one plan." It
   appears on PDF page 1, in the workbook Summary, and as a banner on the plan
   screen — and not at all when every group names a grade.
5. **The grade is never inferred.** Not from the previous row, not from the
   "default grade" field of a different upload, not from the diameter. A wrong
   grade is worse than a missing one, because a missing one is visible.

## Consequences

**Positive:** the one thing an external reviewer could not verify from the output
— "does this plan know what steel it is planning?" — is now answerable from the
page. The wording exists once, so the three renderers agree by construction, and
`PlanTextTest` pins it. A graded plan is byte-for-byte what it was: the fixture
workbook still hashes to `a7071af0…`.

**Negative / accepted costs:** a plan can now carry a warning that is not the
fault of the software, which some customers will read as "the tool is unhappy".
Accepted — the alternative is a plan that reads as complete when it is not. The
warning is a line of prose rather than a machine-readable field, so a downstream
system must parse the sentence or look at `groups[].grade` itself (which is
better anyway).

**Neutral:** the same policy will be needed for other empty fields (a missing
bar mark, a stock length taken from a default). `PlanText` is the place for them
— but each one needs its own sentence and its own argument, not a generic
"unknown" label.

## Alternatives considered

| Alternative | Why rejected |
|---|---|
| Refuse to plan a schedule with no grade | Too strict: a fabricator often knows the grade out of band, and the numbers are still useful — as long as the plan says what it assumed |
| Fill the grade with a default (`B500BWR`) | Invents a structural fact. The audit's warning is precisely that this must not happen silently |
| Leave the cell blank and rely on the UI | The PDF and workbook leave the building; a blank on paper has no tooltip |
| Put the warning in the JSON and let the UI render it | The PDF and workbook are generated in PHP and would still need the wording — two copies, which is how this happened |

## Evidence

- `tests/php/PlanTextTest.php` — the wording, the whitespace cases, the plural
  list (`Ø10, Ø12 and Ø16`), and silence when every grade is present.
- `tests/php/PlanPdfTest.php` — the Grade header, the warning on page 1, the
  label on every page that shows the group, and its absence for a graded plan.
- `tests/php/PlanWorkbookTest.php`, `tests/php/PlanCsvTest.php` — the same
  behaviour in the other two files.
- `docs/images/pdf-grade-warning.png` — the customer's case, rendered
  (`tools/export_pdf.php --no-grade`).
