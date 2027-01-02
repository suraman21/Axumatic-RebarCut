# Task backlog

The single source of work. Update the `Status` column; do not create parallel
lists. IDs never change (they are referenced in commits and `STATUS.md`).

**Statuses:** `todo` · `doing` · `done` · `blocked` · `dropped`
**Sizes:** S (≤ ½ day) · M (1–2 days) · L (3–5 days)

Before starting any task: it must have acceptance criteria you could hand to
someone else. If you cannot write that sentence, the task is too vague — split it.

---

## Epic P0 — Local environment (Windows PC)

Development and testing are local. No hosting is required until Phase 5.
These tasks belong to the user; the agent cannot touch their machine.

| ID | Task | Acceptance criteria | Size | Depends | Status |
|---|---|---|---|---|---|
| P0-01 | Clone the repo on Windows and run the doctor | `scripts\doctor.ps1` prints `All required tools found.` (exit 0) | S | — | **done** — Windows doctor passed after fixing Composer stderr version detection |
| P0-02 | Install dependencies | `scripts\setup.ps1` prints `Environment ready.`; `.env` contains the venv `PYTHON_BIN`; `ortools 9.15.6755` reported | S | P0-01 | **blocked** — setup reached Environment ready and OR-Tools is available, but Composer package downloads timed out; pip's optional pip self-upgrade also timed out |
| P0-03 | Run all test suites | `scripts\test.ps1` prints `All suites passed.` (php unit, smoke, python unittest, engine probe, migrations, validation, docs) | S | P0-02 | **done** — full Windows suite passed: 187 PHP tests, 31 Python tests, 120 exact-MIP trials, frontend, pipeline, migrations and docs |
| P0-04 | Confirm the app boots | `/` returns the setup-ok JSON; `/api/health` returns `"status":"ok"` with database and engine both ok | S | P0-02 | **done** — `/` and `/api/health` return HTTP 200; engine and MariaDB report ok |
| P0-05 | Report failures back | Every failure pasted with the exact command and full output; agent adds a regression test before fixing | S | P0-03 | todo |
| P0-06 | Confirm platform details | PHP version, MariaDB/MySQL version and whether XAMPP/standalone is used, recorded in `STATUS.md` §7 | S | P0-01 | **done** — PHP 8.2.4, MariaDB 10.4.28, root `M:\Axumatic Rebarcut` |
| P0-07 | Collect 3–5 real BBS files | Anonymised files in `tests/fixtures/` with a note on the format each represents | S | user | blocked — still the one input the agent cannot produce. Five representative *shapes* are now generated in `AdversarialWorkbookTests`, but a real contractor file is what would test the reader against the things nobody thought to generate |
| P0-08 | Capture report/format decisions | Answers to `STATUS.md` §8 questions 1–4 recorded as an ADR or settings | S | user | **done** — answered by the customer in the same message that asked for the PDF: one compact report (page per bar *and* page per pattern both refused — a continuous numbered bar list), kilograms as one small-print line plus a `kg` column, one deliverable per file (4-sheet workbook / 3-page PDF, never a file per diameter), offcut threshold per plan and operator-set (default 1 000 mm). Kerf 5 mm and end trim 20 mm become the plan defaults. Recorded in [ADR-0015](ADR/0015-the-printed-plan.md); `STATUS.md` §8 Q1–Q4 now point at it |

---

## Epic P1 — Spreadsheet ingestion (PHP + React)

| ID | Task | Acceptance criteria | Size | Depends | Status |
|---|---|---|---|---|---|
| P1-01 | PHP request layer | Request object, session + CSRF for state-changing calls, route wiring in `public/index.php`, 404/405 handled by the catalog | M | P0-05 | **done** — `app/Http/{Request,RequestException,ApiResponse}.php`: JSON-only writes, 256 KiB body cap, same-origin check (`E2008`), storage errors → `E4001` + correlation id. Bearer authentication is implemented; cookie-based session/CSRF flows are not used |
| P1-02 | Core migrations | `0001` users/uploads/sheets/mapping_versions/bbs_rows, `0002` optimisations/groups/patterns/bars/bar_pieces, `0003` locks/settings; `tools/migrate.php` applies them in order, records SHA-256 checksums in `schema_migrations`, refuses an edited applied file, `--status` changes nothing | M | P0-05 | **done** (code + tests; SQL not yet executed against MariaDB) |
| P1-03 | Upload endpoint | Rejects bad extension/MIME/oversize with correct codes (E1001–E1004); stores outside web root with sha256; returns upload id + sheet list | M | P1-02 | **done** — `POST /api/uploads` (`SchedulesApi::upload`), `app/Storage/FileStore::createUpload`; 9 tests in `SchedulesApiTest`. Real multipart remains unverified in the sandbox |
| P1-04 | Workbook reader wrapper | Reads `.xlsx`, `.xlsm`, `.csv` read-only; caps sheets (8), rows (20 000) and columns (40); no external entities by construction (openpyxl never evaluates formulas: `data_only=True`) | M | P1-03 | **done** — `optimizer/bbs.py` (ADR-0009); legacy `.xls` refused with E1001 |
| P1-05 | Header-row detection | For each sheet, proposes a header row with a score; correct on every fixture, including the customer's title+note+header layout | M | P1-04 | **done** — detects row 3 of `footing-schedule.xlsx`; 18 tests in `tests/test_bbs.py` |
| P1-06 | Column classifier | Maps bar mark/diameter/grade/length/quantity/member/spacing/notes by header synonym; user override always wins | L | P1-05 | **done** — `FIELD_ALIASES` + `--map field=column`; ``missing_columns`` asks the user instead of guessing |
| P1-07 | Value normalisation | Handles `mm`/`cm`/`m` (including a unit stated in the header), `1,234` and `3.200` thousands styles, `Ø12`/`T12`/`12 mm`, blank cells; every coercion unit-tested | M | P1-06 | **done** — `to_int_mm`, `to_diameter`, `to_quantity`, `unit_from_header` |
| P1-08 | Row validation report | Returns counts (rows/importable/flagged/pieces/by-diameter) and per-row messages; nothing dropped silently; implausible lengths and non-stock diameters flagged | M | P1-07 | **done** — `RowValidator` + `ImportPreview` (duplicate bar marks not checked yet) |
| P1-09 | Mapping endpoints | `POST /api/uploads/{id}/mapping` creates an immutable version and returns the report; `GET …/preview` re-reads it | M | P1-08 | **done, rewritten for automatic import** — `POST /api/uploads/{id}/preview` re-reads the stored file and takes **all-optional** `{sheet_index, mapping, default_grade, length_unit}`: no sheet means "pick one", no unit means "infer it", and an explicit `length_unit` is an *answer* to the unit question, not a default ([ADR-0018](ADR/0018-automatic-import-first.md)). No separate mapping versions (ADR-0010) |
| P1-10 | React: upload + mapping UI | Upload with progress; sheet picker; header row picker; per-column override with confidence highlight; validation grid | L | P1-09 | **done, redesigned** — automatic first: `SchedulePreview.tsx` shows the import as read (banner "everything was read" / "N items need attention"), the one unit question with three readings, per-field chips (Confirmed / Understood / Check units / Not in the file), duplicate lines behind a summary, and the eight dropdowns only inside a closed **Advanced: manual column mapping** `<details>` that opens itself for `E2002`. `MappingForm.tsx` unchanged and still the last resort. Appearance unverified (no browser in sandbox) |
| P1-14 | Product page + workspace shell | Modern, responsive interface: product page (hero, capabilities, measured benchmarks, plans, FAQ), workspace (sidebar, KPIs, live system status from `/api/health`, honest empty states); `npm run build` clean; served by PHP at `/` and `/app` | M | P1-01 | **done** |
| P1-11 | Import test suite | Golden files: fixture → expected normalised JSON | M | P1-08, P0-07 | **done** — `tests/fixtures/bbs/{parsed,job-12m,engine-12m}.json`, plus generated messy workbooks for the automatic cases (per-value units, ambiguity + answer, duplicates, two tables, subtotal, merged heading, sheet auto-pick, unusual headings, a missing column that is refused), for the value-reading cases of [ADR-0019](ADR/0019-read-the-values-when-the-heading-is-not-a-heading.md) (diameter and quantity spellings, seven subtotal spellings, tables side by side, a half table, captions, the evidence thresholds in both directions), and for the five adversarial workbooks of [ADR-0020](ADR/0020-confidence-questions-and-what-may-not-reach-a-plan.md) (professional, badly formatted, three sheets, missing **and** conflicting values, merged cells/formulas/subtotals/blank rows), for the self-describing workbook of [ADR-0021](ADR/0021-a-sheet-that-explains-itself.md) (legend lines inside and under a block, a repeated short header, a totals row above the next heading, two columns that would both do), for the workbook of [ADR-0022](ADR/0022-a-plan-says-what-it-covers.md) (the operator's 104-piece vs 28-piece comparison: the automatic path must give 104 pieces / 261 180 mm and the optimiser 23 bars), and for the operator's real messy workbook of [ADR-0023](ADR/0023-a-heading-may-put-words-in-front-of-the-name.md) (committed, plus `HeadingWordingTests`: headings that put words in front of the name must be understood, a bar of values and a merged band must not), each asserting the import invariants; 261 PHP tests + 102 Python tests overall |
| P1-12 | Parse performance check | Parse timing recorded for a large workbook | S | P1-04 | **done** — `tools/gen_schedule.py` builds a 500–10 000-row schedule in the customer's layout from a fixed seed; `tools/benchmark_parse.py` times it both ways (a real child process, and `parse_file` warm). 2 000 rows: **118 ms** CSV / **437 ms** XLSX wall (median of 5), of which 39 / 169 ms is the importer — 0.7 % of the 60 s deadline. Linear growth, 20 000-row `MAX_ROWS` guard ≈ 2 s. Recorded in `BENCHMARKS.md` §7 + `docs/benchmarks/parse-cost.json`; 2 000-row correctness (all rows, footer excluded, `source_row` 1-based) asserted in `tests/test_bbs.py` `ScaleTests` |
| P1-13 | Import regression corpus | Every real file that broke the importer becomes a permanent fixture + test | S | P0-07 | **doing** — corpus is 2 real files: `footing-schedule.xlsx` (the customer's) and `messy-import-test.xlsx` (the operator's `Axumatic-RebarCut-Messy-Import-Test.xlsx`, Workshop Register, with `messy-parsed.json` beside it), each with a Python test and, for the messy one, a PHP test over the recorded payload. The comparison workbook of [ADR-0022](ADR/0022-a-plan-says-what-it-covers.md) is still reconstructed from the verdict (its block has a *lost* heading; the real file's has a *worded* one — both shapes are now pinned). The five workbooks of [ADR-0020](ADR/0020-confidence-questions-and-what-may-not-reach-a-plan.md) stand in for the files that are not available. **Next real file wins:** a workbook whose heading is only an abbreviation (`Qnt`, `D`), or one with two schedules on one sheet in the same columns, is what would find the next defect |

---

## Epic P2 — Optimiser integration

| ID | Task | Acceptance criteria | Size | Depends | Status |
|---|---|---|---|---|---|
| P2-01 | `PythonRunner` | `proc_open` with argv array, absolute interpreter path, explicit env/cwd; 60 s deadline with `proc_terminate`; exit-code mapping; stderr capped and logged; never builds a shell string | M | P1-01 | **done** (code + pure-logic tests; spawn unverified in sandbox) — `/api/health` now exercises it on your PC |
| P2-02 | Job builder and grouping | Derives groups by `(diameter, grade)`; validates stock/kerf/trim/offcut (`JobRequest`); refuses a cut that cannot fit and names the row + a stock that would work | M | P2-01 | **done** — `JobBuilder`; output byte-identical to the fixture the engine was recorded against |
| P2-03 | Result validator | Rebuilds every group total from `bars[].pieces_mm`; enforces integer types, waste balance, demand coverage, optimality labels and the PROVEN_OPTIMAL ↔ lower-bound rule; rejects with E3004 | M | P2-02 | **done** — `ResultValidator` + `PlanSummary` (correlation id arrives with the HTTP layer) |
| P2-04 | `POST /api/optimisations` | End-to-end solve persisted to all result tables; returns the response shape in `API.md` §2.4 | M | P2-03 | **done, file-backed** — solves, validates and writes `storage/plans/{id}.json`; the 12 MariaDB result tables are not written yet (P3-04) |
| P2-05 | Lock and idempotency | Second concurrent request gets 429 with `retry_after_s`; identical params within 10 min return the previous result | S | P2-04 | **done** — `FileStore::acquireLock()` (atomic `O_EXCL` file in `storage/locks/`, stale after 120 s) held around the solve and released in a `finally`; `FileStore::findPlanByRequest()` matches a SHA-256 of the canonical request (upload, sheet, mapping, grade, units, `dedupe`, `incomplete`, stock, kerf, trim, offcut, accepted rows) on the plan record's new `request` field, 10-minute window. Repeat request returns the stored plan with `reused: true` — one engine call, one stored plan; the two *answers* are part of the key, because either one changes which rows reach the solver. `Json::error()` adds `retry_after_s: 15` to every E3002. Tests: 6 in `SchedulesApiTest` (same request twice, different request, answering the unread-block question, 429 while locked, lock released on failure, stale lock stolen). [ADR-0013](ADR/0013-one-click-one-solve.md) |
| P2-06 | Result read endpoint | Returns summary + patterns + offcuts + paginated bars with bar marks; ownership enforced | M | P2-04 | **done** — `GET /api/optimisations` (summaries) and `/api/optimisations/{id}` (full, with `groups[].bars[]`); no pagination needed at the current bar counts |
| P2-07 | Health endpoint | Reports engine availability by **executing** `optimizer/health_probe.py` (python version, OR-Tools version, GLOP/SCIP/CBC), plus DB ping; UI gates the Optimise button on it | S | P2-01 | **done** except queue depth (no queue exists — on-demand design) |
| P2-08 | End-to-end suite | 20 schedules from 50 to 10,000 pieces solved through the real PHP path; zero failures; every optimality label independently verified | L | P2-04 | **doing** — `tools/pipeline.php` runs the real chain for one fixture on your PC; bulk suite waits for P2-04 |
| P2-09 | Failure injection | Wrong interpreter path → E3005; killed child → E3005 with the exit code (E3003 stays reserved for our own deadline); corrupt result → E3004; refused job → E3001; each produces the right code and a clean user message | M | P2-04 | **done** — `ProcessException` now carries a catalogue code (default E3005) and `ApiResponse` catches it **before** the storage catch-all, so a missing interpreter no longer arrives as E4001 "disk full"; `OptimisationService::solve()` reads the payload before judging the exit code, so the engine's own sentence survives: exit 2 (refused job) → E3001, exit 4 / 137 / any unfinished child → E3005 with the exit code, our deadline → E3003, unreadable or truncated stdout → E3004. Verified against `optimizer/cli.py`'s real exit codes, not just the docs. Tests: 3 in `OptimisationServiceTest`, 2 in `ApiRequestTest` (both `guard()` and `guardDownload()`). [ADR-0014](ADR/0014-engine-failures-report-what-failed.md) |
| P2-11 | Wire the pipeline into HTTP | `POST /api/uploads` (store file, `inspect`), `POST /api/uploads/{id}/preview` (parse + preview), `POST /api/optimisations` (job → solve → verify → persist), using `OptimisationService`; E-codes straight from the catalogue | L | P2-03 | **done** — five routes in `public/index.php`; `SchedulesApi` + `ApiResponse`; 161-test suite includes the whole HTTP path |
| P2-10 | React: verify + optimise + progress | Group summary, stock/kerf/trim/offcut inputs, confirm step, progress state, results landing | M | P2-06 | **done** — `components/{RunForm,PlanView}.tsx`, `pages/{Optimisations,Plans}.tsx`; 6/9/12/15 m shortcuts, answer headline, per-diameter cutting lists, plan history, print stylesheet |
| P2-13 | Choose between equally short plans | When several plans reach the proven minimum bar count, prefer the one with the largest **smallest** offcut, then the fewest distinct patterns, then the fewest pattern changes; the chosen plan reports why | M | P2-03 | todo — a 2026-12-29 audit showed Ø16/7 bars has **10** minimum-bar plans and ours is the best of them by luck of the tie-break, not by design (`tools/plan_alternatives.py`, `docs/AUDIT-2026-12-29-cutting-plan.md` §4). Changing the tie-break changes every stored plan and export, so it lands with the comparison view (P4-11) |

---

## Epic P3 — Results, visualisation, exports

| ID | Task | Acceptance criteria | Size | Depends | Status |
|---|---|---|---|---|---|
| P3-01 | Results screen | Per-group cards: bars, patterns, offcut register, four-category waste breakdown, optimality label and gap in plain language | L | P2-06 | **done, minus patterns** — `components/PlanView.tsx`: answer headline, totals, per-diameter cards, cutting list per bar, verification note; pattern/offcut-register detail still to come |
| P3-02 | Pattern diagram | Per-bar drawing with pieces, kerf and remainder to scale; readable at print size; no canvas/jQuery | M | P3-01 | **done** — `resources/components/BarLine.tsx` (percentage-width segments, tooltips, colour key), per-bar strips in the cutting list, a compact bar stack per diameter, and the same drawing in the workbook as a painted cell strip. Not SVG: DOM segments print better and need no canvas |
| P3-07 | CSV cutting-list export | `GET /api/optimisations/{id}/export.csv` returns one row per stock bar plus the plan header; Excel opens it with `Ø` intact; formula-injection guard; tested in `PlanCsvTest` | S | P2-06 | **done** — `app/Job/PlanCsv.php`, 5 tests |
| P3-03 | Excel export | Summary, cutting plan and offcuts sheets; one row per bar with a drawn bar; opens in Excel/LibreOffice | M | P3-01 | **done** — `app/Spreadsheet/{Zip,Xlsx,Sheet,StyleBook,Palette,CuttingPlanWorkbook}.php`: a dependency-free .xlsx writer (no PhpSpreadsheet, no `ext-zip`), `GET /api/optimisations/{id}/export.xlsx`. Verified by `tests/php/{XlsxTest,PlanWorkbookTest}.php` **and** by opening the real file with openpyxl (`tools/export_check.py`): 23 bars, 1 104 painted strip cells. Four sheets since P3-10 (Summary, Cutting plan, Patterns, Offcuts) |
| P3-11 | Workbook reads as a report | Header banner and answer line first, four KPI figures, named sections with hairline rules, no autofilter/gridlines, machine labels translated, a white cut mark between pieces in the drawn bar, per-sheet print setup | M | P3-03 | **done** — motivated by the customer rejecting the first sheet as unreadable; [ADR-0010](ADR/0010-workbook-is-a-report.md). Design checked by rendering the sheets to PNG (`tools/render_workbook.py`) and asserted in `PlanWorkbookTest` (3 new tests) and `tools/export_check.py` (banner, answer position, KPI cards, sections, no autofilter, landscape plan) |
| P3-13 | Show both masses | `weight_kg` (pieces cut) is not the mass of the order: add `stock_weight_kg` (bars bought, d²/162), show it as the fourth KPI figure, and reconcile pieces/bought/left-over per diameter on the Summary | M | P3-03 | **done** — [ADR-0011](ADR/0011-three-verification-levels.md); `ResultValidator` records it, `SchedulesApi` falls back for older stored plans, `MATERIAL MASS` table on the Summary, `export_check.py` recomputes bought − cut == left over from the sheet |
| P3-14 | Three verification levels | Calculation (checked), optimisation (proven / best found) and engineering input (not checked) as separate claims in the plan payload, the Summary and the plan screen; no blanket "verified" label | M | P2-06 | **done** — `verification` object in `GET /api/optimisations/{id}`, ledger section `WHAT IS VERIFIED — AND WHAT IS NOT`, checklist on `/app/plans`, exact-payload tests |
| P3-15 | Engineering-input validation | Check the cut lengths against the drawing: bar shapes, bending allowances and anchorage, so the third level can move from `not_checked` to a real state | L | P1-13 | todo — needs a shape/bending model or a validated BBS; out of scope until the customer confirms which code the drawings follow |
| P3-16 | One-screen Summary | Cut the six-section Summary (51 rows) back to three blocks and three lines — balance, rules, verification — and drop the duplicate legend, chips and verification panel from the plan screen | S | P3-11, P3-14 | **done** — [ADR-0012](ADR/0012-cut-the-report-back-to-one-screen.md); the 26-row limit is asserted in `PlanWorkbookTest` and `export_check.py` |
| P3-12 | Confirm the workbook in a real spreadsheet app | The one thing this sandbox cannot do: open `export.xlsx` in Excel and LibreOffice, check the banner, the KPI band, the strip cut marks and the print preview | S | P3-11 | blocked — needs the user's PC |
| P3-04 | PDF export | A schedule honouring the P0-08 layout decision; 2 000-bar job renders under the memory budget | L | P3-01, P0-08 | **done, without Dompdf** — Composer cannot reach packagist here, so the app writes the file itself ([ADR-0016](ADR/0016-a-pdf-without-dependencies.md)): `app/Pdf/PdfDocument.php` (PDF 1.4, A4, Helvetica ×2, WinAnsi, uncompressed streams, xref table, `/CreationDate` from the plan), `PdfPage` (top-left coordinates), `CuttingPlanPdf::build($plan)`. Layout is ADR-0015: page 1 answer + 4 figures + bars-by-diameter + colour key + Balance/Rules/Verified small print; then one continuous numbered bar list, one 25 pt block per bar (numbers + drawn strip, never split across a page, diameter band with per-group totals); then offcuts/scrap grouped by diameter. Route `GET /api/optimisations/{id}/export.pdf` behind `guardDownload`, plus a PDF button on the plan screen. 12 m fixture → 3 pages / 34 792 B, 6 m → 4 pages / 51 307 B, 2 000 bars → 73 pages / 2 113 901 B in 1.6 s (php-wasm). Verified by pypdf via `tools/pdf_check.py`, 9 tests in `PdfDocumentTest`, 6 in `PlanPdfTest` |
| P3-10 | Patterns sheet | One row per distinct cutting pattern with its multiplicity, so a workshop can batch identical bars | S | P3-03 | **done** — `CuttingPlanWorkbook::patternsSheet()`: fourth tab after the cutting plan, one row per distinct multiset of pieces (per diameter), repeated lengths collapsed as `2350 × 5`, with multiplicity, used/left mm and offcut class; totals row reconciles to the cutting plan's bar count. Kept off the Summary (ADR-0012). Tests: `PlanWorkbookTest`; `export_check.py` asserts the multiplicities add up to the bars drawn |
| P3-05 | Export reproducibility test | Same optimisation exported twice (and after a process restart) produces identical content | S | P3-03, P3-04 | **done** — the ZIP already used a fixed DOS timestamp, but `docProps/core.xml` followed the clock; `Xlsx::createdAt()` now stamps the file with the **plan's** `created_at`, so a stored plan always exports to the same bytes. Proven twice: in-process in `PlanWorkbookTest` (same hash, no state leaking between builds) and across two separate PHP processes (`tools/export.php --out -` twice → identical sha256 `a7071af0…` (72 540 bytes)); `export_check.py` compares the two builds it makes itself |
| P3-06 | kg/weight display | Per approved decision, weight shown alongside length using `d²/162`, clearly labelled as nominal | S | P0-08 | **done** — nominal mass on the plan KPI and per group; label says it is nominal |

---

## Epic P4 — Hardening and release

| ID | Task | Acceptance criteria | Size | Depends | Status |
|---|---|---|---|---|---|
| P4-01 | Security pass | Checklist in `SYSTEM-DESIGN.md` §10 walked and evidenced; zip-bomb, XXE, CSV injection, path traversal, XSS all tested with a hostile input | M | P3-05 | todo |
| P4-02 | Observability | Audit row per optimisation with timings and solver self-report; app + process logs rotating at 30 days; no sheet content in logs | S | P2-04 | todo |
| P4-03 | Backup and restore drill | DB + `storage/` restored into a clean environment; one stored optimisation exported identically afterwards | M | P3-05 | todo |
| P4-04 | Deployment runbook | `docs/DEPLOY.md`: layout, permissions, `.user.ini`, venv, release and rollback steps; smoke script `tools/smoke.php` | M | P4-03 | todo |
| P4-05 | Retention and quota guard | Refuses uploads below 200 MB free (E4001); user delete cascades; documented manual retention until V1 | S | P4-02 | todo |
| P4-06 | Browser/accessibility check | Current Chrome/Firefox/Edge desktop; keyboard-only operation of upload→results; contrast checked | S | P3-01 | todo |
| P4-08 | Keep documentation checker green | `python3 tools/check_docs.py` reports 0 problems after every doc change | S | P4-07 | todo |
| P4-07 | User documentation | One page: how to prepare a BBS, how to read results, what "proven optimal" means, kerf/trim guidance | M | P3-04 | todo |
| P4-09 | Named offcut classes | Offcut bands (high value / reusable / conditional / low / scrap) as plan settings instead of the single `min_reusable_offcut_mm` threshold; the PDF, workbook and screen label each remainder; the balance line keeps reconciling | M | P3-04 | todo — audit finding; the split is binary today (default 1 000 mm) and the offcut register names only "reusable" or "scrap" |
| P4-10 | Kerf models per machine | Named kerf profiles (saw blade width, shear, the "remainder is scrap so skip the last cut" variant) selectable per plan, each printed in the *Rules* line; the default stays 5 mm kerf + 20 mm trim | S | P3-04 | todo — audit finding; `kerf_mm` and `trim_mm` are already per-plan, what is missing is names, presets and the cut-count model |
| P4-11 | Plan comparison view | Show the minimum-bar plans side by side (bars, patterns, offcut distribution, scrap count) and let the user choose before export; the engine keeps its default | L | P2-13 | todo — `tools/plan_alternatives.py` already enumerates them for one group; the work is the endpoint, the screen and the stored choice |

---

## Epic P5 — Hosting acquisition and deployment (deferred)

Nothing here starts until a server exists. All ten probe gates live in
`docs/STATUS.md` §2 and `TECHNICAL-PROPOSAL.md` §5.

| ID | Task | Acceptance criteria | Size | Status |
|---|---|---|---|---|
| P5-01 | Acquire cPanel shared hosting | Plan confirmed with Python 3.11–3.13, SSH or file access, and PHP 8.2+ selectable | M | deferred |
| P5-02 | Run the hosting probe | All gates evaluated; JSON stored in `docs/hosting-evidence/`; probe deleted from the server | S | deferred |
| P5-03 | Create the shared venv on the server | `pip install --only-binary=:all: ortools==9.15.6755` succeeds without compiling; disk delta recorded | S | deferred |
| P5-04 | Record the GO / conditional / NO-GO decision | Decision and evidence in `STATUS.md`; escalation steps from proposal §7.4 if needed | S | deferred |
| P5-05 | Deploy the release candidate | `docs/DEPLOY.md` followed; smoke script passes; one stored optimisation exports identically | M | deferred |
| P5-06 | Re-run the benchmark on the server | Recorded numbers within 30% of the local baseline, or investigated | S | deferred |
| P5-07 | Confirm limits in production | Upload, memory, `max_execution_time`, LVE behaviour under two concurrent solves | S | deferred |

---

## Epic P6 — Online Flutter client (ADR-0032)

| ID | Task | Acceptance criteria | Size | Depends | Status |
|---|---|---|---|---|---|
| P6-01 | Online Flutter Android calculation client | `mobile/` uploads, previews/maps, optimises and lists plans through the existing authenticated HTTPS API; `flutter analyze` and `flutter test` pass; one real Android upload → preview → optimisation → history flow is verified; no offline/optimality claim is made | M | P2-03, Clerk setup | **doing** — source, Android shell and contract tests added; Flutter/device verification is blocked by the missing SDK and deployment credentials |
| P6-02 | Offline and low-end-phone calculation | A later ADR defines the bounded solver/optimality contract; offline calculation and memory/runtime are measured on representative low-end devices before this is marked done | L | P6-01, new ADR | todo — deferred by the user's online-first decision |

---

## Epic V1 — after MVP

| ID | Task | Acceptance criteria | Size | Status |
|---|---|---|---|---|
| V1-01 | Offcut inventory across jobs | Reusable offcuts register, usable in later optimisations, with provenance | L | todo |
| V1-02 | Savings calculator | Bars × price → cost; scrap in kg; comparison against a naive baseline plan | M | todo |
| V1-03 | Stock-length comparison | One request, several stock lengths, side-by-side utilisation and cost | M | todo |
| V1-04 | Branch-and-price (only if needed) | Closes measured gaps; must not regress runtime budgets on the benchmark suite | L | todo |
| V1-05 | Optimisation history list | Paginated list with re-export of any past plan | S | todo |

## Epic V2 — later

| ID | Task | Status |
|---|---|---|
| V2-01 | BVBS import | todo |
| V2-02 | Barcode/label printing per bar | todo |
| V2-03 | Multi-tenant accounts and quotas | **in progress** — Clerk sign-in, internal UUID identity mapping and per-user schedule/plan isolation are built; quotas and administrative account management remain |
| V2-04 | Amharic UI and report localisation | todo |
| V2-05 | Shared web/mobile profile and settings | **doing** — Clerk-backed account summaries and profile entry points are implemented in `resources/pages/Auth.tsx` and `mobile/lib/screens/workspace_page.dart`; live browser/Android verification and SDK security coverage remain pending |

---

## Dropped (with reason)

| ID | Task | Why |
|---|---|---|
| — | Cron-based job queue / resident Python worker | ADR-0002: no infrastructure; the hosting test in Phase 5 decides if it ever becomes necessary |
| — | CAD/DXF import | Out of MVP scope by decision; revisit only with a concrete customer request |
| — | CAD-style drawing export | No requirement; PDF + Excel cover the fabricator's need |
