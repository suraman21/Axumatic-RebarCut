# Test strategy — Axumatic RebarCut

The product's output is a cutting list a fabricator buys steel from. A wrong
number costs money on site. Tests are therefore weighted towards **invariants and
provenance**, not towards code coverage percentages.

---

## 0. What runs where

ADR-0038 makes this **PC-independent**. The agent executes the checks available
in the repository sandbox and labels PHP-WASM separately from native PHP. A
selected shared-hosting or VPS target is used for real runtime, database, web
SAPI, and deployment checks when access is available; no local PC is required.
The authoritative table is `docs/LOCAL-SETUP.md` and the current state is
`docs/STATUS.md` §4. Hosting gates (G1–G10) are part of target readiness, not
something to infer from a sandbox run.

### 0.1 Suites as they exist today

The same suites can be run individually in an available environment; the
optional legacy `scripts\test.ps1` wrapper is not a prerequisite. Each command
prints its own output and exit status.

| Suite | Command | Current size | What a failure means |
|---|---|---|---|
| PHP unit | `php tests/php/run.php` | 327 tests / 2,489 assertions in PHP-WASM 8.5.14 | a logic regression in `app/` — no DB, no Python involved |
| Laravel/guest features | `vendor/bin/phpunit --configuration phpunit.xml` | 58 tests / 333 assertions in PHP-WASM 8.5.14 | guest isolation/session/CSRF/upload/export, legacy compatibility or routing regression |
| PHP smoke | `php tests/php/smoke.php` | 1 scenario | the front controller cannot route `/api/health` or returns non-JSON |
| Front end | `npm run typecheck`, `npm run test:frontend`, `npm run build` | typecheck + 13 frontend tests + 1 bundle | a TypeScript error, frontend regression, or broken import in `resources/` |
| Flutter | `flutter analyze && flutter test` from `mobile/` | written, not executed in this sandbox | native guest-token/API regression; a real Android flow is still required |
| Front-end consistency | `python3 tools/check_frontend.py` | 268 selectors / 38 tokens / 222 classes used | a class used in TSX but missing from the stylesheet, an undeclared token, a duplicated top-level selector, unbalanced braces |
| Python unit | `python3 -m unittest discover -s tests` (or the target venv) | 118 tests passed with pinned wheels | solver invariants, the health-probe contract, or the schedule reader broke |
| Engine probe | `python3 optimizer/health_probe.py` (or the target venv) | 1 JSON line | OR-Tools or a solver is missing from the environment |
| Migrations | `php tools/migrate.php --status` | 5 migration files | the database is unreachable or the schema is behind/ahead |
| Oracle | `tools\validate.py --trials 120 --seed 13` | 120 instances | the solver disagrees with an exact MIP |
| Docs | `python3 tools/check_docs.py` | 65 Markdown files | a broken link/heading/claim-tag slipped in |
| Schedule at scale | `python3 tools/benchmark_parse.py --sizes 500,2000,5000,10000` | 8 runs (csv + xlsx) | the reader slowed down unexpectedly, or the generated schedule no longer matches the customer layout |
| Import pipeline (real) | `php tools/pipeline.php --file tests/fixtures/bbs/footing-schedule.xlsx` | expect `23 bars of 12 000 mm` | the reader, `proc_open`, the venv or the engine is broken on the available target — run it there and record the output |
| Workbook, independent reader | `python3 tools\export_check.py --stock 12m` (also `6m`) | 4 sheets / 23 bars / 127 drawn shapes | Excel's own format is no longer what openpyxl reads: a broken part, a lost banner, an autofilter creeping back in, gridlines switched off, or a bar whose drawing went empty (the shape count is read out of `xl/drawings/drawing1.xml` because openpyxl cannot see shapes) |
| PDF, independent reader | `python3 tools\pdf_check.py --stock 12m` (also `6m`, `--bars 2000`) | 3 pages / A4 / 248 filled rectangles / `Page 1 of 3` | a real PDF reader (pypdf) can no longer read the file, the text stopped being extractable, `Ø` was lost in transcoding, or the bars are no longer drawn |
| Plan alternatives | `python3 tools/plan_alternatives.py --stock 12m` | Ø16: 13 patterns / 10 plans / 3 two-pattern | the enumeration disagrees with the engine's bar count, or a plan no longer reconciles the demand — it is the OR-Tools-free second opinion |

Current guest tests cover anonymous browser workspace creation and persistence,
XSRF-cookie creation, route-level guest upload/history, CSV/PDF/XLSX export and
cross-workspace export denial, private isolation between browser/mobile owners,
malformed and cross-workspace guest tokens, session-less fail-closed behavior,
and retired account-page redirects. `tests/php/Feature/GuestWorkspaceTest.php`
is the focused suite; the full Laravel feature suite currently passes **58 tests
/ 333 assertions** in PHP-WASM. The upload test injects the recorded reader into
`SchedulesApiFactory`; production still uses the real Python runner. Flutter
guest-token/API tests are written but require a Flutter SDK and are not claimed
as executed here.

Legacy authentication tests use public, precomputed JWT vectors
(`tests/fixtures/clerk-jwt-vectors.json`) to exercise real RS256 verification,
tamper rejection, audience/issuer/expiry checks and cross-user ownership. The
second public-only fixture, `tests/fixtures/clerk-jwt-wrong-issuer.json`, proves
that a correctly signed token is still rejected when its issuer does not match
the configured issuer. Neither fixture contains private key material or a
deployment credential. Legacy Passport tests additionally cover confidential
client-secret hashing, revoked-token project access, scopes and refresh-token
rotation. These are compatibility tests, not requirements for current guests.
Frontend tests run with `npm run test:frontend` (**13 tests**), including
same-origin session/CSRF behavior and first-write anonymous bootstrap.

Notes that matter when reading a failure:

* **A test that calls `main()` is not a test of the command.** On 2026-12-28 the
  reader shipped with its `if __name__ == "__main__"` guard deleted: every CLI
  test called `bbs.main([...])` in-process and stayed green, while
  `python -m optimizer.bbs` imported the module, printed nothing and exited 0 —
  which PHP correctly reported as `E1003` on *every* upload. `ChildProcessTests`
  in `tests/test_bbs.py` now starts the module with `subprocess.run` the way PHP
  does, and asserts stdout is JSON (UTF-8, even under `PYTHONIOENCODING=cp1252`),
  the exit codes, and that each flag PHP sends is accepted. Anything that is
  reached through `proc_open` gets a child-process test.
* The PHP unit suite asserts migration **planning** (ordering, name pattern,
  SHA-256 immutability) against the real `database/migrations/*.sql`, but it
  never connects to a database — that is the migrations row's job.
* `Health::parseProbe()` is tested with canned `ProcessResult` objects, including
  timeout, truncation and non-JSON output, so "the engine looks fine" cannot be
  faked by a probe that printed garbage.
* The engine probe is tested on its **failing** path too (a Python without
  OR-Tools must print `"ok":false` and exit 1) — that is the exact symptom of
  `PYTHON_BIN` pointing at the wrong interpreter.
* **The import invariants are tested against five workbooks, not one.**
  `tests/test_bbs.py::AdversarialWorkbookTests` builds a professional schedule, a
  badly formatted contractor file, a three-sheet workbook with different layouts,
  a table with missing *and* conflicting values, and one with merged cells,
  formulas, subtotals and blank rows — and asserts the same two things on every
  one: no column below `high` confidence without a question that names its
  candidates, and no total that counts a flagged row. Build new cases there, not
  as committed binaries: a fix that only works on one file is the bug this suite
  exists to catch ([ADR-0020](ADR/0020-confidence-questions-and-what-may-not-reach-a-plan.md)).
* The import chain is tested twice, on purpose. `tests/test_bbs.py` proves the
  reader against the customer's real workbook and generated messy ones;
  `tests/php/*Import*,Job*,ResultValidator*,OptimisationService*` prove PHP's
  half against **recorded** reader output and **recorded** engine output
  (`tests/fixtures/bbs/`). Neither half runs `proc_open` in CI, so
  `tools\pipeline.php` is the only check that crosses the real process boundary —
  run it after any change to `app/Import/`, `app/Job/` or `optimizer/`.
* A rejected plan is a passing test: `ResultValidatorTest` mutates the recorded
  engine result nine ways (lost cut, wrong remainder, false reusable flag,
  inflated bar count, unprovable optimality, missing group, wrong totals,
  uncut demand, engine error) and asserts each one is refused with `E3004`.
* The front end is type-checked, not screenshot-tested. Nothing in the pipeline
  can tell you a button looks wrong; that check is human and happens on `/` and
  `/app` before a release.

## 1. Levels

| Level | Scope | Tool | Where | Must run before |
|---|---|---|---|---|
| Unit (PHP) | config, router, error catalog, JSON envelopes, health, probe payloads, SQL splitting, migration planning, process argv/paths | custom runner | `tests/php/` | any commit touching `app/`, `tools/migrate.php` or `public/` |
| Unit (solver) | CG, pricing, accounting, validation, labelling | `unittest` | `tests/test_solver.py` | any commit touching `optimizer/` |
| Child process (reader) | `python -m optimizer.bbs inspect/parse` exactly as PHP invokes it | `unittest` + `subprocess` | `tests/test_bbs.py::ChildProcessTests` | any commit touching `optimizer/bbs.py` or `app/Import/` |
| Property / oracle | random instances vs exact MIP | `unittest` (script) | `tools/validate.py` | any commit touching `optimizer/` |
| Golden file | fixture workbook → normalised JSON | PHPUnit | `tests/php/` | any commit touching `app/Spreadsheet/` |
| Contract | job/result JSON schema and invariants | PHPUnit + Python | `tests/php/` | any change to `API.md` §4 |
| Integration | PHP → `proc_open` → CLI → validated result | PHPUnit | `tests/php/` | any change to `app/Process/`, `app/Job/` |
| End-to-end | browser flow through real endpoints | Playwright (Phase 2) | `tests/e2e/` | before release |
| Performance | budgets in `STATUS.md` §6 | scripts | `tools/benchmark.py` | before release, and after solver changes |
| On-server | real hosting behaviour | probe + manual | `tools/hosting_check.php` | before each release |

---

## 2. The invariants are the test plan

Each invariant from `SYSTEM-DESIGN.md` §14 has at least one test that would fail
if it were broken. This is the minimum bar for a trustworthy release.

| Invariant | Test | Current state |
|---|---|---|
| I1 accounting reconciles | `test_heuristic_accounting`, `test_cg_accounting` (assert inside `_summarise` as a backstop) | passing |
| I2 exact coverage, no over-production | `test_demand_exactly_satisfied` + `tools/validate.py` demand check | passing |
| I3 four waste categories never merged | report renderer test | Phase 3 |
| I4 no unproven optimality claim | `test_matches_exact_optimum_small`, `tools/validate.py` label check | passing (616 trials) |
| I5 gap formula | solver unit test + API validator test | solver passing, API Phase 2 |
| I6 lengths imported as-is | golden file comparing imported lengths to source cells | Phase 1 |
| I7 cut → bar mark provenance | DB integrity query + export test | Phase 2/3 |
| I8 grades never mixed | group-key unit test | Phase 2 |
| I9 integer millimetres | payload validator tests (reject floats/strings) | Phase 2 |
| I10 immutability | no UPDATE path; test that a mapping change creates a new optimisation | Phase 2 |
| I11 no client-side optimisation | review rule; no numeric derivation in React except formatting | review |
| I12 no resident services | review + deployment audit (no Cron, no Passenger app) | review |

A change that removes a test guarding an invariant requires an ADR.

---

## 3. Fixtures

`tests/fixtures/` holds small, anonymised workbooks that represent real variety:

| Fixture | Represents | Must exercise |
|---|---|---|
| `simple-12col.xlsx` | the clean case | header row 1, all columns mapped |
| `messy-headers.xlsx` | consultant format | header row 6, merged cells, two title rows |
| `multi-sheet.xlsx` | one workbook per building | 3 sheets, one irrelevant |
| `legacy.xls` | old binary format | same content as `simple-12col` |
| `csv-semicolon.csv` | exported from other software | `;` delimiter, decimal comma |
| `bad-rows.xlsx` | dirty data | text in quantity, 0 length, duplicate marks |

Rules: **under 1 MB each**, anonymised (no real project or client names), each
accompanied by an expected-JSON golden file when used for golden tests. Add a new
fixture whenever a real file breaks the importer — that is how the importer
becomes robust.

The automatic-import cases ([ADR-0018](ADR/0018-automatic-import-first.md)) and
the value-reading cases ([ADR-0019](ADR/0019-read-the-values-when-the-heading-is-not-a-heading.md))
are **built in the test** with openpyxl (`AutomaticImportTests`,
`ValueReadingTests`), not committed, so each one states its own layout where a
reader will see it:

| Case | Asserts |
|---|---|
| `120 cm` + `2.45 m` + `2450` in one column | units are read per value (`units.source = cell`) |
| bare `2.45` / `3.2` | `units.source = magnitude`, `ambiguous = true`, `samples` offer mm/cm/m |
| the same workbook answered `cm` | `source = answer`, values rescaled, question closed |
| a `(cm)` heading | `source = header`, no question |
| two identical rows | both kept, `duplicates.rows = 2`, `duplicate_rows` note |
| two rows differing only in an unmapped column | **not** called duplicates |
| two tables + a `TOTAL` between them | 2 tables, subtotal skipped, title above each becomes `member_ref` |
| a two-row merged heading | `header_rows = [0, 1]`, all five columns mapped |
| cover / BBS / notes sheets | `best_sheet = 1`, `auto_selected = true`, explicit sheet still obeyed |
| `Size / Len / Count`, `Bar Ø / L / Q'ty` | understood from the headings and the values |
| `Dia + Cutting Length` and no quantity | `missing_columns` with `detail.missing = ["quantity"]` — never invented |
| titles and a notes block | no row is invented from prose |

The value-reading cases reproduce the verdict of the engineer who owns a
workbook, and pin the evidence rules in both directions:

| Case | Asserts |
|---|---|
| `Item / Mark / Cutting Length / Remarks`, `Ø12`/`D12`, `SUB TOTAL` | 4 rows, diameters `[12, 12, 16, 16]`, quantities `[64, 12, 16, 12]`, 104 pieces / 261 180 mm, **0 questions**, both subtotals listed as skipped |
| the same sheet | `columns.diameter_mm.match = "inferred"`, and the note names the heading it came from |
| `Ø12`, `D12`, `12 mm`, `D-12`, `T16` | all read as diameters (12, 12, 12, 12, 16) |
| `64`, `64 pcs`, `12 No.`, `12 each`, `16` | all read as quantities |
| `SUB TOTAL`, `Sub-Total`, `S/Total`, `TOTAL:`, `GRAND TOTAL`, `Σ`, `Summary` | each skipped, none flagged, the row below still read |
| two tables **side by side** on one heading row | 4 rows, 15 pieces, each block keeps its own columns, `segment = [1, 2]` / `[2, 2]` |
| a second table with no quantity column | the complete table is imported, the incomplete one is named (`tables_incomplete`), one question |
| a caption between data rows (`Lap lengths to BS 8666`) | skipped, the row below it still read |
| the evidence functions themselves | a grade (`B500BWR`), a constant spacing (`150`) and a total (`37 600`) clear no threshold; `Ø12`/`D12`, `64 pcs`, `2 350 mm` do |
| an `infer_columns` that must not invent | a `Qty` column of `2 350 mm` loses the mapping and nothing is invented in its place |

---

## 4. Golden files

```
tests/fixtures/messy-headers.xlsx
tests/golden/messy-headers.mapping.json     ← chosen mapping, header row
tests/golden/messy-headers.rows.json        ← expected normalised rows
tests/golden/messy-headers.result.json      ← expected solve summary (bars, optimality)
```

The result golden file stores **summary values plus the full bar list**, so a
solver change that alters a plan is visible in review. When a change legitimately
alters a plan (e.g. a bug fix), regenerate the golden file **and** explain the
diff in the commit message — never regenerate silently.

---

## 5. Property tests (the highest-value tests here)

`tools/validate.py` generates random small instances and compares against an
exact piece-to-bin MIP. It checks three things that matter:

1. demands are met exactly (I2);
2. accounting reconciles (I1);
3. a `PROVEN_OPTIMAL` claim is true (I4), and a worse-than-exact outcome is never
   labelled optimal.

Run it on every solver change: `python3 tools/validate.py --trials 200 --seed 11`.
Zero failures is the bar. Add new seeds, never replace old ones — they are a
regression corpus.

---

## 6. Performance regression

Thresholds live in `STATUS.md` §6 (and are enforced by review, not automation,
because hosting is shared):

| Check | Command | Bar |
|---|---|---|
| Single-group worst case | `tools/benchmark.py --instances XXL --single-group` | ≤ 10 s median |
| Realistic multi-group | `tools/benchmark.py --instances XXXL` | ≤ 3 s median |
| Peak memory | reported by the harness | ≤ 200 MB |
| Naive-MIP baseline unchanged | `tools/benchmark_baseline.py` | still fails to prove at 400 pieces |

Any solver change that regresses a budget by > 20% needs justification in the
commit message and an entry in `STATUS.md`.

---

## 7. Failure injection (Phase 2)

These are not hypothetical; each maps to a hosting failure mode in
`SYSTEM-DESIGN.md` §13.

| Injected fault | Expected |
|---|---|
| interpreter path points to nowhere | `E3005`, health endpoint reports unavailable, no stack trace to user |
| child killed mid-solve | `E3003` after deadline, lock released, no partial result row |
| result JSON truncated | `E3004`, logged with correlation id, nothing stored |
| result JSON with a float length | `E3004` (schema violation) |
| stock bar shorter than longest cut | `E3001` before Python is invoked |
| two simultaneous requests | second gets 429 with `retry_after_s` |
| 20,001-row workbook | rejected by row cap with a clear message |

---

## 8. On-server checks before each release

1. `GET /api/health` → engine available, expected OR-Tools version.
2. One real BBS through the UI → results match the sandbox for the same input.
3. Re-run the probe benchmark → within 30% of the recorded baseline, else
   investigate before releasing.
4. Two-browser concurrency test → no 508, no orphaned processes (`ps` check).
5. Export both formats → open them on a machine that has never run the app.

---

## 9. What we do not test

* OR-Tools or PhpSpreadsheet internals — pin versions instead.
* Exact wall-clock timings in CI-like conditions (shared hardware is noisy; use
  budgets with generous margins).
* UI pixel appearance — behaviour and data correctness matter more; visual checks
  are manual before release.
* Every possible malformed workbook. Fixtures accumulate from real failures;
  speculative cases are not written in advance.
