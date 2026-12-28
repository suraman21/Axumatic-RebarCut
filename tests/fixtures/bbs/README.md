# Bar Bending Schedule fixtures

| File | Provenance | Used by |
|---|---|---|
| `footing-schedule.xlsx` | **The customer's own file** (exported 2026-12-26 from their footing schedule app, 7 849 B, one sheet "Reinforcement Schedule") | `tests/test_bbs.py` (reader), `tools/pipeline.php` (end-to-end) |
| `parsed.json` | Output of `python -m optimizer.bbs parse --file footing-schedule.xlsx --grade B500BWR` | `tests/php/RowValidatorTest.php`, `JobBuilderTest.php`, `OptimisationServiceTest.php`, `PlanReportTest.php` |
| `job-12m.json` | The job `JobBuilder` must produce for `parsed.json` at 12 000 mm stock; `JobBuilderTest` asserts byte-equality | `JobBuilderTest.php`, `ResultValidatorTest.php` |
| `engine-12m.json` | Real output of `python -m optimizer.cli --job job-12m.json`, saved verbatim | `ResultValidatorTest.php`, `OptimisationServiceTest.php`, `PlanReportTest.php` |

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

If a real schedule breaks the reader, add it here (P1-13) with the smallest
possible sheet that still reproduces the failure.
