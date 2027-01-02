# ADR-0025: The sheet's own total is a checksum

**Status:** accepted — CSV export references superseded by [ADR-0032](0032-the-ingestion-and-export-contract.md)
**Date:** 2026-12-28
**Affects:** `optimizer/bbs.py`, `app/Import/{ImportPreview,RowValidator,ImportAttention}.php`, `app/Http/SchedulesApi.php`, `app/Job/PlanText.php`, `tests/test_bbs.py`, `tests/php/*`, `tests/fixtures/bbs/messy-parsed.json`

## Context

Every guard the reader has is a guard *on a row*: no diameter, a quantity that is
not whole, a length that cannot be in its unit. A block that was never read
produces no such row. It produces **silence** — and silence is the failure mode
the operator is actually afraid of: a cutting list that looks complete, is
arithmetically perfect, and is short by 76 pieces of Ø12.

The schedule usually knows. It prints `SUB TOTAL Ø12 76 pcs` and `GRAND TOTAL
104 pcs` under the table, and those rows were already being skipped and reported
(`summary_rows_skipped`) — read, shown, and never used.

The research ([RESEARCH-spreadsheet-import](../RESEARCH-spreadsheet-import.md))
is explicit that this is the highest-value primitive available: hedgehog's authors
verified 668 029 totals across 365 real workbooks and found 4 132 that did not add
up. Nothing else in that literature catches a missing block.

## Decision

Every summarised figure is compared with what the import counted **in its own
scope**. A block subtotal uses only the rows in that block; a grand total or a
plain `TOTAL` after the last table uses only its worksheet. Another worksheet's
rows never enter the comparison, and a block subtotal is not compared with the
whole workbook.

* `reconcile_totals(rows, summaries, tables)` returns `{pieces, length_mm,
  checked, agree, figures[], mismatches[]}`. Each figure keeps `label`,
  `sheet_index`, `sheet`, `source_row`, `value`, the `diameter_mm` it belongs to,
  `read` (what we counted), `expected_pieces`, `expected_length_mm`, `scope`
  (`block` or `sheet`), `unit` and a `state` of `agree`, `disagree` or
  `unchecked`. `table_header_row` identifies the block when one applies.
* A figure is compared against **pieces** (±0.5 % or ±0.51), against **length in
  metres** and against **length in millimetres**. Whichever it matches is what it
  is; nothing is assumed about the unit of a bare number.
* **Only counts and lengths are checksums.** A total in kilograms, money or square
  metres is `unchecked`: a weight is not a wrong count, and accusing the operator
  of one costs more trust than the check is worth. A number that cannot be a count
  of these pieces (not whole, or more than five times the pieces read) is
  `unchecked` for the same reason.
* `agree` is `true` only when every checkable figure agreed, `false` when one did
  not, and **`null` when nothing was checkable** — including when the same bar was
  read from two worksheets, where the check is suppressed with a `note`, because a
  de-duplicated import legitimately holds fewer pieces than the sheets add up to.
* A disagreement is a **warning, not a question**: `totals_disagree` arrives as
  `warn`. There is nothing for the operator to answer — the rows that were read are
  the rows there are — and a `check` would refuse every plan over a total nobody
  can change, leaving them with no next step at all.
* The warning travels: `coverage.totals_agree` / `coverage.totals_expected` on the
  stored plan, and `PlanText::coverageNote()` prints *"the sheet says 104 pieces,
  and 28 could be read from it"* on the screen, the PDF, the Excel workbook and the
  CSV. A plan built over such a file is never presented as a plan for the whole
  schedule.

## Consequences

* The customer workbook reconciles exactly: Ø12 76 + Ø16 28 = 104 pcs, 3 figures
  checked, all agree, against 104 pieces / 261 180 mm imported. `totals_agree: true`
  is the quiet note on the preview, and nothing else changes.
* A workbook that reports fewer pieces than its own total now says so, in the
  reader, the preview, the plan and every export, without a single new question.
* Sheets with no totals (`null`) are untouched: the check is additive, never a new
  obligation on a file that does not print a total.
* Mixed-unit and multi-sheet workbooks are checked per table and per worksheet;
  a metre-based annex does not turn a millimetre-based register's bare `10070`
  into an enormous value, and a block subtotal is not blamed for another block.

## Evidence

`TotalsChecksumTests` (`tests/test_bbs.py`): the operator workbook adds up;
a total that does not add up is said out loud; a weight is not a wrong count; a
stale number is not a mistake in the import. `PythonBbsReaderTest` (three states
pass through, an unknown state becomes `unchecked`), `ImportAttentionTest` (both
wordings), `RowValidatorTest` (the real payload's three figures), `PlanTextTest`
(the sentence, and its absence), `SchedulesApiTest` (the warning reaches the plan
and its stored copy).
