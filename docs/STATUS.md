# Project status

**Updated:** 2026-12-29 · **Mode:** local development on Windows (no hosting yet) · **Next action:** pull `main`, export a plan and look at it in Excel itself — the gridlines are back on every sheet, every cell keeps its hairline box, and the bar layout is now drawn (one rectangle per cut in the 64-wide layout column, white edges, green or red tail) instead of painted across 48 cells ([ADR-0031](ADR/0031-the-bars-are-drawn-and-the-grid-stays-on.md)). If a bar is still not the reference's, say which bar and what is off — length, colour, or where the tail starts. Then send the next messy file: whatever it asks a question about is the next heading wording to teach

This is the only file that answers "where are we?". If it disagrees with another
document, this one wins until corrected.

---

## 1. Phase

Development and testing happen **entirely on the user's PC** until hosting is
acquired. Hosting compatibility is no longer a gate for writing code — it is a
deferred verification task before deployment.

| Phase | State | Gate to leave it |
|---|---|---|
| 0 — local environment | **verified on Windows**: doctor and full test suite pass; Composer downloads remain blocked by network timeouts | `scripts\doctor.ps1`, `scripts\test.ps1`, and `/api/health` pass |
| 1 — spreadsheet ingestion | **built, awaiting your run** | ≥ 95% auto-mapping on real files; 2,000 rows parsed within budget (`upload → automatic preview → confirm` implemented, mapping only as "Advanced"; only your file has been read) ([ADR-0018](ADR/0018-automatic-import-first.md)) |
| 2 — optimiser integration | **built, awaiting your run** | 20 schedules end-to-end locally, zero failed jobs, labels verified (`POST /api/optimisations` implemented; real `proc_open` still unverified here) |
| 3 — results and exports | **in progress** | results screen, 1-D bar drawings, cutting list, browser printing, CSV, XLSX **and PDF** built |
| 4 — hardening and release candidate | not started | security pass + deployment runbook written |
| 5 — hosting acquisition and deployment | **deferred by decision** | probe gates G1–G10 pass on the acquired server |

---

## 2. Hosting gates — deferred, not abandoned

Nothing below can be evaluated without a server. They stay listed so they are
not forgotten; they are **not** prerequisites for local development.

| # | Gate | Status |
|---|---|---|
| G1–G10 | `proc_open` family, Python, OR-Tools, memory, timeouts, uploads, 5,000-piece solve, 45 s child, end-to-end | **DEFERRED — no server** |

The probe (`tools/hosting_check.php` + `.py`) is already written and waits. It
has two doors: the page (`?token=…&bench=1&long=1`) and **the account's shell**
(`php tools/hosting_check.php --bench --long --python=… > probe.json` — no
upload, no token, one JSON document on stdout and a table on stderr). The shell
door is preferred because it also reaches G10. When a server exists: run it,
commit the JSON to `docs/hosting-evidence/`, delete the probe, fill this table
in. Exact commands: `docs/hosting-evidence/README.md`.

A shell run flags G4–G6 `sapi_specific`, because cPanel keeps a separate php.ini
for the CLI and those three limits are the web SAPI's to honour.

Local note: your PC's PHP has **no** `disable_functions` restrictions, so a local
pass proves the code works — it does **not** prove hosting compatibility. Those
are separate risks and both are documented.

---

## 3. Done

| What | Evidence |
|---|---|
| Architecture and decisions (proposal revision 2) | `docs/TECHNICAL-PROPOSAL.md` |
| Pattern-based solver: CG, exact pricing, near-optimal enumeration, integer master, repair, fallback | `optimizer/solver.py` |
| Python CLI contract (job in, result out, atomic writes, exit codes) | `optimizer/cli.py` |
| Python tests: 8 passing | `tests/test_solver.py` |
| Cross-validation vs exact MIPs: 616+ trials, 0 failures, 0 false optimality claims | `tools/validate.py` |
| Benchmarks: 10,000 pieces / one group / 2.85 s median, proven optimal | `docs/benchmarks/*.json` |
| Hosting probe (written, deferred) | `tools/hosting_check.php`, `.py` |
| Documentation system, structure, data model, API, ADRs, tracking | `docs/README.md` |
| **PHP application core**: autoloader, `.env` loader, config, error catalog (15 codes), router, JSON envelopes, health endpoint, DSN builder | `app/`, `public/index.php`, `bootstrap/autoload.php` |
| **PHP test suite**: 274 tests / 1 965 assertions, **executed green in wasm PHP 8.4.1** | `tests/php/run.php` |
| **Front-controller smoke test**: routing → JSON → graceful degradation, **executed** (`status=degraded` with no DB/driver, as designed) | `tests/php/smoke.php` |
| **Windows tooling**: doctor / setup / serve / test scripts | `scripts/*.ps1` |
| Local setup guide with expected outputs | `docs/LOCAL-SETUP.md` |
| **Process layer**: `proc_open` argv-array spawn, wall-clock deadline, non-blocking drain, output cap that refuses to parse half a result | `app/Process/{PythonRunner,ProcessResult,ProcessException}.php` |
| **Engine health probe**: `/api/health` executes `optimizer/health_probe.py` and reports python/OR-Tools/GLOP-SCIP-CBC instead of merely checking a file exists | `optimizer/health_probe.py`, `app/Http/Health.php::parseProbe` |
| **Schema**: cutting-plan tables in forward-only migrations; cleanup migration `0005` provides removal of account identity and ownership records while retaining schedules and plans (InnoDB, `utf8mb4_unicode_ci`, `BINARY(16)` ids, append-only result tables, TTL lock table) | `database/migrations/*.sql` |
| **Migration runner**: ordering + naming + SHA-256 immutability enforced by unit-tested pure logic (`MigrationSet`) and a per-statement SQL splitter | `tools/migrate.php`, `app/Support/{MigrationSet,SqlSplitter}.php` |
| **Python tests: 35** (solver 8, health probe 5, schedule reader 22) | `tests/`, `optimizer/` |
| **Reading the values, not only the headings** (ADR-0019): evidence functions for diameter/length/quantity, inference that may contradict a heading, per-table judgement, tables side by side split into `segment`s, subtotal rows skipped and named, attention items carrying a severity so `stats.questions` counts only what a human must answer | `optimizer/bbs.py` (`infer_columns`, `_diameter_evidence`, `_quantity_evidence`, `_length_evidence`, `split_segments`, `_summary_rows`), `docs/ADR/0019-read-the-values-when-the-heading-is-not-a-heading.md` |
| **SaaS front end**: product page (hero with a drawn cutting plan, capabilities, measured benchmarks, plans, FAQ) and workspace shell (sidebar, KPIs, live system status, honest empty states) | `resources/` — React 18 + TypeScript + Vite |
| **Front-end build pipeline**: `npm run build` = strict `tsc --noEmit` + Vite bundle into the git-ignored `public/assets/`; wired into `setup.ps1` and `test.ps1` | `package.json`, `vite.config.ts`, `tsconfig.json` |
| **Front-end consistency check**: every class used in TSX must exist in the stylesheet, tokens must be declared, no duplicate top-level selectors (verified by injecting a typo) | `tools/check_frontend.py` |
| **HTML delivery**: `/`, `/app`, `/app/{section}` serve the bundle; unbuilt bundle ⇒ readable instruction page, not a blank screen; `no-store` HTML + immutable hashed assets | `app/Http/Html.php`, `public/index.php`, `public/.htaccess` |
| **1-D bar drawings**: every stock bar drawn left→right to scale — pieces in their cut length's colour, trim/kerf in grey, reusable offcut pale green, scrap pale red — with a colour key, a per-diameter stack of bars, and the same drawing in the workbook | `resources/components/BarLine.tsx`, `resources/lib/layout.ts`, `app/Spreadsheet/CuttingPlanWorkbook::segments()` (drawn) and `::strip()` (the PDF) |
| **Excel workbook export**: a dependency-free .xlsx writer (stored zip + inline strings + fills/borders/merges/frozen panes/print setup) and a three-sheet cutting plan; opened with openpyxl to prove a real spreadsheet app reads it | `app/Spreadsheet/*`, `tools/export.php`, `tools/export_check.py`, `GET /api/optimisations/{id}/export.xlsx` |
| **One-screen Summary** (ADR-0012): the six-section, 51-row Summary became three blocks and three lines of small print (25 rows) — balance, rules and the three verification states kept as *lines*, not tables; the plan screen lost its duplicate legend panel, its five per-diameter chips and its verification panel. The row limit is a test. | `app/Spreadsheet/CuttingPlanWorkbook.php`, `resources/components/PlanView.tsx`, `docs/ADR/0012-cut-the-report-back-to-one-screen.md` |
| **Three verification levels** (ADR-0011): `calculation` checked, `optimisation` proven or best-found, `engineering_input` not checked — carried in the plan payload, shown as a ledger on the Summary sheet and on the plan screen; no single "verified" badge anywhere | `app/Http/SchedulesApi.php::verification()`, `app/Spreadsheet/CuttingPlanWorkbook.php`, `resources/components/PlanView.tsx` |
| **Two masses**: `stock_weight_kg` (bars bought, 303.4 kg) next to `weight_kg` (pieces cut, 284.3 kg), reconciled per diameter in a `MATERIAL MASS` table with the difference named as the offcut and scrap | `app/Job/ResultValidator.php`, `app/Http/SchedulesApi.php`, `app/Spreadsheet/CuttingPlanWorkbook.php::massTable()` |
| **Workbook redesigned as a report**: ink header banner (brand kicker, title, context line), the answer line first, four KPI figures on one band, named sections with a hairline rule (`THE ORDER`, `BY DIAMETER`, `WHERE THE STEEL GOES`, `COLOUR KEY`, `CHECKED BEFORE IT WAS STORED`), no autofilter, no gridlines, machine labels translated, and a white cut mark on the bar drawing wherever one piece ends so equal pieces can be counted | `app/Spreadsheet/CuttingPlanWorkbook.php`, `docs/ADR/0010-workbook-is-a-report.md`, `tools/render_workbook.py` |
| **Upload → optimise → plan over HTTP**: 5 routes, JSON envelope `{data}`/`{error}`, file-per-record store (`storage/schedules/{id}/`, `storage/plans/{id}.json`), JSON-only writes with a 256 KiB cap, same-origin check, storage errors as `E4001` + correlation id | `app/Http/{SchedulesApi,Request,RequestException,ApiResponse}.php`, `app/Storage/FileStore.php`, `public/index.php` |
| **Workspace screens that do the work**: drag-drop upload, **automatic import preview** (worksheets and tables found by the reader, per-field Confirmed / Understood / Check-units chips, the one unit question with its three readings, duplicates listed but kept), manual mapping only as a closed "Advanced" section,
per-row problem tags, stock length 6/9/12/15 m + kerf/trim/offcut, answer headline with bar counts per diameter, per-bar cutting list, plan history, print stylesheet, CSV export | `resources/pages/{Schedules,Optimisations,Plans}.tsx`, `resources/components/{UploadCard,SchedulePreview,MappingForm,RunForm,PlanView}.tsx` |

Commits: `711bea9` (engine), `8654393` (documentation system), plus the
local-development commit.

---

## 4. Verification matrix — what is actually proven

The agent's sandbox has Python, Node, and WebAssembly PHP 8.4 with `json`/`ctype`
only. Claims below are exactly what was executed.

| Area | Verified? | How | Notes |
|---|---|---|---|
| Python solver and CLI | **Yes** | real CPython + OR-Tools runs | 8 unit tests, validation suites |
| Benchmarks | **Yes** | `tools/benchmark.py` | 2-vCPU sandbox numbers |
| PHP logic (env, config, router, errors, JSON, health, DSN, probe parsing, SQL splitting, migration planning, HTML delivery, import + job + result verification, import notes and per-field status, request guards, HTTP endpoints, plan store, lock + idempotency, CSV export, XLSX writer, workbook layout, patterns) | **Yes** | `tests/php/run.php` in wasm PHP 8.4.1 | 274 tests / 1 965 assertions, 0 failures |
| Schedule reader (`optimizer/bbs.py`), **as a child process** | **Yes** | `subprocess.run([sys.executable, "-m", "optimizer.bbs", …])` — the same invocation PHP makes | 6 `ChildProcessTests`; JSON on stdout, exit codes, UTF-8 under a cp1252 console |
| Schedule reader (`optimizer/bbs.py`), in process | **Yes** | real CPython + openpyxl, against **your** footing schedule and workbooks generated in the tests | 111 tests; 8 rows / 104 pieces / 261 180 mm read from your file, and automatic detection (per-value units, ambiguity + answer, duplicates kept, two tables, merged heading, sheet auto-pick) proven on synthetic layouts; plus the workbook owner's verdict reproduced (`ValueReadingTests`): `Ø12`/`D12` read as diameters, `64`/`12` as quantities, `SUB TOTAL`/`GRAND TOTAL` skipped and named, two tables side by side split, a half table named rather than guessed |
| Schedule reader **at scale** | **Yes** | `tools/gen_schedule.py` (fixed seed) + `tests/test_bbs.py::ScaleTests` + `tools/benchmark_parse.py` | 2 000 and 20 040 rows: every row parsed, `TOTAL` footer excluded, CSV and XLSX agree, `MAX_ROWS` cap enforced, `source_row` 1-based (first data row = 4); 2 000-row XLSX read in 437 ms median wall — `BENCHMARKS.md` §7 |
| Import → job → verify chain (PHP half) | **Yes** | wasm PHP 8.4.1 with **recorded** reader output and **recorded** engine output (`tests/fixtures/bbs/`) | 48 tests; reproduces 23 bars of 12 m, refuses 9 mutated results, refuses a plan whose unit question or column question is unanswered (`E2009`, with the reader's own question as the message, engine not started), and carries `answers` (mapping, unit, repeats) into the plan request |
| Upload → preview → optimise → plan **through the endpoint objects** | **Yes** | `SchedulesApiTest` / `ApiRequestTest` with fakes for the file, the reader and the engine; 24 tests | request validation, idempotent store, `preview_error` path, the upload reading with **no sheet and no unit**, answering the unit question, plan projection, list ordering, `E1005`/`E1006`/`E2008`, plus the repeat request returning the stored plan (`reused: true`, engine not started), the 429 while locked, the lock released after a failure, and a stale lock stolen |
| **Failure injection — engine unavailable** | **Yes** | `OptimisationServiceTest` + `ApiRequestTest`, with a fake runner replaying each real exit path of `optimizer/cli.py` | missing interpreter → `E3005` (503, `PYTHON_BIN` in the detail); killed child (exit 137) → `E3005` with the exit code; ours deadline → `E3003`; corrupt / truncated / non-object stdout → `E3004`; engine refuses the job (exit 2) → `E3001` with the engine's own sentence. The storage catch-all no longer swallows engine failures as `E4001` |
| **Export reproducibility** | **Yes** | two separate PHP processes exporting the same stored plan (`tools/export.php --out -` twice, decoded and hashed) and `PlanWorkbookTest` in-process | identical sha256 (`a7071af0…`, 72 540 bytes) from two separate PHP processes, and from `export_check.py`'s own pair of builds; the ZIP uses a fixed DOS timestamp and `docProps/core.xml` now carries the **plan's** `created_at`, not the export clock; `export_check.py` rebuilds and compares by itself |
| **Cutting patterns** | **Yes** | `PlanWorkbookTest`, `tools/export_check.py` (openpyxl) | 5 distinct runs cover the 23 bars at 12 m, 4 runs cover the 52 at 6 m; multiplicities are asserted to add up to the bar count the cutting sheet draws |
| The workbook owner's verdict, end to end through the PHP layer | **Yes** | the real reader payload (`parse_file` on the reconstructed sheet) fed to `RowValidator` in wasm PHP 8.4.1 | 4 rows, 104 pieces, 261 180 mm, Ø12 76 pcs / 185.80 m and Ø16 28 pcs / 75.38 m — the owner's own numbers; `needs_attention: 0`, two summary rows listed as skipped, the two inferred columns named against the headings they came from |
| The same path through **real HTTP + multipart** | **No** | wasm PHP has no `$_FILES`/`move_uploaded_file` | your PC: import the workbook at `/app/uploads` |
| CSV cutting-list export | **Yes** | `PlanCsvTest` against the recorded 12 m result | 5 tests: header, one row per bar, quoting, formula-injection guard, empty plan |
| Mass reconciliation (pieces vs bought, per diameter) | **Yes** | `ResultValidatorTest` (170.7 kg Ø12, 132.7 kg Ø16, 19.1 kg left over), `PlanWorkbookTest`, and `tools/export_check.py` which recomputes bought − cut == left over from the sheet itself | nominal d²/162 kg/m, not a weighbridge figure |
| The three verification levels | **Yes** | `SchedulesApiTest` (exact payload), `PlanWorkbookTest` (three named rows), `export_check.py` (CHECKED / PROVEN / YOUR CHECK present) | the third level is honest by construction: nothing in the product checks a drawing |
| Excel workbook (a real spreadsheet application can open it) | **Yes** | the file built by `tools/export.php` was opened with **openpyxl** — an independent reader — for 12 m and 6 m | 4 sheets (Summary, Cutting plan, Patterns, Offcuts), 23 bars / 1 104 painted strip cells (12 m) and 52 bars / 2 496 (6 m); banner, answer line, four KPI cards and five sections found in the new layout; no autofilter, no gridlines; landscape cutting plan; `zipfile.testzip()` clean; numbers match the verified plan |
| PDF (a real PDF reader can open it) | **Yes** | `tools/pdf_check.py` hands the file to **pypdf** — an independent implementation — for the 12 m, 6 m and 2 000-bar plans | 3 pages / 34 792 B, 4 pages / 51 307 B, 73 pages / 2 113 901 B; `%PDF-1.4` to `%%EOF`, A4 media box, `Ø12` intact in the extracted text, 248 filled rectangles, `Page 1 of 3`; text matches the verified plan (23 bars, 94.6 %, 10.90 m, 303.4 kg) |
| A plan with **no grade** in its schedule | **Yes** | `App\Job\PlanText` + a test per artefact: PDF (`PlanPdfTest`), workbook (`PlanWorkbookTest`), CSV (`PlanCsvTest`), and the screen | "grade not given" everywhere instead of a blank cell, plus one warning sentence on page 1, in the Summary and as a banner; a graded plan carries no warning and the workbook still hashes to `a7071af0…` |
| Every minimum-bar plan for a group | **Yes** | `tools/plan_alternatives.py`, OR-Tools-free, checked against the engine's answer | Ø16: 13 feasible patterns, 7 bars, 10 minimum-bar plans, exactly 3 of them two-pattern; ours has 0 scrap and the largest smallest offcut (1 020 mm) |
| How the PDF **looks** | **Yes, as an image** | the pages were rendered to PNG with PyMuPDF (`docs/images/pdf-summary.png`, `pdf-cutting-plan.png`) and inspected: figures, tables, the drawn strips and the offcut tables | a raster of our own file, so it shows what a PDF viewer draws — but not how your printer scales it |
| How the workbook **looks** | **Partly** | `tools/render_workbook.py` paints the sheets from openpyxl into a PNG (fills, merges, widths, heights, alignment, type size, number formats) and was used to iterate the layout | a design aid, not a renderer: it does not wrap text or lay out exactly as Excel does — the final judgement needs Excel/LibreOffice on your PC |
| The 1-D drawing maths (segments, colours, order, overflow) | **Yes** | `resources/lib/layout.ts` compiled with `tsc` and executed in Node against the recorded engine bars | 23 bars: no segment overflow, colour = cut length, remainder class correct, order preserved |
| How the drawings *look* | **No** | no browser in the sandbox | open `/app/plans`, compare against the workbook |
| The same chain through a real child process | **No** | wasm PHP has no `proc_open` | your PC: `php tools\pipeline.php --file tests\fixtures\bbs\footing-schedule.xlsx` |
| Python health probe, healthy **and** failing path | **Yes** | real CPython runs: venv → `ok:true` (all solvers), system python without OR-Tools → `ok:false`, exit 1, `ModuleNotFoundError` | same code path `/api/health` runs on your PC |
| `proc_open` spawn, timeout kill, output capping (the actual syscalls) | **No** | wasm PHP has no `proc_open`; only the pure parts are tested | your PC: `/api/health` proves spawn, `scripts\test.ps1` proves the rest |
| PHP syntax of all files | **Yes** | `token_get_all(TOKEN_PARSE)` over all 76 files | |
| PhpSpreadsheet import | **No** | needs zip/dom/mbstring/gd | not on the import path any more (ADR-0009); only reports will need it |
| Migration SQL executed against MariaDB | **No** | no MySQL server/driver in sandbox; the 12 `CREATE TABLE` statements were parsed as MySQL DDL and FK types/nullability cross-checked, which is not the same as running them | your PC: `php tools\migrate.php` |
| Database access (PDO) | **No** | no MySQL driver in sandbox | your PC: `/api/health` → `database.ok` |
| Front-end type check and bundle (`tsc`, `vite build`) | **Yes** | Node 22 + npm in the sandbox; 219 kB JS / 66 kB gzip + 34 kB CSS | `npm run build` in `scripts\test.ps1` |
| How the interface *looks* in a real browser | **No** | no browser in the sandbox | open `/`, `/app/uploads`, `/app/optimisations`, `/app/plans`; report layout issues |
| Composer / PHPUnit | **No** | Composer not installed in sandbox | your PC: `setup.ps1` |
| PowerShell scripts | **No** | no Windows/PowerShell in sandbox | your PC: first run |
| Everything hosting-related | **No** | no server | Phase 5 |

Rule: no document may claim a green result for a row marked No until you report
it. When you do, this table is updated with the date and the command output.

---

## 5. Next (in order)

| ID | Task | Owner |
|---|---|---|
| P0-01 | Clone, copy `.env.example` → `.env`, run `scripts\doctor.ps1` | user |
| P0-02 | Run `scripts\setup.ps1`, report the summary lines | user |
| P0-03 | Run `scripts\test.ps1`, report the suite table | user |
| P0-04 | Open `/api/health`, confirm `"status":"ok"` with `engine.executed: true` and `database.ok: true` | user |
| P0-04b | Run `php tools\migrate.php` and paste the output — first real test of the schema | user |
| P0-04c | Open `/` and `/app`, report anything that looks wrong (spacing, contrast, mobile) — the agent cannot see a rendered page | user |
| P0-05 | Report any failures; agent fixes and adds a regression test | both |
| P1-01 | PHP request layer verification: JSON-only writes and same-origin checks | agent |
| P1-02b | Back up the database, then apply migrations `0001`–`0005` and confirm the cleanup on MariaDB 10.4 | user |
| P0-04d | Import your workbook at `/app/uploads` — **the new screen should go straight to a preview**; report any question it asks that it should have answered itself, then run 12 m and open the plan | user |
| P4-07 | Open the PDF on your PC and print it — one page of answer, then the bars (P3-04 marked done from the sandbox) | user |
| P2-13 | Tie-break among equally short plans (largest smallest offcut, then fewest patterns) | agent |
| P4-11 | Plan comparison view, on top of `tools/plan_alternatives.py` | agent |
| P3-09 | Write plans into the MariaDB result tables (today: JSON files in `storage/`) | agent |
| P0-04e | Re-run the reported workbook at `/app/uploads`: expect 4 rows / 104 pieces from both tables, `SUB TOTAL` and `GRAND TOTAL` listed as skipped, and **no question** — then the two harder files | user |
| P0-04f | Open the exported workbook beside `Rebar_Cutting_Plan_Styled_Final_v3.xlsx` and print it if you can. The four sheets carry that design; ADR-0030 lists the six deliberate differences. Say what still differs — the agent cannot see a rendered sheet | user |
| P0-07 | 3–5 anonymised schedules, so the importer is measured on more than one real file | user |
| P2-12 | Run `php tools\pipeline.php --file tests\fixtures\bbs\footing-schedule.xlsx` and paste the output — first proof of the real process boundary | user |

---

## 6. Blocked

| Item | Blocked by | Owner |
|---|---|---|
| Phase 1 completion (import accuracy) | 3–5 real BBS files as fixtures | user |
| Any hosting claim | no server acquired | user, later |

---

## 7. Baseline metrics (do not regress)

Sandbox: 2 vCPU, CPython 3.11.2, OR-Tools 9.15.6755 — `docs/BENCHMARKS.md`.

| Metric | Baseline | Budget | Hard limit |
|---|---|---|---|
| Solve, 5,001 pieces / 1 group / 12 lengths | 1.24 s | ≤ 10 s | 30 s |
| Solve, 9,998 pieces / 1 group | 2.85 s | ≤ 10 s | 30 s |
| Solve, realistic multi-group 9,998 pieces | 1.96 s | ≤ 3 s | 30 s |
| Python peak RSS (worst seen) | 112 MB | ≤ 200 MB | 512 MB |
| PHP unit suite | 274 tests, 1 965 assertions, ~2.5 s (wasm) | < 3 s | 30 s |
| Front-end bundle | 219 kB JS (66 kB gzip) + 34 kB CSS | < 250 kB JS | 500 kB |
| Excel export (12 m, 23 bars) | 61 kB, opens in 0.1 s with openpyxl | < 2 MB | 10 MB |
| PDF export (12 m, 23 bars) | 3 pages, 34 792 B, built in 114–221 ms (wasm) | ≤ 200 kB | 10 MB |
| PDF export (6 m, 52 bars) | 4 pages, 51 307 B | ≤ 200 kB | 10 MB |
| PDF export, 2 000 bars | 73 pages, 2 113 901 B, 1.6 s (wasm) | ≤ 5 MB, ≤ 10 s | 20 MB, 30 s |
| Plan alternatives, Ø16 group | 13 patterns, 10 minimum-bar plans, 66 ms | < 1 s | 5 s |
| Reading a 2 000-row workbook (XLSX, as a child process) | 437 ms median (393–466; 169 ms parse + ~270 ms interpreter/openpyxl) | ≤ 2 s | 10 s |
| Reading a 10 000-row workbook (XLSX) | 1 001 ms median | ≤ 5 s | 20 s |
| Python unit suite | 111 tests (+3 skipped), 10 s | < 15 s | 30 s |
| Optimality claims verified vs exact MIP | 616/616 | 100% | 100% |

---

## 8. Decisions and open questions

1. ~~Report layout: page per bar or page per pattern type?~~ Answered: **neither** — one
   continuous numbered bar list, one block per bar, never split across a page
   ([ADR-0015](ADR/0015-the-printed-plan.md)).
2. ~~Weights in kg alongside mm (`d²/162`)?~~ Answered: **yes, as small print** — one mass
   line on the summary plus a `kg` column per diameter; millimetres stay primary (ADR-0015).
3. ~~Multiple sheets per optimisation?~~ Answered: **one deliverable per file** — a
   4-sheet workbook or a 3-page PDF, never one file per diameter (ADR-0015).
4. ~~Offcut threshold per account, per diameter, or per saw?~~ Answered: **per plan,
   operator-set**, default 1 000 mm, printed in the *Rules* line (ADR-0015). Same
   answer added 5 mm kerf and 20 mm end trim as the plan defaults.
5. Largest realistic BBS in pieces — is `MAX_ROWS=20000` generous or tight?
6. Single-tenant per installation, or several companies?
7. ~~Local database: MariaDB 11.4 or MySQL 8?~~ Answered: **MariaDB 10.4.28** on the PC,
   production target still 11.4. The migration SQL therefore avoids 10.6+ syntax
   and is written for the older of the two.

---

## 9. Session log

Newest first. One entry per session; facts and file paths.

### 2026-12-28 — agent — account authentication removed

- Removed the web and Flutter sign-in/sign-up and account surfaces, provider
  session handling, Bearer-token requests, PHP authentication/ownership classes,
  related configuration and authentication tests. The workspace now calls the
  existing import, optimisation, history and export API directly.
- Added forward-only migration `0005_remove_account_authentication.sql` and
  [ADR-0034](ADR/0034-remove-account-authentication.md). Existing migration
  files remain unchanged. Back up the database before applying `0005`; it
  removes account identity/ownership records but retains schedules and plans.
- Verified: PHP-WASM 8.4.29 reported 287 tests / 2,272 assertions / 0 failures;
  frontend typecheck, production build and 12/12 frontend tests passed; Python
  reported 118 tests passing; frontend consistency and documentation checks
  passed.
- Not verified: native PHP and MariaDB migration execution, real browser flows,
  Flutter/Dart analysis/tests and Android builds (those SDKs/drivers are not
  available in this sandbox). The PHP-WASM front-controller smoke test cannot
  run here because its PDO driver is unavailable.

### 2026-12-28 — agent — shared account profile and settings

- Did: Added a Clerk-backed web profile summary and Profile & security layout,
  plus a mobile Account tab with identity summary, the public Clerk Profile
  action, API connection details and sign-out. Recorded ADR-0033; no local
  profile store, internal UUID change or offline solver was added.
- Verified: `npm run typecheck`, `npm run build`, `npm run test:frontend`
  (13/13), `python3 tools/check_frontend.py` (0 problems), and
  `npm audit --omit=dev` (0 vulnerabilities). A temporary tree-sitter Dart
  parser read `account_display.dart`, `workspace_page.dart`, and
  `account_display_test.dart` with 0 syntax-error/missing nodes; this is not
  Flutter API or widget validation.
- Not verified: Flutter/Dart analysis and tests, Android rendering, live Clerk
  profile editing, or native password/security parity. Flutter/Dart SDK and a
  real browser are unavailable in the sandbox. Migration `0004` remains
  unapplied until the user runs it.

### 2026-12-28 — agent — Android release build follow-up

- The user's `flutter run --release` reached `:app:ReleaseMinSdkCheck` and
  stopped because no release keystore was configured; the signing guard remains
  intentional. Configured NDK `28.2.13676358` for the `jni` dependency and
  clarified the debug device-test versus signed-release commands in
  `mobile/README.md`.
- No Android build ran in this sandbox because Flutter and Java are absent.
  The Gradle, AGP, Kotlin and built-in-Kotlin messages are forward-compatibility
  warnings, not the reported build failure; a validated toolchain upgrade is
  still pending.

### 2026-12-28 — agent — Flutter analyzer follow-up

- Replaced the invalid `ChoiceChip.onChanged` callback with `onSelected`, added
  a compatibility dropdown adapter for Flutter versions before `initialValue`,
  and fixed the plan string interpolation lint. The dropdown adapter preserves
  the existing Flutter 3.27.4 minimum instead of raising the SDK requirement.
- The user-reported Flutter test run passed **13 tests**. A clean `flutter
  analyze` rerun remains required. This sandbox has no Flutter/Dart SDK; the
  independent Dart parser read 13 files with 0 ERROR nodes. Frontend typecheck
  and 11/11 frontend tests passed after restoring the locked npm dependencies.

### 2026-12-28 — agent — online Flutter client source

- Added the separate Android-first `mobile/` client for the user's online-first
  request: shared Clerk sign-in, Bearer tokens, upload/preview/mapping, server
  optimisation, history/detail and explicit sign-out. Mapping re-reads now
  preserve the web client's automatic-versus-explicit answer rules, the
  calculate action waits for importable rows with no open question, and plan
  warnings include sheet-total mismatches. Added the
  Android shell, Gradle wrapper and local release-signing configuration; no
  solver, offline cache or authentication/ownership rule was changed.
- Recorded [ADR-0032](ADR/0032-online-flutter-client-before-offline-solving.md)
  and the explicit MVP mobile exception. Offline calculation and low-end-device
  solving remain deferred.
- **Not verified:** Flutter/Dart SDK is absent, so `flutter analyze`, `flutter
  test`, Android build, live Clerk/device flows and memory use have not run.
  Existing PHP-WASM/frontend checks from the prior session remain unchanged.

### 2026-12-28 — agent — Clerk authentication and per-user ownership

- Added `@clerk/react` sign-up, sign-in, account/profile and user-menu surfaces,
  with fresh Bearer tokens attached by the API client. The public marketing page
  remains available; protected workspace routes are fail-closed without a Clerk
  key or session.
- Added provider-neutral internal UUID/identity abstractions, RS256/JWKS
  verification, transactional MariaDB identity mapping, migration
  `0004_authentication.sql`, and backend ownership checks for uploads, plans,
  previews, optimisation and exports. Clerk `sub` values remain external
  references; email matches do not automatically link accounts.
- Audited file-store listing and legacy fallback: access filtering happens
  before list limits, and a plan must have both an accessible owner and an
  accessible parent upload. Legacy ownerless uploads are not exposed to a new
  user implicitly.
- **Verified in PHP-WASM 8.4.29:** 298 tests / 2 345 assertions / 0 failures,
  including precomputed-token RS256, tamper, audience/expiry and cross-user
  isolation tests. **Verified in Node:** typecheck, production build and 11/11
  frontend tests. Native PHP lint, live Clerk/JWKS, MariaDB migration writes,
  real browser flows and Flutter integration remain deployment checks; no
  credentials or production data were created.

### 2026-12-29 — agent — the bars are drawn, and the grid stays on

- **The operator read the rendered sheet and rejected two things:** it was
  "full of white", and the bar layout was not the reference's. Both were fair.
  [ADR-0031](ADR/0031-the-bars-are-drawn-and-the-grid-stays-on.md) records why.
- **The bar layout was the wrong mechanism, not the wrong colours.** The
  reference's `xl/drawings/drawing1.xml` holds 127 `oneCellAnchor` rectangles —
  one per cut plus a tail per bar — and our export had 48 filled cells in
  columns 7–54. Cells snap to the column grid, so a 2 350 mm piece and a
  2 560 mm offcut drew the same width. The writer now emits drawing parts:
  `Sheet::rect()` collects shapes, `Sheet::drawingXml()` writes
  `xl/drawings/drawingN.xml`, `Xlsx` adds the sheet relationship file, the
  `<drawing r:id>` element and the content-type override. Nothing else in the
  package changed.
- **The geometry is the reference's, measured rather than guessed:** one
  64-character layout column, 8 px padding, the stock across 445 px, 15 px bars
  sitting 5 px into a 25 pt row, an 8 px floor on a tail, and a 1.4 px white
  outline round every shape. All 127 shapes match the reference's position and
  width to within 0.8 %; the tails are solid `#239B73` (reusable) and `#E45A52`
  (scrap) so a 15 px run still reads.
- **Gridlines are back on, everywhere.** `Sheet` now defaults to them, so the
  sheet reads as a spreadsheet with tables on it rather than a white poster. The
  hairline `#CADAD2` box on every styled cell is unchanged, so rows and columns
  are still unmistakable.
- **The 48-cell strip survives only in the PDF** (`strip()`), which draws with
  rectangles and has no drawing support; the workbook uses `segments()`. Both
  read the same plan.
- **Two tools grew eyes:** `tools/export_check.py` now reads the drawing part out
  of the zip and counts rectangles (openpyxl cannot see them), and
  `tools/render_workbook.py` paints gridlines and anchored shapes, so the design
  aid can actually show the design.
- **Verified:** PHP **274 tests / 2 170 assertions / 0 failures** (wasm 8.4.1) on
  a harness re-provisioned from scratch; the real export at **137 759 bytes**,
  `tools/export_check.py` clean (4 sheets, 23 bars drawn as 127 shapes, 104
  cuts); every sheet rendered to PNG and compared with the reference's own
  render.

### 2026-12-29 — agent — the workbook now wears the operator's own design

- **The operator sent a styled workbook, not a description:**
  `Rebar_Cutting_Plan_Styled_Final_v3.xlsx` — our four sheets, our sentences,
  their skin — and said clone it exactly, export only. It was read cell by cell
  (values, fonts, fills, borders, merges, widths, heights, freeze panes) and
  adopted whole in [ADR-0030](ADR/0030-the-workbook-wears-the-operators-design.md).
- **What the sheet is now:** four-band header on every sheet (kicker · title +
  `94.6% used` · context · one sentence), `#075B4B` brand tiles, `#0F806A`
  column-header bands, mint `#E6F3ED` KPI tiles and totals, `#F3F8F5` zebra rows,
  a `#CADAD2` hairline round every cell, Aptos 10 body with Aptos Display for the
  title and the big numbers, a solid swatch per colour-key line, and group bands
  per diameter on the cutting sheet.
- **Writer changes:** `StyleBook` gained a typeface (`font`) and a border colour
  (`borderColor`) — the design uses two cuts of one face and two hairline colours,
  and neither was expressible before. `Palette::PIECES` now opens with the file's
  own four swatches (`#315FE8`, `#E98243`, `#159B83`, `#8560C7`) and
  `resources/lib/layout.ts` moved with it, so screen, workbook and PDF still draw
  a length in one colour.
- **The stacked bar is retired, with a reason:** the design's columns are
  18/27/12/12/14/13/30 wide, so a bar across them would draw the 1.1 % scrap
  segment wider than the 3.9 % offcut. The sentence states the split; the
  measured bar survives where it is honest — 20 block characters per table row.
- **Six deliberate differences from the file** (ADR-0030 lists them): gridlines
  stay off, two 9 pt spacers are one 18 pt spacer (same gap, one row fewer, 26-row
  budget kept), the gauge is right-aligned, `scrap` is red on Offcuts too, the
  `Used` cell follows its row's stripe, and `Pcs/bar` is blank in the Patterns
  total.
- **Verified:** PHP **274 tests / 1 965 assertions / 0 failures** (wasm 8.4.1),
  including a new test that holds the house style (typefaces, five surfaces, the
  hairline, the group-band wording, the kicker on all four sheets) and the
  palette; `tools/export_check.py` on a real export (four sheets, 23 bars,
  1 104 strip cells, 25-row Summary, five patterns); `tsc --noEmit`,
  `npm run build`, `check_frontend.py`, `check_docs.py`, `pytest` — all clean.

### 2026-12-29 — agent — seven notes on the flow, and a workbook redrawn as a dashboard

- **The operator used the new flow and sent seven notes.** Six were about the
  same screen and one about the workbook; they are answered together in
  [ADR-0028](ADR/0028-a-step-replaces-the-step-before-it.md) and
  [ADR-0029](ADR/0029-the-workbook-is-a-dashboard.md).
- **One step replaces the step before it.** `stage` is one value and one step
  renders; the pill row became a rail (brand · *New job* · Schedule · Check ·
  Plan · Cutting list · status foot) with finished steps ticked and clickable;
  the step's action moved into a sticky `.work-bar` at the foot of the workspace,
  with `RunForm` registering its button there (`onAction`) instead of drawing it
  twice. *Confirm and optimise* no longer opens anything "at the bottom" —
  Step 4 is named **Cutting list**, and `PlanView`'s own answer box is the only
  summary on it (the band above it is gone).
- **The check screen is a readout**: rows · pieces · metres · tables · *the
  sheet's totals add up* in one strip, statements that need no decision collapsed
  into a quiet list, a card only for a warning or a question (ADR-0027's
  "cards" rule, applied to the screen it was written for).
- **Advanced mapping opens pre-set** from the columns the reader recognised
  (`initialMapping`), marked as preset, so changing one column is one change.
- **Bug found by the notes:** the check said *"0 totals checked … the rows add up
  to the totals the sheet prints."* `PythonBbsReader::attention()` was dropping
  `checked` and `figures` (not on the sanitiser's whitelist), so the note counted
  zero figures while keeping the agreement sentence. Fixed on both sides — the
  pass-through keeps the count and the figures, and a totals note with nothing
  checked now says *"No total on this sheet could be checked"*.
- **The workbook, from scratch:** verdict in the banner (`94.6% used`, 22 pt), a
  nine-cell stacked *where the steel goes* bar (largest remainder, ≥ 1 cell for
  any segment that exists) with its legend, an in-cell bar beside every
  percentage (`███████████████████░ 96.8%`), section titles as brand tiles and
  column headers as ink bands across all four sheets. No chart parts: fills and
  block characters cannot be dropped by Excel, LibreOffice or a phone viewer.
  Still **26 rows** on the Summary.
- **Verified:** PHP **274 tests / 1 965 assertions / 0 failures** (wasm 8.4.1),
  `pytest` 111 passed / 3 skipped, `tsc --noEmit`, `npm run build`,
  `check_frontend.py` (0 problems), `check_docs.py` (0 problems); the real export
  (74 875 bytes for the 12 m fixture) opened in openpyxl — four sheets, 26 rows,
  the nine strip cells the four colours.

### 2026-12-29 — agent — Recent jobs: one list, because a plan belongs to a schedule

- **The first question the new flow produced was a defect report.** *"What is the
  difference between past schedules and plans?"* — a fair question, and the
  answer (a schedule is the input, a plan is the output, one belongs to the
  other) is exactly the distinction the product should hold, not the operator.
  Two lists of the same jobs read as two sets of jobs.
- **Fixed:** `RecentJobs` in `Workspace.tsx` — one row per schedule: the file, the
  sheet, pieces and metres, when it arrived, `imported N times`, and the outcome
  (*23 bars · 94.6 %* or *no plan yet → plan this*). Opening a planned row opens
  its plan; opening an unplanned row re-reads the schedule into the check, ready
  to plan. A plan whose schedule has been cleaned out of the workspace stays as
  its own row, because hiding it would lose work that was actually done.
- **Removed:** the `Past schedules` list from `Schedules.tsx` (and its `open()`
  machinery, `uploads` prop and error banner — opening now belongs to the flow,
  where the list is), and the `PastPlans` component. ADR-0027 updated with the
  reasoning.
- **Verified:** `tsc --noEmit`, `npm run build`, `check_frontend.py` (0 problems),
  `check_docs.py` (0 problems).

### 2026-12-28 — agent — the sheet's own arithmetic, a misspelt heading, and one screen instead of five

- **`totals`: the sheet's own arithmetic is now a checksum** ([ADR-0025](ADR/0025-the-sheets-own-total-is-a-checksum.md)).
  `reconcile_totals` compares every summarised figure with what the import counted
  — counts (±0.5 % or ±0.51), metres and millimetres — and reports `agree` /
  `disagree` / `unchecked` per figure with the row it was printed on. Weights,
  prices and areas are never accused; a de-duplicated import suppresses the check
  with a note; `null` ("nothing checkable") is kept distinct from `false`. The
  warning is a `warn`, not a question, so a plan is still built and every export
  says what it covers (`coverage.totals_agree`, `PlanText::coverageNote`).
  **The customer workbook reconciles exactly**: Ø12 76 + Ø16 28 = 104 pcs, 3
  figures checked, all agree. Fixed on the way: `_trailing_number` only accepted a
  bare number, so "76 pcs" read as "no subtotal here" and nothing was ever checked.
- **A misspelt heading is still a heading** ([ADR-0024](ADR/0024-a-misspelt-heading-is-still-a-heading.md)):
  a `fuzzy` tier below `contains` (`difflib`, whole cell / longest word / sorted
  letters, ≥ 0.86 and a 0.03 margin). `Quanity`, `Daimeter`, `Bar Da`, `Lenght`,
  `Cuting Length` are read; a near-tie leaves the column unmapped and asks;
  numbers never reach the typo test. The word travels the wire (a match word PHP
  does not know becomes `assumed`), and the note says "misspelt", not "guessed".
- **The app recognises its own plan** ([ADR-0026](ADR/0026-the-app-recognises-its-own-plan.md)):
  a workbook with two of `Summary`/`Cutting plan`/`Offcuts` (or two telltales) is
  `E1010` — "that is a cutting plan, upload the schedule" — and a wasted second
  read of every workbook was removed at the same time.
- **One job, one screen** ([ADR-0027](ADR/0027-one-job-one-screen.md)): five
  sidebar sections become one *Cutting plan* flow of four steps (Schedule · Check ·
  Plan · Download) with a progress line and one action per state. The two dead
  placeholder pages (`Optimisations.tsx`, `Plans.tsx`, whose buttons said
  "— in build") are **deleted**; history is closed `<details>`; the engine probe,
  DSN and limits move to *System status* off the job path; the old
  `/app/uploads` and `/app/plans` links open the flow.
- **Research written down**: `docs/RESEARCH-spreadsheet-import.md` — hedgehog,
  tidysheet, fuzzytable, messytables, tabularix/xlclean, SpreadsheetLLM, the
  Quantiphi representation study, the cell-role paper; what was adopted (totals
  verification, the fix-report habit, region/role decomposition), what was
  refused (a model in the loop as the primary reader, any drop-in dependency), and
  the five primitives to build next.
- **Verified:** `pytest` **111 passed / 3 skipped** (26 subtests); PHP **271 tests /
  1 906 assertions / 0 failures** (wasm PHP 8.4.1); `tsc --noEmit`, `npm run
  build`, `check_frontend.py` (0 problems), `check_docs.py` (0 problems).
  Baseline unbroken: 8 rows / 104 pieces / 261 180 mm / 0 questions; messy
  workbook 4 rows / 104 pieces / 261 180 mm / 3 totals agree.

### 2026-12-29 — agent — the real messy workbook: a heading may put words in front of the name

- **The file arrived, and it was a different shape of the same mess.** The
  operator's `Axumatic-RebarCut-Messy-Import-Test.xlsx` (5 463 B, one sheet
  `Workshop Register`, committed as `tests/fixtures/bbs/messy-import-test.xlsx`)
  reads `Mark / Ref | Rebar Dia. | Cut Length / Required Length | Required Qty |
  UOM | Remarks`, then a second block headed `Bar mark | Bar dia | Length |
  Quantity | Unit | Site note`. Nothing was missing this time — the first block's
  headings were *worded* differently — and the automatic path still read **28
  pieces of 104** (Ø16 only, 89.7 %), the Ø12 block set aside as having no
  quantity column.
- **Cause, precisely:** `_match_columns()` knew `dia`, `length` and `qty` only as
  the *first* word of a heading, so `Rebar Dia.` and `Required Qty` matched
  nothing. The block was then `table_incomplete` — which is why the plan asked
  rather than lied; the question was the reader not recognising words an engineer
  writes every day.
- **Fix: a third match strength, `contains`** ([ADR-0023](ADR/0023-a-heading-may-put-words-in-front-of-the-name.md)).
  A heading's field name may appear with words in front of it — as whole words, at
  least three letters, never in a cell carrying digits, never in a glued band
  (`FOUNDATION WORKS` over `Bar Mark`), and only where the values below do not
  contradict it. `exact`/`prefix`/`contains` are all *stated*; the values only
  have to not argue.
- **Two smaller defects the same file exposed.** The title line "ALL REINFORCEMENT
  QUANTITIES ARE PER ONE FOOTING" fitted the values below it and stole the table
  from the real heading two rows down, which it then swallowed as data — a
  candidate that names no required column now has to beat what sits within four
  rows of it. And the legend line "Subtotal and grand-total lines are included."
  was listed as the sheet's *arithmetic* because it begins with the word
  "Subtotal"; a label ends with a number or a unit, a clause has a verb in it.
- **Result on the real file:** 4 rows / **104 pieces / 261 180 mm / 0 questions /
  0 blocks unread**; Ø12 76 (185.8 m), Ø16 28 (75.38 m); three units in one column
  (`2.35 m`, `2,950 mm`, `243.5 cm`) and counts written with their unit
  (`12 pcs`, `16 No.`); subtotals 15/16, grand total 18 skipped as arithmetic,
  rows 20–24 as notes. Through PHP: `needs_attention: 0`, *"2 tables found"*,
  *"3 summary rows skipped"*, *"5 note lines skipped … and 1 more"*, and
  *"Columns understood from their headings: "Required Qty" → quantity"*. The plan
  is **23 bars, Ø12 16 / Ø16 7, 94.63 %, every group `PROVEN_OPTIMAL`** — the
  operator's own take-off.
- **Verified:** **102 Python tests / 3 skipped** (10 new: `RealMessyWorkbookTests`
  — the numbers, the three units, the headings, the skipped rows, the plan — and
  `HeadingWordingTests`, pinning the allowance in both directions), **262 PHP tests / 1 856 assertions / 0 failures**
  (4 new: `contains` surviving the pass-through, the wording for a qualified
  heading, and the recorded payload through `RowValidator`), `check_docs.py` 0.
  The footing baseline is unchanged (8 rows / 104 pieces / 261 180 mm /
  0 questions), as is the reconstructed comparison workbook.
- **Also fixed while in here:** the plan idempotency key (`SchedulesApi::requestKey()`)
  did not include `dedupe` or `incomplete`, so two requests that differed only in
  an *answer* shared a cache key — the second would have been handed the first
  plan with `reused: true`. Both now travel in the canonical request, pinned by a
  `SchedulesApiTest` case.
- **Not claimed:** this is one file. The class of mess it proves is *heading
  wording* and *mixed units and text counts*; abbreviation-only headings (`Qnt`),
  a values-only sheet whose diameter alternative names the quantity column, and
  anything needing `mapping_override` still end in a question (TASKS P4), which is
  the outcome the reader may leave on the table — a question is recoverable, a
  silent partial plan is not.

### 2026-12-29 — agent — a plan says what it covers: the 104-piece vs 28-piece report

- **The report:** the same workbook, mapped by hand, gave **104 pieces → 23 bars
  (Ø12 16, Ø16 7) · 94.6 %**; the automatic import gave **28 pieces → 7 bars
  (Ø16 only) · 89.7 %**, and both said **"Proven optimal"**. The Ø12 block — two
  rows, 76 pieces, 185.8 m — was absent from the automatic plan and nothing on the
  plan said so.
- **Reproduced, then fixed on the current build.** The workbook's shape is
  rebuilt in `tests/test_bbs.py::ReportedWorkbookTests` (title, two blocks, the
  second with its quantity heading lost, two subtotals, the legend lines). The
  automatic path now reads **4 rows / 104 pieces / 261 180 mm, 0 questions,
  0 blocks unread**, and running the real optimiser over those rows gives
  **23 bars, Ø12 16 / Ø16 7, 94.63 %** — the manual plan, to the bar. The Ø12
  block is recovered by the borrowed heading of ADR-0021 (the `Qty` heading four
  rows above, same column, values agree), not by a guess.
- **A block that cannot be read is now a question, not a warning.** Before, it
  produced a `warn`, the plan was built from the rest and still said "optimal".
  Now `table_incomplete` arrives with a question and one answer — *"Plan the rest
  of the schedule without it?"* (`include_rest`) — and `E2009` refuses the plan
  until it is answered. The answer travels in `answers.incomplete`; nothing is
  ever read from the block. `stats.blocks_unread` counts them.
- **The plan records what it covers, and says it everywhere.** `coverage`
  (rows, flagged rows, tables, pieces, `blocks_unread`) is stored with the plan
  and returned by the API; the screen shows *"Proven optimal for the pieces read"*
  and a banner; `PlanText::coverageNote()` writes the same sentence into the PDF,
  the Excel workbook and the CSV. `optimality` stays `PROVEN_OPTIMAL`, because it
  is proven — for the pieces that are in the plan.
- **A stated heading is judged on its own column.** `judge_columns()` compared a
  named column's values with the next 12 rows of the sheet, so a second block
  below could turn a good `Length` column "medium" and raise a question about it.
  It now judges the values inside the table.
- **Verified:** **92 Python tests** (2 new: the reported workbook, and its plan),
  **257 PHP tests / 1 827 assertions / 0 failures** (5 new: the answering
  question, the `--incomplete` flag, the E2009 refusal and the stored coverage,
  the coverage sentence in `PlanText` and in the CSV), `tsc --noEmit` clean,
  `npm run build` clean, `check_frontend.py` 0, `check_docs.py` 0. The footing
  baseline is unchanged (8 rows / 104 pieces / 261 180 mm / 0 questions).

### 2026-12-28 — agent — the messy workbook: notes are not bars, headings are complete, one file is one row

- **Reproduced the screenshot from a rebuilt workbook** (`Workshop Register`:
  title, two blocks with a repeated short header, `SUB TOTAL` ×2, `GRAND TOTAL`,
  three numbered legend lines, a prose line about totals, `"2 435"`). It read four
  bars and 56 pieces, but the preview it produced was the one in the screenshot —
  the legend lines became bars matching `1) 2) 3)`, the diameter column was asked
  about in a sentence that began *"Diameter is not a number ("Lengths are not all
  in the same unit."…"*, and the file appeared three times in history.
- **A line that is a sentence is not a bar.** `_prose()` (≥ 4 words, ≥ 15 chars,
  no measurement at the end) and `_note_row()` (no number anywhere in the row, at
  least one sentence) recognise a legend printed inside or under a block. Those
  lines are listed as `skipped` with `reason: "note"` — in the block's span and in
  the gap between blocks (`_gap_notes`), so the same legend is counted in every
  layout — and become the `note_rows_skipped` info note, never a row, never a
  question. `summary_rows_skipped` keeps the totals: `stats.rows` is `len(rows)`,
  so a file with one subtotal is no longer *"4 summary rows skipped"*.
- **A heading missing from a repeated block is completed from the block above.**
  `borrow_headings()` matches the column, requires the earlier block's heading,
  ≥ 2 headings that line up and evidence ≥ 1.3 from the values below, then records
  the heading as `match: "assumed"` with `borrowed_from_row`, and says so once
  (`columns_borrowed`, e.g. *“Qty” completed from the block above (heading row 4)*).
  A borrowed column is not also reported as *"read from the values"*.
- **The preview stopped contradicting itself.** `heading_at()` gives a question the
  heading from any block on the sheet (`Qty`, not `column D`); `heading_known` says
  whether the heading names the field, so the sentence is *"the heading “Bar dia”
  says this is the diameter, and its values do not all agree with it"* when that is
  true and *"is not a name the reader knew, so the column was read from its values"*
  when it is not. A field with an open question is no longer also described as
  read (`columns_interpreted`), and `incomplete` tables say what they **do** have
  (*"it has diameter"*). A totals row can no longer be half of the next table's
  heading — *"SUB TOTAL 28"* above a block was inventing a column headed `28`.
- **A column question is answerable.** `PythonBbsReader` now keeps the `header` and
  `chosen` flag of each option, so the choices read *“X” · 16, 12* and *“Y” ·
  16, 12* instead of *column E* and *column F*, and the sentence names both:
  *"The column is not picked for you: “X” or “Y” (16, 12) would do."*
- **One file is one row in history.** `GET /api/uploads` groups uploads by SHA-256:
  `copies: 3`, `copy_ids: [...]`, `bars_needed` found across the copies, and the
  screen says *"the same file was imported 3 times"*. Re-importing while fixing a
  preview no longer fills the sidebar with the same name.
- **Verified:** **90 Python tests** (6 new: the self-describing workbook, prose vs
  measurement, a heading the values contradict, notes in three layouts, a totals
  row that is not a heading, two columns that would both do), **253 PHP tests /
  1 800 assertions / 0 failures** (7 new: truthful column sentences, the two new
  notes, options that carry their heading, the folded history), `tsc --noEmit`
  clean, `npm run build` clean, `check_frontend.py` 0, `check_docs.py` 0, and the
  baseline footing schedule unchanged (8 rows / 104 pieces / 261 180 mm / 0
  questions).

### 2026-12-28 — agent — nothing uncertain reaches a plan: confidence, questions, whole workbooks

- **The standing rule, now enforced in code:** *never allow uncertain engineering
  data to enter an optimisation silently.* Four requirements, one mechanism each
  ([ADR-0020](ADR/0020-confidence-questions-and-what-may-not-reach-a-plan.md)):
  1. **Uncertain → ask.** `judge_columns()` scores every required column from four
     independent signals — heading, values, neighbouring headings, table
     structure — and returns `confidence: high | medium | low`. Only `high` is
     silent; anything else becomes a `column_uncertain` / `column_conflict`
     question with a plain-English question, the columns that would also do (with
     their headings and sample values) and the fields it could have been.
     A contested field (two columns, or one column serving two fields, within
     0.25) is never resolved by taking the higher score.
  2. **Missing values → out of the plan.** A row without a diameter, a cutting
     length or a quantity keeps its `problems[]`, stays visible in the preview,
     and is excluded from `importableRows()` — the only rows the job builder
     reads. The count is explicit (`excluded_rows`, `pieces_flagged`), so no
     total quietly includes steel that will not be cut.
  3. **Conflicts → never one reading.** The question lists every candidate with
     the numbers that made it one; the operator picks, or maps by hand.
  4. **Every worksheet → read.** `parse_file()` scans the whole workbook, resolves
     columns per table (a different layout is a different table), tags each table
     with its sheet, and summarises every worksheet in `sheet.sheets[]`
     (`tables`, `tables_read`, `rows`, `selected`). Bars repeated across sheets
     are asked about (`duplicate_across_sheets`, `drop` | `keep`).
- **The plan cannot be built over a question.** `OptimisationService::plan()`
  refuses with **`E2009` (422)** for *any* open question, and the message is the
  question itself (*"Which column holds the bar diameter?"*), not a generic
  sentence. Answers are echoed in `answers` — the confirmed mapping, the unit, the
  repeats decision — and the plan request carries them, so a question is answered
  once. The preview withholds "Confirm and optimise" until `open_question` is
  null; a `warn` (a block that could not be read, rows kept out) does not block,
  because the rest of the file is still plannable.
- **Five adversarial workbooks, built in the tests**
  (`tests/test_bbs.py::AdversarialWorkbookTests`), each asserting the same two
  invariants — no uncertain column without a question, and no total that counts a
  flagged row: (a) the professional footing schedule (8 rows / 104 pieces /
  261 180 mm, 0 questions, all `high`); (b) a contractor's file with a shouted
  title, a units banner, `NOS`, `3.20 m` and a total line (3 rows / 18 pieces, 0
  questions); (c) three worksheets, two layouts and a notes sheet (2 sheets read,
  3 rows, 14 pieces, the notes sheet listed with `tables_read: 0`); (d) missing
  *and* conflicting values (3 rows excluded and named, 1 row planned, the
  unlabelled column asked about with its candidates); (e) merged cells, a formula
  with no cached value, a `SUB TOTAL` and blank rows (the formula row flagged, not
  guessed; the subtotal skipped; 2 rows / 10 pieces). Plus the round trip: an
  answered question disappears, the column becomes `confirmed`/`high`, and the
  answer is in `answers`.
- **Answering is one request, and it stays answered.** The preview sends every
  earlier answer back with each new one (the API re-reads the file from scratch),
  so answering a repeats question cannot re-open a column question.
- Verified: **247 PHP tests / 1 763 assertions / 0 failures** (wasm 8.4.1),
  **87 Python tests** (6 new workbook cases), `tsc --noEmit` clean,
  `check_frontend.py` 0, `check_docs.py` 0.
- Not verified: how the new question cards and confidence chips look in a browser
  (no browser here — the file is type-checked and linted, not seen), and whether
  the thresholds hold on the next five schedules.
- Open, deliberately: cross-field exclusivity is still weak — a column of
  `150/200/250` reads as both a spacing and a count, and a values-only sheet
  offers the quantity column as the diameter's alternative. Both are now
  *questions* rather than silent readings, which is the requirement; a better
  exclusivity rule would remove noise, not risk.

### 2026-12-28 — agent — the owner's verdict: the reader now reads the values, not only the headings

- **The report:** the workbook came back from the engineer who owns it with a
  written verdict — the import was "partially correct". Two tables on one sheet;
  the first table's `Ø12` rows lost their diameter and their quantity;
  `SUB TOTAL` was reported as an error row; 28 pieces / 75.38 m against the
  sheet's 104 pieces / 261.18 m.
- **Reproduced first, exactly** (`/tmp/reported.xlsx`): tables at rows 3 and 8,
  the first table's rows read `length 2350/2950` with `diameter None`,
  `quantity None`, `problems ['empty','empty']`, `SUB TOTAL` flagged with three
  empty fields, totals 28 pieces / 75 380 mm. Every claim in the verdict is true.
- **Cause:** `_match_columns()` matches **headings against a dictionary**. `Item`
  is in the dictionary (member ref) and `Remarks` is in it (notes), so the two
  columns that held `Ø12` and `64` were claimed by the wrong fields and never
  looked at again. No alias list fixes that class of bug.
- **Fix, general by construction** ([ADR-0019](ADR/0019-read-the-values-when-the-heading-is-not-a-heading.md)):
  - `_diameter_evidence`, `_length_evidence`, `_quantity_evidence` score a
    *column of cells*; `infer_columns()` fills a missing required field (or takes
    the column from an optional field with no evidence of its own) when the score
    clears a per-field threshold over at least two values, and drops a required
    heading its own values contradict.
  - Evidence rejects what is not a bar field: a constant column (a 150 spacing),
    a grade (`B500BWR` — `to_quantity` would have said 500), a total length
    (`37 600`), a column of quantities offered as a length.
  - Inference may complete a heading but never invent a table: a row needs one
    required field recognised by a heading, or a title row above the schedule
    would become one (it did, on the first attempt — caught by
    `test_inspect_proposes_the_header_row`).
  - Every table is judged on its own headings; an incomplete block is named
    (`tables_incomplete`) and skipped. Tables **side by side** are split into
    `segment`s and each row is given to the block it carries values for.
  - `SUB TOTAL`, `Sub-Total`, `S/Total`, `TOTAL:`, `GRAND TOTAL`, `Σ`, `Summary`
    are skipped **and listed** (`skipped`, with the label, the sheet row and the
    value), not counted as errors. Attention items carry `severity`
    (`info` = how the file was read, `action` = a human must decide) and
    `stats.questions` counts only the second kind.
- **Result on the verdict workbook:** 4 rows, **104 pieces, 261 180 mm**, Ø12
  76 pcs / 185.80 m, Ø16 28 pcs / 75.38 m, **0 questions**, 2 summary rows listed
  as skipped — and the same numbers come out of `RowValidator` in wasm PHP, with
  notes that say *"the diameter came from the column headed “Item”, because its
  values are bar diameters"*.
- **Not regressed:** your own footing schedule still reads 8 rows / 104 pieces /
  261 180 mm with every column `exact` and 0 questions.
- Verified: **247 PHP tests / 1 763 assertions / 0 failures** (wasm 8.4.1),
  **87 Python tests** (56 in `test_bbs.py`; new `ValueReadingTests` covers the
  verdict, the spellings `Ø12`/`D12`/`12 mm`/`D-12`/`T16`, `64 pcs`/`12 No.`/
  `12 each`, seven subtotal spellings, side-by-side tables, an incomplete table,
  a caption inside a table, and the evidence thresholds in both directions);
  `check_frontend.py` 0 problems; `tsc --noEmit` clean; `check_docs.py` 0.
- Not verified: how the new preview blocks look in a browser (no browser here),
  and whether the evidence thresholds hold on the next five schedules — which is
  what P0-07 is for.

### 2026-12-28 — agent — the reader was dead on the command line, and every upload said `E1003`

- **The report:** your screenshot — *"This file could not be opened as a
  spreadsheet. The schedule reader did not return usable JSON. E1003"* — on an
  ordinary upload. Not your file: **any** file, on `main` as merged.
- **Cause, mine:** when I rewrote the end of `optimizer/bbs.py` last session
  (auto sheet, inferred unit) I replaced everything from `args = parser.parse_args`
  to the end of the file — which included
  `if __name__ == "__main__": sys.exit(main())`. `python -m optimizer.bbs` then
  imported the module, ran nothing, printed nothing and **exited 0**. PHP took
  that as "not usable JSON" → `E1003` before it ever looked at the workbook.
- **Why the suite stayed green:** every CLI test called `bbs.main([...])` *inside
  the test process*, so the entry point was never the thing under test. A second
  symptom was visible and I misread it: a `--out /tmp/parse.json` run left no
  file behind, and I put it down to a quirk instead of asking why.
- **Fixed:** the guard is back, and `emit()` now writes **UTF-8 bytes** to stdout
  (`sys.stdout.buffer.write`). That is the second half of the same class of bug:
  a piped stdout on Windows is cp1252, where `Ø` is a lone `0xD8` and
  `json_decode()` refuses the whole payload — the reader would have died on the
  first schedule containing `Ø` even with the guard in place. Proven by running
  the reader under `PYTHONIOENCODING=cp1252` with a workbook full of `Ø`.
- **The gap is closed with tests that cross the boundary** — six new ones in
  `tests/test_bbs.py::ChildProcessTests`, which start
  `python -m optimizer.bbs` as a real child (`subprocess.run`, `cwd` = repo,
  `text=True`) and assert: JSON on stdout for `inspect` and for `parse` with no
  `--sheet`; a refusal as JSON with exit 2; every flag PHP sends accepted; UTF-8
  under a cp1252 console; a `--out` file that parses. Removing the guard makes
  all five fail — checked, not assumed.
- **PHP says it plainly now:** a zero-byte, zero-exit run reports *"The schedule
  reader printed nothing. Check that `python -m optimizer.bbs` runs from the
  application folder."* instead of "did not return usable JSON", plus a test for
  it. That sentence is what would have pointed at the cause in one minute.
- Verified: **238 PHP tests / 1 677 assertions / 0 failures** (wasm 8.4.1),
  **64 Python tests**, and the reader exercised as PHP starts it
  (`inspect`, `parse`, all flags, cp1252 console, file output).
- Not verified: the real `proc_open` path on your PC (`tools/pipeline.php`) —
  that is still the one check this sandbox cannot make; `python -m optimizer.bbs
  parse --file tests/fixtures/bbs/footing-schedule.xlsx --out -` printing JSON is
  the two-second local equivalent, and it is now covered by a test.

### 2026-12-28 — agent — automatic import: the reader does the work, the preview asks the question

- Did: **the import redesign the customer asked for** — *"Automatic Excel Import
  first. Manual Mapping only when necessary."* ([ADR-0018](ADR/0018-automatic-import-first.md)).
  `POST /api/uploads` now reads the workbook with **no sheet index, no mapping and
  no unit**; the reader picks the worksheet with the most schedule on it, reads
  **every table** on it, and normalises units **per column and per cell**
  (`120 cm`, `2.45 m`, `2450` in one column all become millimetres).
- Reader (`optimizer/bbs.py`): headings are matched by name **and checked against
  the values below them**, so "Size / Len / Count" is understood while a title row
  never becomes a header; a two-row merged heading ("Bar | Cutting" over
  "Mark | Dia | Length") is read without forward-filling the parent into a column
  nobody wrote; a single text cell above a table ("FOOTING F2") names its members;
  a subtotal is skipped instead of ending the table; repeated rows are **reported,
  never removed**; and bare numbers under 1 000 come back as *ambiguous* rather
  than guessed.
- API: the preview carries `columns` (per field: header, `exact`/`prefix`,
  unit), `fields` (Confirmed / Understood / Check units / Not in the file),
  `units` (source `header|cell|magnitude|answer|default`, samples with the three
  readings), `duplicates`, `tables` and `notes`. `summary.open_question` is the
  one question that blocks: *"Which unit is 2.45 in?"* with `2.45 m = 2 450 mm`
  beside it. Without an answer the plan is refused with **`E2009`** and the
  engine is never started. `E2002` now returns the columns it *did* find.
- Screen: `SchedulePreview.tsx` rewritten — a banner ("Import preview — everything
  was read" / "…1 item needs attention"), the unit question with the three
  readings, per-field chips, duplicate lines listed behind a summary, and the
  eight dropdowns moved into a closed **"Advanced: manual column mapping"**
  `<details>` that opens itself only for `E2002`. `RunForm` now sends the unit the
  preview showed, so the plan cannot disagree with the screen.
- Verified: **237 PHP tests / 1 668 assertions / 0 failures** (wasm 8.4.1), **58
  Python tests** (15 new: per-value units, ambiguity + answer, duplicates, two
  tables, subtotal, merged heading, sheet auto-pick, unusual headings, never
  inventing a column, and a row that differs only in a column we do not read
  *not* being called a duplicate), `tsc --noEmit`, `npm run build`, `check_frontend.py`,
  `check_docs.py`. The real workbook still reads as 8 rows / 104 pieces / 261 180 mm
  with no questions.
- Also: the duplicate rule was corrected during this session — the first version
  keyed on the mapped fields only and flagged the customer's own F2 lines (four
  footings layers that differ in an unread "Mat" column). It now requires every
  cell to match, and **your file imports with no questions and no notes at all**.
- Not verified: the screen in a real browser (no browser here; the component was
  rendered once with `renderToStaticMarkup` to read its copy end to end); `proc_open` and
  therefore the PHP → Python path end to end on this machine (`tools/pipeline.php`
  on your PC); the reader on a workbook with two schedules **on different sheets**
  and nothing else — my multi-sheet fixtures are synthetic.
- Next: run one real workbook through the new preview on your PC, and send the
  workbook + a note on what it asked. P0-07 (3–5 more anonymised schedules) is
  still the gate on calling the detection "≥ 95 % on real files".

### 2026-12-29 — agent — an external audit answered, and the three defects it exposed

- Did: **answered an external audit** of the Ø16 plan in
  `docs/AUDIT-2026-12-29-cutting-plan.md` — confirmed what it got right (7 bars is
  the minimum; the balance balances), corrected the one number it got wrong (the
  40 mm is 20 mm end trim + 4 × 5 mm kerf, not "10 mm per piece"), and accepted
  four items into the backlog (P2-13 tie-break, P4-09 offcut classes, P4-10 kerf
  models, P4-11 plan comparison; multiple stock lengths remain V1-03).
- Fixed the defects the audit's own PDF exposed: the `BARS BY DIAMETER` table had
  six columns of values and five headings (**Grade** header missing); a missing
  grade was named in the PDF but **blank** in the workbook, the CSV and the screen
  (now one wording, `App\Job\PlanText`, plus a warning sentence on page 1, in
  the Summary and as a banner — [ADR-0017](ADR/0017-a-plan-names-what-the-schedule-did-not.md));
  the PDF `/Title` read *"... RebarCut Š cutting plan"* because WinAnsi bytes were
  read as PDFDocEncoding (metadata is now UTF-16BE); the offcut register had no
  headings and a bare `2.56` (now `Length / Qty / Total / Class`, `2.56 m`).
- Added **`tools/plan_alternatives.py`** — every minimum-bar plan for a group,
  OR-Tools-free: Ø16 has 13 feasible patterns, 7 bars, **10** minimum-bar plans,
  exactly **3** of them two-pattern, and ours is the one with 0 scrap and the
  largest smallest offcut (1 020 mm). That is the audit's "show what alternatives
  exist" feature, as evidence first.
- Also repaired `Text::cut()` without mbstring (it returned `''` instead of `'Ø'`
  for `cut('Ø12', 1)` — a byte-trimming bug this sandbox's PHP triggered).
- Verified: **225 PHP tests / 1 572 assertions / 0 failures**, **44 Python tests**
  (9 new for the enumeration), `tsc --noEmit`, `npm run build`,
  `check_frontend.py`, `check_docs.py` (37 files). PDF now 3 pages / 34 792 B
  (12 m), 4 / 51 307 (6 m), 73 / 2 113 901 (2 000 bars), and 3 / 35 141 with
  `--no-grade`. The graded workbook still hashes to `a7071af0…` — no plan changed.
- Not verified: the plan screen's banner in a real browser (no browser here); the
  audit's offcut-value argument in economic terms, which needs the customer's
  rack policy.
- Next: decide P2-13 (tie-break) vs P3-09 (plans into MariaDB), and print the
  `--no-grade` PDF on your PC to confirm the warning reads the way you want.

### 2026-12-28 — agent — the printed plan: a PDF the app writes itself

- Did: **the layout decisions** the report had been waiting on since ADR-0012 —
  compact report, 5 mm kerf, 20 mm trim, millimetres on the page, kilograms as a
  line of small print, one deliverable per file, offcut threshold per plan
  ([ADR-0015](ADR/0015-the-printed-plan.md), answers Q1–Q4 in §8). **A PDF
  writer** — Composer cannot reach packagist from here, so Dompdf/TCPDF/mPDF are
  not options we can verify; `app/Pdf/PdfDocument.php` writes PDF 1.4 directly
  (A4, Helvetica ×2 with a real width table, hand-rolled WinAnsi because this PHP
  has no `mbstring`, uncompressed streams, byte-accurate xref, `/CreationDate`
  from the plan's `created_at`), `PdfPage` lays out from the top, and
  `CuttingPlanPdf::build($plan)` renders ADR-0015: page 1 the answer + four
  figures + bars by diameter + colour key + Balance/Rules/Verified; then one
  continuous numbered bar list, 25 pt per bar, numbers beside a drawn strip that
  is never split across a page, diameter bands with per-group totals; then the
  offcuts grouped by diameter. **Route** `GET /api/optimisations/{id}/export.pdf`
  behind `guardDownload` and a **PDF button** on the plan screen. `tools/export_pdf.php`
  for a file from the fixtures, `tools/pdf_check.py` to re-read it with pypdf.
- Verified: 12 m plan → **3 pages, 34 792 B**, 6 m → 4 pages, 51 307 B, 2 000 bars →
  **73 pages, 2 113 901 B in 1.6 s** (php-wasm; memory reporting is stubbed in that
  runtime, so no memory figure is claimed). pypdf: A4 media box, extractable text
  with `Ø12` intact, 248 filled rectangles, `Page 1 of 3`; pages rendered to
  `docs/images/pdf-summary.png` and `pdf-cutting-plan.png` and inspected. PHP
  **215 tests / 1 447 assertions / 0 failures** (15 new: 9 container, 6 report);
  front-end build and `tsc --noEmit` clean; `check_docs.py` 35 files / 0 problems.
- Not verified: how the PDF behaves in a real *print* dialogue (margins, scaling),
  a native-PHP timing, and Dompdf — deliberately not used (ADR-0016).
- Next: the user prints one plan from `/app/plans`; then P3-09 (plans into the
  MariaDB tables) or P0-07 (more real schedules).

### 2026-12-28 — Windows setup and runtime verification

- On the previous checkout (`3e3cc3b`), `scripts\doctor.ps1` passed after fixing
  Composer version detection when its batch launcher writes version text to stderr.
- `scripts\setup.ps1` reached Environment ready, but Composer downloads and pip's
  optional self-upgrade timed out. Existing OR-Tools/openpyxl packages remained usable.
- `scripts\test.ps1` passed: 187 PHP tests, 31 Python tests, 120 exact-MIP trials,
  frontend checks/build, engine probe, pipeline, migrations and docs. `/` and
  `/api/health` returned HTTP 200; MariaDB 10.4.28 and Python/OR-Tools were healthy.
- `php tools\export.php --out plan.xlsx` generated a workbook verified by
  `tools\export_check.py` with openpyxl. Visual inspection in Excel was interrupted.
- One real BBS fixture is available; P0-07 remains blocked pending more examples.

### 2026-12-28 — agent — the reader measured at the size a building actually is
- Did: **a schedule generator** — `tools/gen_schedule.py` writes 500–10 000 rows in
  the customer's exact layout (titles, header on row 3, `Dia (mm)` /
  `No. of Bars` / `Cutting Length (mm)`, `TOTAL` footer), 28 fixed cut lengths,
  three diameters, four bars per footing, deterministic from `--seed 7`.
  **A reader benchmark** — `tools/benchmark_parse.py` measures both numbers that
  matter: the wall clock of a real child process (what a request pays, and what
  the 60 s deadline bounds) and `parse_file` warm (the importer's own cost),
  csv and xlsx, 500/2 000/5 000/10 000 rows, written to
  `docs/benchmarks/parse-cost.json`. **Scale tests** — `ScaleTests` in
  `tests/test_bbs.py`: 2 000 rows parse completely with the footer excluded, the
  workbook and the CSV agree row for row, the 20 000-row cap is enforced, and the
  generator refuses a half footing.
- Verified: Python **35 tests / 0 failures** (ORTools 9.15.6755); a 2 000-row
  XLSX read in **437 ms** as a child process, median of five runs (169 ms of it
  the importer itself), CSV 118 ms; 10 000 rows 1 001 ms — linear, ~0.08 ms/row
  for XLSX; `source_row` 1-based and equal to the Excel row number at 2 000 rows.
  Findings, the spread between runs and the budget argument in `BENCHMARKS.md` §7.
- Not verified: the PHP side of the same read (`BbsReader` → `proc_open` to this
  CLI) and a cold page cache on the cPanel account, which can multiply these
  numbers; `tools/hosting_check.php?bench=1` is still the answer for that.
- Next: P1-13 (a corpus of files that actually broke the importer) or the MariaDB
  decision — the schema exists and is never queried.

### 2026-12-28 — agent — engine failures, repeated clicks, patterns, reproducible exports
- Did: **codes.** `ProcessException` now carries a catalogue code (E3005) and
  `ApiResponse` catches it before the storage catch-all — a missing interpreter
  used to arrive at the browser as E4001 "disk full". `OptimisationService::solve()`
  decodes the payload before judging the exit code, so the engine's own sentence
  survives: exit 2 → E3001, exit 4 / 137 → E3005 with the exit code, our deadline
  → E3003, unreadable or capped stdout → E3004. **Clicks.** `FileStore::acquireLock()`
  (atomic `O_EXCL` lock file, stale after 120 s, released in a `finally`) answers a
  second concurrent solve with 429 / E3002 + `retry_after_s`; `findPlanByRequest()`
  returns the plan already stored for the same canonical request within 10 minutes
  (`reused: true`) instead of solving again. **Patterns.** A fourth sheet, one row
  per distinct cut list with its multiplicity. **Reproducible exports.** `Xlsx::createdAt()`
  stamps the package with the plan's `created_at`, so two exports of one plan are
  byte-identical.
- Verified: PHP **200 tests / 1 368 assertions / 0 failures** (wasm 8.3.11), all
  75 PHP files parse; `export_check.py` clean at 12 m (25 summary rows, 23 bars,
  5 patterns) and 6 m (52 bars, 4 patterns); two PHP processes producing the same
  workbook gave the same sha256; `check_docs.py` clean.
- Not verified: the real `proc_open` boundary (wasm has none) — the exit paths are
  replayed from `optimizer/cli.py`'s actual codes, not observed; the lock across two
  real concurrent requests, which needs your PC.
- Next: P3-04 (PDF) or P1-12 (parse budget) — see `docs/TASKS.md`.

### 2026-12-28 — agent — 1-D bar drawings and a real Excel workbook
- Did: **drawings.** `resources/lib/layout.ts` turns a verified `pieces_mm`
  array into trim / piece / kerf / remainder segments with one colour per cut
  length (twelve-entry palette, mirrored in PHP); `BarLine.tsx` draws them as
  percentage-width DOM segments (exact to the pixel, tooltips, prints cleanly).
  The plan screen now shows a colour key, a stack of up to 16 bars per diameter
  and the same drawing beside every row of the cutting list. **Excel.** A
  dependency-free .xlsx writer: `Zip` (stored entries, `pack`/`crc32`),
  `Xlsx`/`Sheet` (inline strings, merges, fills, borders, column widths, frozen
  headers, print setup), `StyleBook` (de-duplicated fonts/fills/borders/number
  formats), `Palette`, and `CuttingPlanWorkbook` with three sheets — Summary,
  Cutting plan (one row per stock bar plus the bar painted in 48 cells), Offcuts.
  Route `GET /api/optimisations/{id}/export.xlsx`; `tools/export.php` renders it
  without a browser; `tools/export_check.py` opens it with openpyxl.
- Verified: PHP **181 tests / 1 031 assertions / 0 failures** (wasm 8.3.11), all
  76 PHP files parse; `tsc --noEmit` clean; `vite build` 219 kB JS (66 kB gzip) +
  34 kB CSS; `check_frontend`/`check_docs` clean. The exported workbook was
  opened by **openpyxl**: 3 sheets, 23 bars and 1 104 painted strip cells for
  12 m (52 bars / 2 496 cells at 6 m), `zipfile.testzip()` clean, and the summary
  reproduces 23 bars / 94.63 % / 284.3 kg. The drawing maths was executed in Node
  against all 23 recorded bars: no overflow, colours and order correct.
- Not verified: how the drawings look in a real browser; LibreOffice reading the
  workbook (openpyxl is the independent check); a Foreman's opinion, which is the
  only test that counts.
- Next: you open `/app/plans`, then the workbook, and say what is unreadable.

### 2026-12-28 — agent — the app now does the work: upload → optimise → plan
- Did: the HTTP path behind the screens. `app/Storage/FileStore.php` (one
  directory per schedule, one JSON file per plan, atomic writes, 32-hex ids,
  millisecond ordering), `app/Http/SchedulesApi.php` (upload, list, preview,
  optimise, plans, plan — projections never leak filesystem paths),
  `app/Http/{Request,RequestException,ApiResponse}.php` (JSON-only writes,
  256 KiB cap, same-origin check, storage errors → `E4001` + correlation id),
  five routes in `public/index.php`. Front end: `pages/{Schedules,Optimisations,
  Plans}.tsx` and `components/{UploadCard,SchedulePreview,MappingForm,RunForm,
  PlanView}.tsx`, `api/client.ts` (typed, `ApiError`), `lib/format.ts`; the
  `InBuildView` placeholders are gone. `app/Job/PlanCsv.php` +
  `GET /api/optimisations/{id}/export.csv` and a print stylesheet give the
  cutting list a way out of the browser.
- Verified: PHP **166 tests / 693 assertions / 0 failures** (wasm 8.3.11), all
  66 PHP files parse; `tsc --noEmit` clean; `vite build` 215 kB JS (65 kB gzip)
  + 32 kB CSS; `check_frontend.py` 0 problems; `check_docs.py` 0 problems.
  Real answer unchanged: **104 pieces → 23 bars of 12 000 mm (Ø12: 16, Ø16: 7),
  94.63 % used, 10.90 m reusable, 2.94 m scrap, nominal 284.3 kg**.
- Not verified: real multipart upload and the real `proc_open` solve (sandbox has
  neither), Persian/other-language header synonyms beyond the fixtures, how any
  of it looks in a browser, XLSX/PDF exports (not built).
- Next: you import the workbook at `/app/uploads` and report; then XLSX/PDF
  exports and writing plans into the MariaDB result tables.

### 2026-12-28 — agent — Excel Bar Bending Schedule in, bar count out
- Did: read the user's real workbook (Google Drive `1JY7pu…`, 7 849 B) and used it
  as the reference format: title row 1, note row 2, header row 3
  (`Footing ID`, `Mat`, `Direction`, `Dia (mm)`, `Spacing (mm)`, `No. of Bars`,
  `Cutting Length (mm)`, …), `TOTAL` footer. Wrote `optimizer/bbs.py` — header
  detection, column synonyms, unit/`Ø`/thousands normalisation, per-cell
  problem codes, `inspect`/`parse` CLI. Recorded ADR-0009 (reader moves to
  Python; PHP still owns validation, grouping, error codes) and superseded
  ADR-0008. PHP: `app/Import/` (reader client, `RowValidator`, `ImportPreview`),
  `app/Job/` (`JobRequest`, `JobBuilder`, `ResultValidator`, `PlanSummary`,
  `PlanReport`, `OptimisationService`), `app/Process/ProcessRunner` interface,
  `app/Support/Text`. `tools/pipeline.php` runs the real chain from a file.
  Fixtures: `tests/fixtures/bbs/{footing-schedule.xlsx,parsed.json,job-12m.json,engine-12m.json}`.
- Verified: **answer for your file at 12 m stock = 23 bars (Ø12: 16, Ø16: 7),
  94.63 % used, PROVEN_OPTIMAL, 10.90 m reusable offcut, 2.94 m scrap**; 6 m → 52
  bars, 9 m → 36, 15 m → 19 (all proven optimal). Python 31 tests (18 new), PHP
  **139 tests / 552 assertions / 0 failures** in wasm PHP 8.3.11 (59 new),
  all 57 PHP files parse, `check_docs`/`check_frontend` clean.
- Not verified: the real `proc_open` run of reader + engine (`tools/pipeline.php`
  on your PC); legacy `.xls`; anything about appearance (no browser, UI work
  deferred by you).
  A readable worked example of the plan itself:
  [`examples/footing-schedule-cutting-plan-12m.md`](../examples/footing-schedule-cutting-plan-12m.md).
- Next: `P2-11` — HTTP endpoints + persistence on top of `OptimisationService`,
  then the upload/mapping screens.

### 2026-12-28 — agent — SaaS front end (product page + workspace)
- Did: `resources/` React 18 + TypeScript + Vite: design-token stylesheet
  (`styles/app.css`), product page (`pages/Landing.tsx` — hero with a cutting
  plan drawn from the benchmark instance, capabilities, measured benchmarks,
  plans, FAQ, honest "live vs in build" panel), workspace shell
  (`pages/Workspace.tsx` — sidebar, KPIs, live system status from
  `/api/health`, empty states that say what is missing), typed API client,
  history router, icon set. `package.json`, `vite.config.ts`, `tsconfig.json`
  (strict). `app/Http/Html.php` serves the bundle for `/`, `/app`,
  `/app/{section}` and shows an instruction page when the bundle is missing;
  `/api` now carries the endpoint index that used to live at `/`.
  `public/.htaccess` (rewrite + immutable asset caching). `setup.ps1` builds the
  bundle; `test.ps1` gained a `npm run build` suite; docs updated.
- Verified: `tsc --noEmit` clean; `tools/check_frontend.py` clean (and proven
  to fail on an injected typo); `vite build` produces 183 kB JS (58 kB gzip)
  + 24 kB CSS; PHP suite **80 tests / 271 assertions / 0 failures** in wasm PHP
  8.4.1; smoke test now also asserts `GET /` is an HTML document; all HTML
  delivery paths unit-tested (built / unbuilt / empty bundle / escaped reason).
- Not verified: how any of it *looks* — the sandbox has no browser. The user
  reviews `/` and `/app` and reports layout problems.
- Next: user reviews the UI; then BBS import (P1-03 … P1-09) so the empty states
  have data.

### 2026-12-28 — agent — process layer, health probe, schema, migration runner
- User reported a working local stack: PHP **8.2.4**, MariaDB **10.4.28**, venv
  `M:\Axumatic Rebarcut\.venv\Scripts\python.exe`, `/api/health` ok, root ok.
  Two consequences: 8.2 is now the code floor (no 8.3+/8.4-only features), and
  the health check must *execute* Python, not check for a file.
- Did: `app/Process/{PythonRunner,ProcessResult,ProcessException}.php`
  (argv-array `proc_open`, cwd = project root, wall-clock deadline →
  `proc_terminate`, non-blocking drain that always reads so a full pipe cannot
  deadlock, output cap that marks stdout truncated and refuses to `json_decode`
  it); `optimizer/health_probe.py`; `Health::parseProbe()`; `/api/health` now
  runs the probe (falls back to a file check only when `proc_open` is absent);
  `app/Support/{SqlSplitter,MigrationSet}.php`; twelve-table schema in
  `database/migrations/0001–0003`; `tools/migrate.php` (forward-only,
  per-statement errors, `--status`, checksum guard, stops the run on failure);
  `scripts/setup.ps1` reworked to run migrations and fail readably;
  `scripts/test.ps1` gained engine-probe and migration-status suites.
- Verified: PHP suite **75 tests / 255 assertions / 0 failures** in wasm PHP
  8.4.1; smoke PASS; Python **13 tests**; probe executed both ways (venv →
  `ok:true`, glop/scip/cbc; system python without OR-Tools → `ok:false`, exit 1);
  all 12 DDL statements parse as MySQL and FK types/nullability cross-check;
  `check_docs.py` 0 problems.
- Not verified here: `proc_open` spawn, PDO/MySQL, PowerShell, the DDL actually
  running on MariaDB 10.4.28.
- Next: user runs `setup.ps1` (now migrates), `test.ps1`, and pastes
  `/api/health`; then P1-03 upload endpoint.

### 2026-12-28 — agent — local-first environment + PHP core
- Did: `bootstrap/autoload.php`, `app/Support/{Env,Config,ErrorCatalog,Database}.php`,
  `app/Http/{Router,RouteMatch,Json,Health}.php`, `public/index.php`,
  `config/app.php`, `.env.example`, `composer.json`;
  `tests/php/{run.php,Assert.php,EnvTest,ConfigTest,ErrorCatalogTest,RouterTest,JsonTest,HealthTest,DatabaseTest}.php`;
  `scripts/{_common,doctor,setup,serve,test}.ps1`; `docs/LOCAL-SETUP.md`.
- Verified: PHP suite 42 tests / 150 assertions green in **wasm PHP 8.4.1**
  (json+ctype only). Four defects found and fixed: `getInt` truncating "1.5",
  DB error message leaking the user, `pythonExists` rejecting valid paths on the
  executable bit, and router preferring a placeholder over a literal route.
- Not verified (no Windows, no MySQL driver, no PowerShell): setup/serve/test
  scripts, database connectivity, Composer/npm.
- Next: user runs `scripts\doctor.ps1` → `setup.ps1` → `test.ps1`.
- Blocked: real BBS fixtures; report-format decisions.

### 2026-12-28 — agent — documentation system
- Did: `docs/README.md`, `SYSTEM-DESIGN.md`, `STRUCTURE.md`, `DATA-MODEL.md`,
  `API.md`, `TESTING.md`, `AGENTS.md`, `STATUS.md`, `TASKS.md`, ADRs 0001–0008,
  folder skeleton, `.editorconfig`, `pyproject.toml`, `tools/check_docs.py`.
- Note: 24 markdown files, 0 documentation problems.

### 2026-12-28 — agent — engine, benchmarks, proposal revision 2
- Did: solver, CLI, tests, benchmark + baseline + validator, hosting probe,
  proposal and benchmark docs. Commit `711bea9`.
- Result: 616/616 validation trials match exact MIP; 10k pieces in 2.85 s.
