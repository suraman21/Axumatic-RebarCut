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
| P0-01 | Clone the repo on Windows and run the doctor | `scripts\doctor.ps1` prints `All required tools found.` (exit 0) | S | — | todo |
| P0-02 | Install dependencies | `scripts\setup.ps1` prints `Environment ready.`; `.env` contains the venv `PYTHON_BIN`; `ortools 9.15.6755` reported | S | P0-01 | todo |
| P0-03 | Run all test suites | `scripts\test.ps1` prints `All suites passed.` (php unit, smoke, python unittest, engine probe, migrations, validation, docs) | S | P0-02 | todo |
| P0-04 | Confirm the app boots | `/` returns the setup-ok JSON; `/api/health` returns `"status":"ok"` with database and engine both ok | S | P0-02 | todo |
| P0-05 | Report failures back | Every failure pasted with the exact command and full output; agent adds a regression test before fixing | S | P0-03 | todo |
| P0-06 | Confirm platform details | PHP version, MariaDB/MySQL version and whether XAMPP/standalone is used, recorded in `STATUS.md` §7 | S | P0-01 | **done** — PHP 8.2.4, MariaDB 10.4.28, root `M:\Axumatic Rebarcut` |
| P0-07 | Collect 3–5 real BBS files | Anonymised files in `tests/fixtures/` with a note on the format each represents | S | user | blocked |
| P0-08 | Capture report/format decisions | Answers to `STATUS.md` §8 questions 1–4 recorded as an ADR or settings | S | user | blocked |

---

## Epic P1 — Spreadsheet ingestion (PHP + React)

| ID | Task | Acceptance criteria | Size | Depends | Status |
|---|---|---|---|---|---|
| P1-01 | PHP request layer | Request object, session + CSRF for state-changing calls, route wiring in `public/index.php`, 404/405 handled by the catalog | M | P0-05 | todo |
| P1-02 | Core migrations | `0001` users/uploads/sheets/mapping_versions/bbs_rows, `0002` optimisations/groups/patterns/bars/bar_pieces, `0003` locks/settings; `tools/migrate.php` applies them in order, records SHA-256 checksums in `schema_migrations`, refuses an edited applied file, `--status` changes nothing | M | P0-05 | **done** (code + tests; SQL not yet executed against MariaDB) |
| P1-03 | Upload endpoint | Rejects bad extension/MIME/oversize with correct codes (E1001–E1004); stores outside web root with sha256; returns upload id + sheet list | M | P1-02 | todo |
| P1-04 | Workbook reader wrapper | Reads `.xlsx`, `.xls`, `.csv` read-only; caps sheets/rows; disables external entities; 2,000-row file parses ≤ 5 s | M | P1-03 | todo |
| P1-05 | Header-row detection | For each sheet, proposes a header row with a confidence; correct on all P0-07 fixtures | M | P1-04 | todo |
| P1-06 | Column classifier | Maps bar mark/diameter/grade/length/quantity/member with per-column confidence; ≥ 95% correct on fixtures without user correction | L | P1-05 | todo |
| P1-07 | Value normalisation | Handles `mm` vs `m`, `1,234.56` vs `1.234,56`, trailing units in text, empty cells; every coercion has a unit test | M | P1-06 | todo |
| P1-08 | Row validation report | Returns counts (valid/warning/error/excluded) and per-row messages; nothing dropped silently; duplicates and implausible lengths flagged | M | P1-07 | todo |
| P1-09 | Mapping endpoints | `POST /api/uploads/{id}/mapping` creates an immutable version and returns the report; `GET …/preview` re-reads it | M | P1-08 | todo |
| P1-10 | React: upload + mapping UI | Upload with progress; sheet picker; header row picker; per-column override with confidence highlight; validation grid | L | P1-09 | **doing** — shell + landing done, form screens wait for P1-09 |
| P1-14 | Product page + workspace shell | Modern, responsive interface: product page (hero, capabilities, measured benchmarks, plans, FAQ), workspace (sidebar, KPIs, live system status from `/api/health`, honest empty states); `npm run build` clean; served by PHP at `/` and `/app` | M | P1-01 | **done** |
| P1-11 | Import test suite | Golden files: fixture → expected normalised JSON, byte-compared | M | P1-08, P0-07 | todo |
| P1-12 | Parse performance check | 2,000-row `.xlsx` and `.xls` parse timing recorded in the parse budget table | S | P1-04 | todo |
| P1-13 | Import regression corpus | Every real file that broke the importer becomes a permanent fixture + test | S | P0-07 | todo |

---

## Epic P2 — Optimiser integration

| ID | Task | Acceptance criteria | Size | Depends | Status |
|---|---|---|---|---|---|
| P2-01 | `PythonRunner` | `proc_open` with argv array, absolute interpreter path, explicit env/cwd; 60 s deadline with `proc_terminate`; exit-code mapping; stderr capped and logged; never builds a shell string | M | P1-01 | **done** (code + pure-logic tests; spawn unverified in sandbox) — `/api/health` now exercises it on your PC |
| P2-02 | Job builder and grouping | Derives groups by `(diameter, grade)`; validates stock/kerf/trim/offcut with the exact rules in `SYSTEM-DESIGN.md` §5.3; writes `job.json` atomically | M | P2-01 | todo |
| P2-03 | Result validator | Enforces schema, integer types, I1, I2, I4, I5 before storage; rejects with E3004 and logs correlation id | M | P2-02 | todo |
| P2-04 | `POST /api/optimisations` | End-to-end solve persisted to all result tables; returns the response shape in `API.md` §2.3 | M | P2-03 | todo |
| P2-05 | Lock and idempotency | Second concurrent request gets 429 with `retry_after_s`; identical params within 10 min return the previous result | S | P2-04 | todo |
| P2-06 | Result read endpoint | Returns summary + patterns + offcuts + paginated bars with bar marks; ownership enforced | M | P2-04 | todo |
| P2-07 | Health endpoint | Reports engine availability by **executing** `optimizer/health_probe.py` (python version, OR-Tools version, GLOP/SCIP/CBC), plus DB ping; UI gates the Optimise button on it | S | P2-01 | **done** except queue depth (no queue exists — on-demand design) |
| P2-08 | End-to-end suite | 20 schedules from 50 to 10,000 pieces solved through the real PHP path; zero failures; every optimality label independently verified | L | P2-04 | todo |
| P2-09 | Failure injection | Wrong interpreter path → E3005; killed child → E3003; corrupt result → E3004; each produces the right code and a clean user message | M | P2-04 | todo |
| P2-10 | React: verify + optimise + progress | Group summary, stock/kerf/trim/offcut inputs, confirm step, progress state, results landing | M | P2-06 | todo |

---

## Epic P3 — Results, visualisation, exports

| ID | Task | Acceptance criteria | Size | Depends | Status |
|---|---|---|---|---|---|
| P3-01 | Results screen | Per-group cards: bars, patterns, offcut register, four-category waste breakdown, optimality label and gap in plain language | L | P2-06 | todo |
| P3-02 | Pattern diagram | SVG per bar with pieces, kerf and remainder drawn to scale; readable at print size; no canvas/jQuery | M | P3-01 | todo |
| P3-03 | Excel export | Four sheets (Summary, Cutting Plan, Offcuts, Patterns) with bar marks preserved; opens in Excel and LibreOffice without warnings | M | P3-01 | todo |
| P3-04 | PDF export | Dompdf schedule honouring the P0-08 layout decision; 2,000-bar job renders under the memory budget | L | P3-01, P0-08 | todo |
| P3-05 | Export reproducibility test | Same optimisation exported twice (and after a process restart) produces identical content | S | P3-03, P3-04 | todo |
| P3-06 | kg/weight display | Per approved decision, weight shown alongside length using `d²/162`, clearly labelled as nominal | S | P0-08 | todo |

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
| V2-03 | Multi-tenant accounts and quotas | todo |
| V2-04 | Amharic UI and report localisation | todo |

---

## Dropped (with reason)

| ID | Task | Why |
|---|---|---|
| — | Cron-based job queue / resident Python worker | ADR-0002: no infrastructure; the hosting test in Phase 5 decides if it ever becomes necessary |
| — | CAD/DXF import | Out of MVP scope by decision; revisit only with a concrete customer request |
| — | CAD-style drawing export | No requirement; PDF + Excel cover the fabricator's need |
