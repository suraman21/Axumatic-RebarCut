# Bar Bending Schedule fixtures

| File | Provenance | Used by |
|---|---|---|
| `footing-schedule.xlsx` | **The customer's own file** (exported 2026-12-26 from their footing schedule app, 7 849 B, one sheet "Reinforcement Schedule") | `tests/test_bbs.py` (reader), `tools/pipeline.php` (end-to-end) |
| `messy-import-test.xlsx` | **The operator's own messy workbook** (`Axumatic-RebarCut-Messy-Import-Test.xlsx`, 5 463 B, one sheet "Workshop Register", 2026-12-29) — a synthetic mess test: two blocks that word the same columns differently, three units, counts written as text, subtotals, a grand total, a notes block | `tests/test_bbs.py` (`RealMessyWorkbookTests`), `tests/php/RowValidatorTest.php` |
| `parsed.json` | Output of `python -m optimizer.bbs parse --file footing-schedule.xlsx --grade B500BWR` | `tests/php/RowValidatorTest.php`, `JobBuilderTest.php`, `OptimisationServiceTest.php`, `PlanReportTest.php` |
| `messy-parsed.json` | Output of `python -m optimizer.bbs parse --file messy-import-test.xlsx` | `tests/php/RowValidatorTest.php` |
| `unchanged-mapping-flow.json` | Real parser output for the synthetic three-sheet workbook in `AutomaticImportTests.test_workbook_wide_parse_retains_flagged_rows_and_explicit_sheet_narrows_scope`, plus the corresponding PHP `RowValidator`/`ImportPreview` results for automatic, legacy Apply, and unchanged Apply requests | `tests/php/ImportFlowTest.php`, `tests/frontend/import-regression.test.mjs` |
| `job-12m.json` | The job `JobBuilder` must produce for `parsed.json` at 12 000 mm stock; `JobBuilderTest` asserts byte-equality | `JobBuilderTest.php`, `ResultValidatorTest.php` |
| `engine-12m.json` | Real output of `python -m optimizer.cli --job job-12m.json`, saved verbatim | `ResultValidatorTest.php`, `OptimisationServiceTest.php`, `PlanReportTest.php` |

The `unchanged-mapping-flow.json` recording is regenerated from the synthetic
workbook in the Python regression test; `ImportFlowTest` also compares its
preview side with the real API output, so it must not be hand-edited.

Why these exist: the PHP side cannot read a workbook or spawn Python in the
agent's sandbox (`proc_open`, `zip`, `dom` are all missing). Recording the real
reader and the real engine once lets 40 PHP tests exercise production-shaped
JSON, and `tools/pipeline.php` re-runs the live chain on a real machine.

The expected answer for this schedule at 12 000 mm stock, with 5 mm kerf, 20 mm
end trim and a 1 000 mm minimum reusable offcut:

```
104 pieces → 23 bars of 12 000 mm (Ø12: 16, Ø16: 7) · 94.63 % used
```

(Ø12: 76 pieces, 185.80 m; Ø16: 28 pieces, 75.38 m; 10.90 m reusable offcut;
2.94 m scrap; every group `PROVEN_OPTIMAL`.)

Do not edit the golden files by hand. Regenerate them from the source workbook
when the reader or the job contract changes, and re-run both suites:

```bash
python3 -m optimizer.bbs parse --file tests/fixtures/bbs/footing-schedule.xlsx \
    --grade B500BWR | python3 -m json.tool > tests/fixtures/bbs/parsed.json
python3 -m optimizer.cli --job tests/fixtures/bbs/job-12m.json \
    --out tests/fixtures/bbs/engine-12m.json
```

The messy workbook is the second expectation, and the one that proves the reading
is general rather than tuned to one layout:

```
4 rows → 104 pieces / 261 180 mm · 0 questions · 0 blocks unread
Ø12: 76 pieces, 185.80 m   Ø16: 28 pieces, 75.38 m
2.35 m · 2,950 mm · 243.5 cm · 3.035 m      (three units in one column)
64 · 12 pcs · 16 No. · 12                   (counts written as text)
23 bars → 94.63 % · every group PROVEN_OPTIMAL
```

If a real schedule breaks the reader, add it here (P1-13) with the smallest
possible sheet that still reproduces the failure. Regenerate `messy-parsed.json`
the same way as the others:

```bash
python3 -m optimizer.bbs parse --file tests/fixtures/bbs/messy-import-test.xlsx \
    --out tests/fixtures/bbs/messy-parsed.json
```
