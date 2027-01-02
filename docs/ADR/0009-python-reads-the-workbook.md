# ADR-0009: The workbook is read by the Python side; PHP still decides what is true

**Status:** accepted — supersedes [ADR-0008](0008-php-parses-once-python-solves-only.md); format list superseded in part by [ADR-0032](0032-the-ingestion-and-export-contract.md)
**Date:** 2026-12-28
**Affects:** `optimizer/bbs.py`, `app/Import/`, `requirements.txt`, `docs/API.md` §2

## Context

ADR-0008 put workbook parsing in PHP with PhpSpreadsheet and kept Python to the
solver. That was written before a real customer file existed. The first real
file (the user's own footing schedule, `tests/fixtures/bbs/footing-schedule.xlsx`)
changed two facts:

1. **A BBS is a document, not a table.** In that file the header is on row 3
   under a title and a note, the quantity column is "No. of Bars", the length
   column is "Cutting Length (mm)", and the last row is `TOTAL`. Real schedules
   also carry units in the header ("Cutting Length (m)"), merged cells, and
   `Ø12`/`T12`/`12 mm`/`1,234` in the same column. Finding the header and mapping
   columns is heuristic work that has to be iterated against real files.
2. **The iteration loop is Python.** The reader can be exercised against the
   customer file in milliseconds from the test suite that already runs here
   (18 reader tests). The PHP side cannot: the agent sandbox has no native PHP,
   no PhpSpreadsheet (it needs `zip`, `dom`, `xmlreader`, `gd`) and no
   `proc_open`, so an import written in PHP would be the largest and riskiest
   component in the product with **zero** executed coverage during development.

There is a real cost to the move (a second language in one feature, a larger
venv, one more process per upload), so it is recorded rather than assumed.

## Decision

We will read and normalise Bar Bending Schedules in `optimizer/bbs.py`
(openpyxl for `.xlsx`/`.xlsm`, the standard library for `.csv`) and keep every
decision that affects the customer in PHP: range checks, diameter allowlist,
error codes and their wording, grouping, the job contract, result verification,
storage. Python never touches the database, never sees a path it was not given,
and never decides what is acceptable — it reports machine codes (`not_a_number`,
`too_large`, `no_header`, `missing_columns`) and the app turns them into
sentences and refusals.

The output crosses the same trust boundary as the solver result: PHP
(`app/Import/RowValidator.php`) re-checks every value and re-derives every total,
so a malformed or hostile workbook cannot reach the database on the reader's
word alone.

## Consequences

**Positive:** the highest-risk component is the best-tested one (18 reader tests
against the customer's real file plus generated messy workbooks); the import
path needs no `zip`/`dom`/`gd` extension, which is one less cPanel/hosting gate;
one heuristic implementation instead of two; the reader is a pure function of a
file path, so it is trivially reproducible.

**Negative / accepted costs:** two languages in the import feature, so the
column/field contract has to be written down and tested on both sides
(`docs/API.md` §2, `tests/test_bbs.py`, `tests/php/PythonBbsReaderTest.php`);
the venv grows by 3.1 MB (openpyxl 2.9 MB + et-xmlfile 92 KB, ~1.1 % of 271 MB);
one extra short-lived process per upload (~0.19 s cold for the reader vs 0.12 s
for the solver on this machine); an operator who edits a schedule in Excel still
needs Python installed — which the product already requires for the optimiser.

**Neutral:** export/report generation stays in PHP (PhpSpreadsheet/Dompdf) as
ADR-0008 said, so the hosting requirements for *writing* documents are unchanged.

## Alternatives considered

| Alternative | Why rejected |
|---|---|
| PhpSpreadsheet in PHP (ADR-0008 as written) | No way to execute it during development here; needs `zip`/`dom`/`gd`; heuristics would be written blind against one real file |
| Parse with pandas | Much larger wheel (numpy/pandas), slower cold start, no benefit over openpyxl for a 12-row sheet |
| Parse in the browser and post rows | Untrusted client decides the schedule; breaks the "server owns validation" invariant |
| Both parse and cross-check | Two sources of truth for imported lengths; a disagreement would need a third rule to resolve |

## Evidence

- `tests/test_bbs.py` — 18 tests, including the customer file: header detected on
  row 3, 8 rows, 104 pieces, 261 180 mm of bar.
- `tests/php/RowValidatorTest.php`, `JobBuilderTest.php`, `ResultValidatorTest.php`,
  `OptimisationServiceTest.php`, `PlanReportTest.php` — 40 tests re-validating that
  same payload and the real engine result (`tests/fixtures/bbs/engine-12m.json`):
  23 bars of 12 m.
- `tools/pipeline.php` — the same chain on a real machine, through `proc_open`.
- Timings and sizes measured on this machine: `inspect` 195 ms, `parse` 190 ms
  cold (`python -m`), openpyxl 2.9 MB, venv 271 MB.
