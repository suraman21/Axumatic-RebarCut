# System design — Axumatic RebarCut

**Status:** draft for implementation · **Predecessor:** `TECHNICAL-PROPOSAL.md` (why), this document (how)
**Audience:** implementers, reviewers, AI agents. Every rule here is binding unless an ADR supersedes it.

**Current identity decision:** [ADR-0040](ADR/0040-anonymous-private-workspaces.md) replaces account-required React/Flutter flows with private anonymous browser/device workspaces. Legacy Fortify/Passport/Clerk code is compatibility only. Hosting direction is separately defined by ADR-0038/0039; the PHP 8.2/Laravel 12 runtime rollback is defined by [ADR-0041](ADR/0041-php-8-2-laravel-12-rollback.md).

---

## 1. Scope

**In scope (MVP):** upload Excel/CSV BBS → detect columns → verify/correct mapping →
optimise per (diameter, grade) group with one chosen stock length → present
patterns, offcuts and waste breakdown → export Excel and PDF.

**Non-goals (MVP):** CAD/DXF import, multi-stock-length mixing, inventory of
offcuts across jobs, multi-user accounts, barcode/labels, BVBS (V2), any resident
service, any user-side computation.

**Explicitly out of the critical path:** payments, marketing site, mobile apps.

**Approved mobile exception ([ADR-0032](ADR/0032-online-flutter-client-before-offline-solving.md)):**
the separately requested, online-only Flutter Android client in `mobile/` is in
scope for this phase. It is an API presentation client, not user-side
computation. Offline calculation, offline plan caches and an on-device solver
remain non-goals until a later ADR and measurements.

---

## 2. Fixed constraints

These were decided in the proposal and are not open for redesign during
implementation.

| Constraint | Value | Consequence |
|---|---|---|
| Hosting | existing cPanel Enterprise shared hosting, Apache 2.4, MariaDB 11.4, Python 3.12.16 | no root, no daemons, no listening ports |
| Optimisation execution | on-demand CLI subprocess via `proc_open` | request-scoped, must finish in seconds |
| Solver | OR-Tools 9.15, Gilmore–Gomory column generation | integer inputs in mm, LP + MIP |
| Optimality | certificate or explicit gap | never claim optimality without proof |
| Stock | one length per optimisation | group key does not include stock |
| Groups | `(diameter, steel_grade)` | never mix grades in a bar |
| Lengths | imported as-is, integer mm | no recalculation, no rounding on import |
| Cost | free product, near-zero recurring cost | no paid services added |

---

## 3. Context and containers

```mermaid
flowchart LR
  U[Fabricator / contractor] -->|HTTPS| B[Browser<br/>React + TypeScript SPA]
  B -->|JSON API + private session| W[PHP 8.2+ Laravel 12 app<br/>Apache + PHP-FPM]
  W -->|read/write| DB[(MariaDB 11.4)]
  W -->|store files| FS[(private workspace files<br/>storage/ outside web root)]
  W -->|proc_open<br/>argv array, no shell| P[Python 3.12 CLI<br/>optimizer.cli + OR-Tools]
  P -->|result JSON file| W
  P -.->|never listens| X[no port, no daemon]
  W -->|render| R[app/Spreadsheet + app/Pdf<br/>no runtime libraries]
```

Trust boundaries: the browser is untrusted; the uploaded file is untrusted; the
Python result file is untrusted (validated by PHP before storage). The Python
process is *our* code but runs with the same OS user, so it must never be given
a path derived from user input.

---

## 4. Components and responsibilities

### 4.1 PHP (`app/`)

| Module | Responsibility | Must not |
|---|---|---|
| `Http/` | routing, auth/session, JSON in/out, status codes, rate limiting | contain business rules |
| `Spreadsheet/` | reader client and row validation, header detection with confidence; the `.xlsx` writer and the cutting-plan report workbook (no PhpSpreadsheet) | recalculate cutting lengths; silently drop rows |
| `Job/` | group derivation, job JSON build, idempotency key, persistence, result validation and storage | trust the result file without schema + invariant checks |
| `Process/` | `proc_open` argv invocation, env, cwd, deadlines, termination, stderr capture, exit-code mapping | build a shell string; pass user text into a path |
| `Pdf/` | the printed cutting plan, and the PDF writer that produces it, from stored results only ([ADR-0016](ADR/0016-a-pdf-without-dependencies.md)) | call Python; recompute totals |
| `Support/` | DB access, config, logging, locks, small utilities | hold feature logic |

### 4.2 React (`resources/`, built to `public/`)

| Area | Responsibility |
|---|---|
| Upload | file picker, client-side size/extension pre-check, progress |
| Mapping | sheet selector, header row picker, per-column override, preview grid, confidence display, validation summary |
| Verify | grouped summary per diameter/grade, stock length and kerf/trim/offcut inputs, explicit confirm before spending compute |
| Results | per-group bars, pattern diagrams, offcut register, waste breakdown, optimality label + gap |
| Exports | same-origin download links; no client-side generation |
| Guest identity | private Laravel session owner plus XSRF/CSRF; no sign-in or account screen |

No optimisation logic in the browser. No number shown in the UI that did not
come from the API. Each browser session has its own private workspace.

### 4.4 Flutter (`mobile/`, online-first ADR-0032)

| Area | Responsibility |
|---|---|
| Identity | React uses a private guest session with XSRF/CSRF. Flutter generates and persists a random `guest_…` capability and sends it as an opaque Bearer token; PHP derives a stable private owner. No account or client secret is required. Legacy Passport/Clerk identities remain compatibility only |
| Upload/mapping | Select a schedule and send it or the operator's mapping to PHP |
| Calculate | Send integer cutting parameters to `POST /api/optimisations` |
| Results | Render API labels, coverage and a bounded initial bar list; fetch history on demand |

The Flutter client must not contain a second solver, silently cache a plan for
offline use, or promote `BEST_FOUND`/`FEASIBLE` to `PROVEN_OPTIMAL`. Offline
calculation requires a new ADR and device measurements.

### 4.3 Python (`optimizer/`)

| Module | Responsibility |
|---|---|
| `solver.py` | grouping-agnostic 1D cutting stock: CG, pricing DP, enumeration, integer master, repair, accounting, labelling |
| `cli.py` | the only entry point PHP calls: validate → solve → atomic JSON write |
| `tools/*` | benchmarks, baseline, validator, hosting probe (not shipped to users) |

---

## 5. Runtime flows

### 5.1 Upload and parse

```mermaid
sequenceDiagram
  participant B as Browser
  participant W as PHP
  participant DB as MariaDB
  participant FS as storage/
  B->>W: POST /api/uploads (multipart)
  W->>W: extension + MIME + size + zip-structure checks
  W->>FS: store original, hash (sha256)
  W->>DB: uploads row (hash, size, user, created_at)
  W-->>B: {upload_id, sheets[], detected header row, mapping, sample rows}
  Note over W: parsing happens once, here. Nothing is re-parsed later.
```

Parsing rules: read-only mode; only the first N rows scanned for headers; all
cells read as strings first, then coerced with an explicit locale rule
(`1.234,56` and `1,234.56` both supported for lengths); units `mm` and `m`
detected from header text or magnitude; quantities must be positive integers.

### 5.2 Mapping correction

`POST /api/uploads/{id}/mapping` stores a new mapping version and re-validates
every selected row. The response is always a full validation report:
accepted rows, rows with errors (with column and reason), warnings (duplicate
bar marks, implausible lengths, diameters outside the allowlist). A mapping is
never mutated in place — versions are recorded, so an optimisation can always be
traced to the mapping that produced it.

### 5.3 Optimisation (the only compute path)

```mermaid
sequenceDiagram
  participant B as Browser
  participant W as PHP
  participant L as lock (DB row)
  participant FS as storage/jobs
  participant P as python3 optimizer.cli
  B->>W: POST /api/optimisations {upload_id, mapping_version, params}
  W->>W: validate params (stock, kerf, trim, min offcut, groups)
  W->>L: acquire account lock (depth 1)
  alt lock busy
    W-->>B: 429 {retry_after_s}
  end
  W->>FS: write jobs/{job}/job.json (atomic)
  W->>P: proc_open([venv_python, -m, optimizer.cli, --job, ..., --out, ...])
  Note over P: import OR-Tools, CG, pricing, integer master, repair
  P->>FS: write jobs/{job}/result.json (atomic os.replace)
  P-->>W: exit code
  W->>W: validate result (schema, integer ranges, demand coverage, accounting)
  W->>FS: delete job.json (retain result), record timings
  W->>L: release lock
  W-->>B: 201 {optimisation_id, groups[], totals, optimality[]}
```

Parameters and their validation:

| Param | Default | Allowed | Rejected when |
|---|---|---|---|
| `stock_len_mm` | none (required) | 6000–18000, integer | missing, or < longest cut + kerf + trim |
| `kerf_mm` | 5 | 0–20 | negative |
| `trim_mm` | 20 | 0–200 | negative |
| `min_reusable_offcut_mm` | 1000 | 0–3000 | negative, or > stock |
| `groups` | derived | 1–20 groups | empty, or duplicate `(diameter, grade)` |

Failure handling: on deadline (60 s) PHP sends SIGKILL via `proc_terminate`,
records `E3003`, releases the lock, and returns an actionable message. A killed
child never leaves a partial result because writes are atomic.

### 5.4 Read and export

`GET /api/optimisations/{id}` returns the stored snapshot. `GET
/api/optimisations/{id}/export.xlsx|.pdf` renders from the same stored rows.
Because results are immutable, a re-issued export is byte-identical to the
original for the same data — this is a testable property, not an aspiration.

---

## 6. Process boundary contract

Full schemas in `API.md`. The rules that matter architecturally:

* **Transport:** files, not stdout. Job in `storage/jobs/{job}/job.json`, result
  in `result.json`. stderr is captured separately (capped at 8 KB).
* **Invocation:** `proc_open()` with an **argv array** (no shell), absolute
  interpreter path from config, explicit `cwd` = project root, explicit `env`
  (`PATH`, `HOME`, `LANG=C.UTF-8`, `PYTHONPATH`), descriptors only for
  stdin/stdout/stderr.
* **Exit codes:** `0` ok · `2` invalid job · `3` reserved · `4` internal error.
  PHP treats any non-zero as failure with a mapped message; it never parses
  stdout for errors.
* **Timeouts:** solver budget 30 s (passed as `--time-budget`), PHP wall-clock
  deadline 60 s, hard termination at deadline.
* **Trust:** the result file is validated before use — schema version, every
  number an integer within range, `Σ quantities == Σ pieces`, and the accounting
  identity `useful + kerf + trim + reusable + scrap == bars × stock`. A result
  that fails validation is rejected with `E3004`, even if the solve "worked".

---

## 7. Error taxonomy

Codes are stable; messages are translatable. PHP maps every failure to exactly
one code and one user-facing sentence.

| Code | Meaning | HTTP | Retry? | User message (English) |
|---|---|---|---|---|
| `E1001` | unsupported extension | 422 | after fix | "Only .xlsx, .xlsm and .csv files are supported." |
| `E1002` | file too large | 413 | after fix | "This file is larger than 10 MB. Split the schedule by structure or storey." |
| `E1003` | corrupt/unreadable workbook | 422 | after fix | "This file could not be opened as a spreadsheet." |
| `E1004` | password-protected workbook | 422 | after fix | "Remove the password protection and upload again." |
| `E2001` | no header row found | 422 | after fix | "Could not find a header row. Choose the row that contains the column titles." |
| `E2002` | no length or quantity column | 422 | after fix | "Map at least one length column and one quantity column." |
| `E2003` | rows failed validation | 422 | after fix | "N rows have errors. Fix them or exclude them to continue." |
| `E2004` | no rows selected | 422 | after fix | "No rows are selected for optimisation." |
| `E3001` | no stock length fits the longest cut | 422 | after fix | "A 5,400 mm cut does not fit a 6,000 mm bar with kerf and end trim. Choose a longer bar." |
| `E3002` | account busy (lock held) | 429 | yes, after `retry_after_s` | "Another optimisation is running. Retrying in N seconds." |
| `E3003` | solve exceeded the wall-clock deadline | 504 | yes, once, then reduce | "The optimisation took too long and was stopped. Try a smaller schedule or a single diameter group." |
| `E3004` | result failed validation | 500 | no; alert | "The optimiser returned an unusable result. This has been logged." |
| `E3005` | optimiser unavailable (no interpreter/import) | 503 | no; Phase 0 issue | "The optimisation engine is not available on this server." |
| `E4001` | storage full / quota | 507 | after cleanup | "Storage is full. Remove old schedules and try again." |
| `E5001` | export rendering failed | 500 | yes | "The report could not be generated. Try again or download the Excel version." |

Rule: never show a raw exception, stack trace, server path, or exit code to a
user. Log it with a correlation id; show the id.

---

## 8. Configuration

Single PHP config file (`config/app.php`, not committed with real values) plus a
`.env`-style local override:

| Key | Meaning | Example |
|---|---|---|
| `python.bin` | absolute interpreter path in the shared venv | `/home/USER/var/venv/bin/python` |
| `python.project_root` | absolute path to the repository on the server | `/home/USER/rebar` |
| `python.time_budget_s` | passed as `--time-budget` | `30` |
| `python.wall_deadline_s` | PHP hard deadline | `60` |
| `limits.max_upload_bytes` | enforced server-side too | `10485760` |
| `limits.max_rows` | guard against absurd schedules | `20000` |
| `defaults.kerf_mm` / `trim_mm` / `min_reusable_offcut_mm` | configuration defaults; per-plan overrides | `5` / `20` / `1000` |
| `allowlists.diameters_mm` | validated on import | `[6,8,10,12,14,16,20,24,25,28,32,36,40]` |
| `allowlists.grades` | validated on import | `["B400BWR","B500BWR","B500B","Grade 60"]` |
| `storage.*` | absolute paths outside the web root | `/home/USER/rebar/storage/...` |

Secrets (DB password, probe token) never enter the repository. The hosting probe
refuses to run with its placeholder token.

---

## 9. Non-functional requirements

| Requirement | Target | Hard limit | How it is measured |
|---|---|---|---|
| Optimisation, realistic BBS (500–2,000 pieces) | ≤ 3 s | 30 s | job timing stored per optimisation |
| Optimisation, worst case (5,000 pieces, 1 group) | ≤ 10 s | 30 s | `docs/benchmarks/`, per-server probe |
| Spreadsheet parse, 2,000 rows | ≤ 5 s | 20 s | parse timing stored per upload |
| Result JSON size | ≤ 2 MB | 8 MB | stored per optimisation |
| Upload | ≤ 10 MB | 20 MB | enforced twice (client + server) |
| Python peak RSS | ≤ 200 MB | 512 MB | probe |
| Concurrent solves per workspace/schedule | 1 | 1 | lock file |
| Failed solves per 100 valid jobs | 0 | 1 | audit query |
| Availability | hosting uptime | — | no independent SLA |

---

## 10. Security model

Threats and the specific control for each:

| Threat | Control |
|---|---|
| Malicious workbook (zip bomb, XXE, formula injection) | size cap, sheet count cap, row cap, read-only parsing, external entities disabled, values written to CSV/Excel escaped with a leading `'` where a cell starts with `= + - @` |
| Path traversal via filename | server-generated storage names; original name kept only as a display column |
| Shell injection via `proc_open` | argv array form only; no shell string anywhere; paths never derived from user input except the validated job id |
| Resource exhaustion by a huge schedule | `max_rows`, per-group piece count guard, time budget, lock |
| Enumeration of other workspaces' jobs | server-resolved private owner; every endpoint checks ownership; guest IDs/capabilities are never accepted as an owner from the client |
| Guest capability theft or malformed token | random 256-bit mobile capability, HTTPS-only transport, keyed server derivation, malformed-token rejection; no browser-session fallback for Bearer requests |
| Cross-site browser writes | same-origin checks and Laravel session/XSRF CSRF protection |
| Information disclosure via errors | error taxonomy only; correlation id; no paths |
| PII in logs | no sheet contents in logs; only ids, counts and timings |
| Probe left on the server | token-guarded, documented deletion step, not deployed in release |

Deployment hardening: `storage/` outside the document root; `public/` is the only
web-served directory; PHP files `644`, directories `755`, private dirs `700`;
`.user.ini` sets `display_errors=Off`, `expose_php=Off`, and the limits from §9.

---

## 11. Observability

* **Job audit trail** (the primary instrument): one row per optimisation with
  `job_id`, user, upload, mapping version, params hash, groups, pieces, bars,
  optimality labels, gap, timings (parse, solve, total), exit code, error code.
  This is what "failed solves per 100 jobs" is computed from.
* **Solver self-report**: each group returns `solver`, `cg_iterations`,
  `patterns_generated`, `converged`, `lp_bound`, `runtime_s` — stored, not
  discarded, so quality regressions are visible.
* **Logs**: application log (rotated, 30 days) and a separate process log for
  child invocations (duration, exit code, stderr excerpt).
* **No third-party analytics on the app pages** in MVP.

---

## 12. Deployment layout (cPanel)

```
/home/USER/rebar/                  project root (not web-served)
  app/ resources/ optimizer/ tools/ database/ var/
  storage/{uploads,jobs,results,logs}
  config/app.php
  public/                          ← document root for the subdomain
    index.php  assets/  .htaccess
/home/USER/var/venv/               shared Python venv (one per account)
```

* Document root points at `public/`, never the repository root.
* The venv is created once; the app only reads it at runtime.
* `.user.ini` in `public/` carries limits; verify they take effect (they may be
  overridden by the FPM pool).
* Deploy by SFTP/file manager, not a web upload endpoint (host WAFs block `.py`).
* Release procedure: snapshot `storage/` + DB, deploy code, run the smoke script
  (`tools/smoke.php` once written), verify one optimisation, keep the previous
  release for rollback.

---

## 13. Failure modes and degradation ladder

| Failure | Detect | Behaviour | Recover |
|---|---|---|---|
| Python missing/broken | exit 127 / `E3005` | show banner, keep uploads working | fix config path |
| OR-Tools import fails | result contains heuristic label | solve with pure-Python fallback, label `FEASIBLE` | reinstall wheel |
| Result invalid | invariant check `E3004` | reject, log, do not store | investigate; never "fix up" numbers |
| Deadline exceeded | `E3003` | stop child, tell user how to shrink the job | raise budget only with evidence |
| Storage full | `E4001` | block new uploads, allow downloads | retention cleanup |
| DB unavailable | 503 | maintenance page | hosting support |

---

## 14. Invariants — must never be broken

These are the properties that make results trustworthy. Any change that could
violate one requires an ADR and a test proving the invariant still holds.

| # | Invariant | Enforced by |
|---|---|---|
| **I1** | `useful + kerf + trim + reusable_offcut + scrap == bars × stock_len` for every group | asserted in `solver._summarise`; re-checked by PHP |
| **I2** | Every piece in every pattern belongs to exactly one demanded length, and total pieces per length equal the imported quantity exactly (no over-, no under-production) | equality coverage in LP and MIP; PHP coverage check |
| **I3** | Reusable offcuts, scrap, kerf and end trim are reported in four separate figures and never summed into a single "waste" number in UI or exports | report layer tests |
| **I4** | `PROVEN_OPTIMAL` appears only when `bars == ceil(lp_bound)` (or another valid certificate); otherwise `BEST_FOUND`/`FEASIBLE` with gap | solver labelling + validation suite |
| **I5** | A gap reported to the user is computed as `(bars − ceil(lp)) / bars`, never estimated or rounded up | solver + PHP re-derivation |
| **I6** | Cutting lengths are imported as-is; no recalculation from shape dimensions, ever | import path has no length computation |
| **I7** | Every cut traces to a source row and its original bar mark, end to end | DB provenance chain + export tests |
| **I8** | Diameters and steel grades are never mixed within a group or a bar | group key |
| **I9** | All lengths, kerf and trim are integer millimetres in every layer, DB column and payload | schema types + validation |
| **I10** | Stored optimisations are immutable; a parameter or mapping change creates a new optimisation | DB write rules |
| **I11** | No optimisation work happens on the client; the browser only displays API values | code review rule |
| **I12** | No resident service, daemon, Cron job or listening port is introduced for the MVP | ADR-0002 |
| **I13** | Anonymous access never makes another visitor's workspace public; every upload, plan and export is checked against the server-resolved private owner | guest/session isolation feature tests + owner-scoped `SchedulesApi` |

---

## 15. Open design questions

Tracked as tasks, but listed here so they are not lost:

1. **Report layout** — one page per bar, or one page per pattern type with a
   count? Affects the PDF's page count on 2,000-bar jobs. *Answered — see
   [ADR-0015](ADR/0015-the-printed-plan.md).*
2. **Weight display** — show `kg` alongside `mm` (using `d²/162`)? *Needs user input.*
3. **Multi-sheet selection** — allow optimising several sheets as one job
   (typical: one workbook per structure level)? Assumed yes; confirm.
4. **Offcut policy** — answered as per plan and operator-set in ADR-0015; defaults
   remain configuration values, not an account requirement.
5. **Volume ceiling** — what is the largest realistic BBS in pieces? Determines
   whether `max_rows=20000` is generous or restrictive.
6. **Multi-tenancy** — current workspaces are private per browser session or
   installed app under ADR-0040. Shared company accounts, roles and quotas would
   require a separate ADR and must not add an account gate to guest use.
