# ADR-0026: The app recognises its own plan

**Status:** accepted
**Date:** 2026-12-28
**Affects:** `optimizer/bbs.py`, `app/Import/PythonBbsReader.php`, `app/Support/ErrorCatalog.php`, `tests/test_bbs.py`, `docs/API.md`

## Context

A plan is exported as `cutting-plan-{id}.xlsx` and lands, by default, in the same
download folder as the schedule it was made from. It has the same extension and
it is a perfectly valid workbook. Uploading it by mistake is not an exotic error;
it is the most likely wrong file in the folder.

What happened was true and useless:

> Could not find a header row. Choose the row that contains the column titles.

There is no header row to choose — the file is not a schedule. The operator is
sent looking for something that does not exist, in a file they did not mean to
upload.

## Decision

Before anything is read as a schedule, the workbook is checked for being one of
ours: two or more of the worksheets `Summary`, `Cutting plan`, `Offcuts`, or two
or more telltales (`bars to buy`, `steel utilisation`, `plan id`, `stock bar
length (mm)`) on the first sheet. A match raises

```
E1010  That is a cutting plan this app wrote, not a bar bending schedule.
       Upload the schedule it was made from.
```

with `detail.sheets` naming the worksheets so the sentence is checkable.

The check costs one pass over the first 25 rows of a workbook we have already
opened, and it is deliberately narrow: a schedule whose *title* says "CUTTING PLAN
FOR BLOCK A" is still a schedule, because a title is not a structure.

The same change removed a wasted read: `parse_file` opened the workbook twice when
no sheet was named (once to scan, once to read in full) and threw the first read
away. One read is now used for both.

## Consequences

* The wrong-file case has an action ("upload the schedule"), not a puzzle.
* `E1010` is a new catalogue entry; the reader code `not_a_schedule` maps to it,
  so the API's error envelope and the preview banner can never invent their own
  wording.
* A schedule is never rejected for containing the word "plan".

## Evidence

`NotAScheduleTests` (`tests/test_bbs.py`): our own plan is named and refused with
its worksheet list; a schedule titled "CUTTING PLAN FOR BLOCK A" imports normally.
