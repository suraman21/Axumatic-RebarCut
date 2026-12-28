# API contract — Axumatic RebarCut

Three contracts live here:

1. **Browser ↔ PHP** — JSON over HTTPS, session-authenticated.
2. **PHP ↔ Python (reader)** — `optimizer.bbs` turns a Bar Bending Schedule into
   normalised rows (§6). Implemented and tested against the customer's own file.
3. **PHP ↔ Python (solver)** — the job/result file contract the optimisation
   engine implements (`optimizer/cli.py`, §4). Deliberately boring and versioned.

---

## 1. Conventions

| Topic | Rule |
|---|---|
| Base path | `/api` |
| Media type | `application/json; charset=utf-8` (uploads: `multipart/form-data`) |
| IDs | UUIDv4 strings in payloads, `BINARY(16)` in the DB |
| Timestamps | ISO-8601 UTC, `2026-12-28T09:15:00Z` |
| Lengths | integers, millimetres, field names end in `_mm` |
| Counts | integers, field names are plural (`bars`, `pieces`) |
| Percentages | numbers with 2 decimals (`98.48`) |
| Auth | session cookie; `X-CSRF-Token` required on POST/PUT/DELETE |
| Error shape | `{"error":{"code":"E2003","message":"…","details":{…},"correlation_id":"…"}}` |
| Success shape | resource object or `{"data":…}` for collections |
| Versioning | additive changes only; breaking changes require `/api/v2` |
| Rate limits | per session; optimisation is serialised by a lock (429 with `retry_after_s`) |

Every error code in §7 of `SYSTEM-DESIGN.md` is returned verbatim in `code`.
`message` is user-facing and translatable; `details` is machine-readable and
never contains paths or stack traces.

---

## 2. Endpoints

> **Status:** the shapes below are the target contract. Implemented today:
> `/api`, `/api/health`, `/api/error-catalog` and the HTML routes. The import
> pipeline that will sit behind `/api/uploads` and `/api/optimisations` exists
> and is tested (`app/Import/`, `app/Job/`, §6); the HTTP layer and persistence
> for it are the next step.

| Method | Path | Purpose | Auth |
|---|---|---|---|
| `POST` | `/api/uploads` | upload a workbook, parse once, return sheets + detected mapping | session |
| `GET` | `/api/uploads/{id}` | upload metadata and parse summary | owner |
| `POST` | `/api/uploads/{id}/mapping` | save a mapping version and get the validation report | owner |
| `GET` | `/api/uploads/{id}/preview` | re-read the validation report for a mapping version | owner |
| `POST` | `/api/optimisations` | run one optimisation with one stock length | owner |
| `GET` | `/api/optimisations/{id}` | fetch the stored result snapshot | owner |
| `GET` | `/api/optimisations/{id}/export.xlsx` | Excel cutting schedule | owner |
| `GET` | `/api/optimisations/{id}/export.pdf` | PDF cutting schedule | owner |
| `GET` | `/api/settings` · `PUT` | account defaults (kerf, trim, offcut, stock lengths, allowlists) | owner |
| `GET` | `/api/health` | engine status: interpreter, OR-Tools version, last probe, queue depth | owner |

---

### 2.1 `POST /api/uploads`

`multipart/form-data` with `file`. Server-side checks: extension
(`.xlsx|.xls|.csv`), detected MIME, size ≤ `limits.max_upload_bytes`, zip
structure sanity for OOXML, sheet/row caps.

```json
{
  "upload_id": "6f1c…",
  "original_name": "Block-B-BBS.xlsx",
  "size_bytes": 184320,
  "sha256": "9d2f…",
  "parse_ms": 1180,
  "sheets": [
    {"sheet_id": "a1…", "name": "Ground Floor", "index": 0,
     "header_row": 4, "row_count": 812, "selected": true},
    {"sheet_id": "b2…", "name": "Notes", "index": 1,
     "header_row": null, "row_count": 6, "selected": false}
  ],
  "mapping": {
    "columns": {"bar_mark": 1, "diameter": 2, "grade": null,
                "length": 3, "quantity": 4, "member_ref": 5},
    "confidence": {"bar_mark": 0.98, "diameter": 0.94, "length": 0.91,
                   "quantity": 0.97, "grade": 0.0},
    "units": {"length": "mm", "quantity": "count"}
  },
  "sample_rows": [
    {"source_row": 5, "bar_mark": "B12-01", "diameter_mm": 12,
     "length_mm": 4200, "quantity": 8, "member_ref": "B1"}
  ]
}
```

`confidence` is per column, 0–1, and drives the UI highlight. Nothing is hidden:
a low-confidence column is shown for confirmation, not silently guessed.

### 2.2 `POST /api/uploads/{id}/mapping`

```json
{
  "sheet_ids": ["a1…"],
  "header_row": 4,
  "columns": {"bar_mark": 1, "diameter": 2, "length": 3, "quantity": 4, "grade": null},
  "units": {"length": "mm"}
}
```

Response is the validation report — always complete, never truncated silently:

```json
{
  "mapping_version": 2,
  "totals": {"rows_read": 812, "valid": 806, "warnings": 4, "errors": 2,
             "excluded": 0, "pieces": 4310},
  "groups": [
    {"diameter_mm": 12, "grade": "B500BWR", "distinct_lengths": 9,
     "pieces": 1840, "min_length_mm": 450, "max_length_mm": 5400}
  ],
  "warnings": [
    {"source_row": 44, "code": "W_DUPLICATE_MARK", "bar_mark": "B12-07",
     "message": "Bar mark B12-07 appears twice."}
  ],
  "errors": [
    {"source_row": 91, "column": "length", "code": "E2003",
     "message": "Not a number: '4,200 mm ('"}
  ]
}
```

### 2.3 `POST /api/optimisations`

```json
{
  "upload_id": "6f1c…",
  "mapping_version": 2,
  "stock_len_mm": 12000,
  "kerf_mm": 5,
  "trim_mm": 20,
  "min_reusable_offcut_mm": 1000,
  "include_groups": null
}
```

`include_groups` (optional) restricts the run to specific
`{"diameter_mm":12,"grade":"B500BWR"}` pairs; default is all groups.

Response `201`:

```json
{
  "optimisation_id": "c9ab…",
  "status": "succeeded",
  "params": {"stock_len_mm": 12000, "kerf_mm": 5, "trim_mm": 20,
             "min_reusable_offcut_mm": 1000},
  "timings": {"parse_ms": 1180, "solve_ms": 214, "total_ms": 1430},
  "engine": "column-generation (ortools 9.15.6755)",
  "groups": [
    {"diameter_mm": 16, "grade": "B500BWR",
     "bars_used": 25, "total_pieces": 105,
     "useful_mm": 264000, "kerf_loss_mm": 525, "trim_loss_mm": 500,
     "reusable_offcut_mm": 34975, "scrap_mm": 0,
     "total_consumption_mm": 300000,
     "utilisation_pct": 88.0, "waste_pct": 0.34,
     "lower_bound_bars": 25, "lp_bound": 24.4444,
     "optimality": "PROVEN_OPTIMAL", "gap_pct": 0.0,
     "runtime_ms": 26, "patterns_count": 24, "cg_iterations": 3}
  ],
  "totals": {"bars_used": 40, "pieces": 268,
             "useful_mm": 430500, "kerf_loss_mm": 1150, "trim_loss_mm": 800,
             "reusable_offcut_mm": 45120, "scrap_mm": 2430,
             "total_consumption_mm": 480000,
             "utilisation_pct": 89.69, "waste_pct": 0.91},
  "optimality_summary": {"PROVEN_OPTIMAL": 2, "BEST_FOUND": 0, "FEASIBLE": 0}
}
```

Rules the API enforces before returning `201`:

* every length/count is an integer ≥ 0 (no floats, no strings)
* `Σ bar_pieces per bbs_row == quantity` (I2)
* `useful + kerf + trim + reusable + scrap == bars × stock_len` per group (I1)
* `optimality == "PROVEN_OPTIMAL"` ⇒ `bars_used == lower_bound_bars` (I4)
* `gap_pct` recomputed as `(bars − lower_bound) / bars × 100` (I5)

### 2.4 `GET /api/optimisations/{id}`

Returns the stored snapshot plus detail needed by the results screen:

```json
{
  "optimisation_id": "c9ab…",
  "created_at": "2026-12-28T09:15:00Z",
  "params": {…},
  "groups": [
    {"diameter_mm": 16, "grade": "B500BWR", "summary": {…as above…},
     "patterns": [
       {"signature": "4800×2", "multiplicity": 6, "useful_mm": 9600,
        "remainder_mm": 2370, "remainder_class": "reusable",
        "pieces": {"4800": 2}}
     ],
     "offcuts": [
       {"length_mm": 2370, "count": 6, "reusable": true}
     ],
     "bars": [
       {"bar_index": 1, "pieces": [{"length_mm": 4800, "bar_mark": "B16-03"},
                                    {"length_mm": 4800, "bar_mark": "B16-04"}],
        "useful_mm": 9600, "kerf_mm": 10, "trim_mm": 20,
        "remainder_mm": 2370, "remainder_class": "reusable"}
     ]}
  ]
}
```

Large jobs: `bars` may be paginated (`?bars_page=1&bars_per_page=500`) — the
summary and patterns are always returned in full.

### 2.5 Exports

`GET /api/optimisations/{id}/export.xlsx` → `application/vnd.openxmlformats-officedocument.spreadsheetml.sheet`
`GET /api/optimisations/{id}/export.pdf` → `application/pdf`

Both are rendered from stored rows only. Content: summary per group, cutting
list per bar (bar index, pieces, kerf, trim, remainder and its class), offcut
register, waste breakdown in four categories, and an optimality statement
matching the label. Sheets: `Summary`, `Cutting Plan`, `Offcuts`, `Patterns`.

### 2.6 `GET /api/health`

200 when everything answers, 503 when anything is degraded. The payload is the
UI's only source of truth about the runtime, so it names what failed instead of
returning a bare `false`.

```json
{
  "status": "ok",
  "app": { "name": "Axumatic RebarCut", "env": "local", "debug": true, "php": "8.2.4" },
  "engine": {
    "python_bin": "M:\\Axumatic Rebarcut\\.venv\\Scripts\\python.exe",
    "project_root": "M:\\Axumatic Rebarcut",
    "time_budget_s": 30,
    "ok": true,
    "executed": true,
    "python": "3.12.4",
    "ortools": "9.15.6755",
    "solvers": { "glop": true, "scip": true, "cbc": true },
    "detail": "Python 3.12.4 with OR-Tools 9.15.6755 (glop/scip/cbc)"
  },
  "database": {
    "dsn": "mysql:host=127.0.0.1;port=3306;dbname=axumatic_rebarcut",
    "ok": true,
    "server": "10.4.28-MariaDB"
  },
  "limits": { "max_upload_bytes": 10485760, "max_rows": 20000 }
}
```

Reading it correctly:

| Field | Meaning |
|---|---|
| `engine.executed` | `true` only when the API actually started `optimizer/health_probe.py` through `proc_open`. `false` means the check fell back to "does the interpreter file exist" — never treat that as engine health. |
| `engine.ok` | `true` when the probe started Python **and** imported OR-Tools **and** GLOP is available. |
| `engine.detail` | Operator-facing sentence naming the failure (`ModuleNotFoundError: No module named 'ortools'`, `The environment probe timed out`, …). Safe to show in the UI: it is built from fixed text plus an excerpt of the probe's own output, never a stack trace. |
| `database.ok` | A real `SELECT 1`, not a config check. `error` is present when it is `false`. |
| `queue` | Deliberately absent: there is no queue and no worker (ADR-0002). A request either produces a plan or fails. |
| `correlation_id` | Present on error envelopes; the health endpoint returns data, not an error envelope, unless the whole app fails. |

The UI calls this on load and on demand — never on a timer, because each call
spawns a process.

### 2.7 HTML routes

The front controller also serves the interface, so one entry point handles both
a browser and a fetch:

| Route | Response |
|---|---|
| `GET /` | the product page (built bundle `public/assets/index.html`) |
| `GET /app`, `GET /app/{section}` | the workspace shell — same bundle, routed client-side |
| `GET /api` | JSON index of the machine-readable endpoints |
| `GET /api/*` | JSON envelopes as documented above |

If the bundle has not been built, `/` returns 200 with a self-contained
instruction page (`npm run build`) rather than a blank document — see
`App\Http\Html`. HTML responses carry `Cache-Control: no-store`; the hashed
bundle files are immutable and cached for a year.

---

## 3. Status state machine

```mermaid
stateDiagram-v2
  [*] --> queued
  queued --> running : lock acquired
  queued --> failed : E3002 lock busy (returned, not stored)
  running --> succeeded : result validated
  running --> failed : E3003 deadline / E3004 invalid / E3005 engine
  succeeded --> [*]
  failed --> [*]
```

MVP runs the solve synchronously inside the request, so `queued`/`running` are
transient. The states exist now because a future queue (only if the hosting test
forces it) must not require an API change.

---

## 4. PHP ↔ Python job contract (`schema: 1`)

### 4.1 Invocation

```
{venv_python} -m optimizer.cli --job {job_path} --out {result_path} [--time-budget 30] [--debug]
```

* argv array, no shell; absolute paths; `cwd` = project root; explicit `env`.
* `--job` / `--out` accept `-` for stdin/stdout, but **PHP always uses files**.
* Result is written to a temp file and `os.replace`d — a reader never sees a
  partial file.

### 4.2 Job payload

```json
{
  "schema": 1,
  "stock_len_mm": 12000,
  "kerf_mm": 5,
  "trim_mm": 20,
  "min_reusable_offcut_mm": 1000,
  "groups": [
    {"diameter": 16, "grade": "B500BWR",
     "lengths": [1200, 2400, 3600, 4800],
     "quantities": [40, 30, 20, 15]}
  ]
}
```

Validation (exit `2` on failure, with a field-specific message):
`stock_len_mm` positive integer; at least one group; `lengths`/`quantities`
equal-length positive integer arrays; **each `length + kerf ≤ stock − trim`**.

### 4.3 Result payload

```json
{"ok": true,
 "result": {
   "groups": [
     {"diameter": 16, "grade": "B500BWR",
      "bars_used": 25, "total_pieces": 105,
      "useful_mm": 264000, "kerf_loss_mm": 525, "trim_loss_mm": 500,
      "reusable_offcut_mm": 34975, "scrap_mm": 0,
      "total_consumption_mm": 300000,
      "utilisation_pct": 88.0, "waste_pct": 0.34,
      "lower_bound_bars": 25, "lp_bound": 24.4444,
      "optimality": "PROVEN_OPTIMAL", "gap_pct": 0.0,
      "solver": "column-generation (ortools 9.15.6755)",
      "runtime_s": 0.026, "patterns_generated": 24,
      "cg_iterations": 3, "converged": true, "error": null,
      "bars": [
        {"pieces_mm": [4800, 4800], "remainder_mm": 2370,
         "reusable": true, "utilisation_pct": 80.0}
      ]}
   ],
   "totals": {"bars_used": 40, "useful_mm": 430500, "kerf_loss_mm": 1150,
              "trim_loss_mm": 800, "reusable_offcut_mm": 45120,
              "scrap_mm": 2430, "total_consumption_mm": 480000,
              "utilisation_pct": 89.69, "waste_pct": 0.91}}}
```

Failure: `{"ok": false, "error": "message"}` — no traceback unless `--debug`
(never in production).

### 4.4 Exit codes

| Code | Meaning | PHP behaviour |
|---|---|---|
| `0` | result written; check `ok` | validate and store, or reject with `E3004` if `ok=false` |
| `2` | invalid job (geometry/empties) | surface the message as `E3001`, do not retry |
| `3` | reserved (solver degrades instead of failing) | treat as internal error if ever seen |
| `4` | internal error | `E3004`/`E3005`, log correlation id, no retry |
| other | crash / killed / not found | `E3005`, check interpreter path |

### 4.5 Compatibility rule

The result carries no schema version of its own; the job does. If a result field
is missing, PHP fails validation (`E3004`) rather than defaulting. When the job
schema changes, bump `schema` and teach PHP to reject unknown versions — old
stored results are never re-read through new code.

---

## 5. Planned but not built

| Endpoint | When | Why it is listed now |
|---|---|---|
| `GET /api/optimisations` (history list) | MVP polish | users will re-print last week's plan |
| `POST /api/optimisations/{id}/compare` | V1 | stock-length comparison |
| `DELETE /api/uploads/{id}` | MVP polish | storage hygiene |
| `POST /api/offcuts` (inventory) | V2 | offcut reuse across jobs |
| `POST /api/imports/bvbs` | V2 | BVBS format |

---

## 6. Bar Bending Schedule reader (`optimizer.bbs`) — implemented

The reader is the import half of the pipeline. PHP starts it the same way it
starts the solver (argv array, `proc_open`, hard deadline) and treats its output
as untrusted input: `app/Import/RowValidator.php` re-checks every value before a
row can be optimised.

### 6.1 Invocation

```
python3 -m optimizer.bbs inspect --file S.xlsx [--out -]
python3 -m optimizer.bbs parse   --file S.xlsx --sheet 0 \
        [--map length_mm=6,quantity=5] [--grade B500BWR] \
        [--length-unit mm|cm|m] [--out -]
```

Exit codes: `0` ok, `2` the file could not be read (unreadable, unsupported
type), `3` nothing that looks like a schedule was found, `4` internal error.
Both subcommands print one JSON object; `--out` writes it atomically like the
solver does.

### 6.2 `inspect` response

Describes the whole workbook so the mapping screen can offer a sheet picker
without parsing anything:

```json
{
  "ok": true,
  "format": "xlsx",
  "sheets": [{
    "index": 0,
    "name": "Reinforcement Schedule",
    "detected_rows": 12,
    "header": {
      "row_index": 2,
      "columns": {"member_ref": 0, "notes": 2, "diameter_mm": 3,
                  "spacing_mm": 4, "quantity": 5, "length_mm": 6},
      "headers": ["Footing ID", "Mat", "Direction", "Dia (mm)", "Spacing (mm)",
                  "No. of Bars", "Cutting Length (mm)", "Total Length (m)", "Weight (kg)"],
      "missing": [],
      "score": 15.0
    },
    "sample_rows": [["F1", "Bottom", "X", "12", "150", "16", "2350", "", ""]]
  }]
}
```

`row_index` is zero-based. `missing` lists required fields that were not found —
an empty list means the sheet can be parsed without asking the user anything.

### 6.3 `parse` response

```json
{
  "ok": true,
  "sheet": {"index": 0, "name": "Reinforcement Schedule"},
  "header": {"row_index": 2, "columns": {"…": 0}, "headers": ["…"]},
  "units": {"length": "mm"},
  "rows": [{
    "source_row": 4,
    "bar_mark": "",
    "member_ref": "F1",
    "diameter_mm": 12,
    "length_mm": 2350,
    "quantity": 16,
    "grade": "B500BWR",
    "spacing_mm": 150,
    "notes": "X",
    "raw": {"Footing ID": "F1", "Dia (mm)": "12"},
    "problems": []
  }],
  "stats": {"rows": 8, "clean": 8, "with_problems": 0,
            "pieces": 104, "pieces_flagged": 0, "total_length_mm": 261180}
}
```

Rules the reader follows, and why:

| Rule | Reason |
|---|---|
| Header row is the best-scoring text row in the first 25 | schedules have titles, notes and merged banners above the header |
| Unknown fields are dropped, never invented | PHP maps only the fields it knows (`FIELD_ALIASES`) |
| A unit in the header (`Cutting Length (m)`) beats the CLI default | the engineer already said what the column is in |
| A cell that cannot be read becomes a `problems` entry, not an exception | one bad cell must not lose the other 800 rows |
| A number that would exceed 25 m in its stated unit is refused (`too_large`) | 2,950 in a metre column is a unit error, not a 2.95 km bar |
| Rows after `TOTAL`/`GRAND TOTAL` are not data | the footer is not a piece |
| `pieces` counts only rows without problems | the operator is told what is importable |

Problem codes (machine-readable; the wording is PHP's, via `ErrorCatalog`):
`empty`, `not_a_number`, `not_positive`, `too_large`, `not_a_whole_number`.
File-level codes: `unreadable_workbook` → `E1003`, `unsupported_format` → `E1001`,
`no_header` → `E2001`, `missing_columns`/`bad_mapping` → `E2002`.

### 6.4 From rows to a bar count

`app/Job/OptimisationService` runs the whole chain:

```
python -m optimizer.bbs parse → RowValidator → JobBuilder → job JSON → solver → ResultValidator → PlanSummary
```

For the customer's fixture at 12 m stock the verified result is:

```
104 pieces → 23 bars of 12 000 mm (Ø12: 16, Ø16: 7) · 94.6 % used
```

| Stock | Bars | Ø12 | Ø16 | Utilisation | Reusable offcut | Scrap |
|---|---|---|---|---|---|---|
| 6 000 mm | 52 | 38 | 14 | 83.71 % | 42.84 m | 6.42 m |
| 9 000 mm | 36 | 26 | 10 | 80.61 % | 61.58 m | 0.00 m |
| 12 000 mm | 23 | 16 | 7 | 94.63 % | 10.90 m | 2.94 m |
| 15 000 mm | 19 | 13 | 6 | 91.64 % | 12.54 m | 10.38 m |

All four are `PROVEN_OPTIMAL` per group. `PlanSummary::answer()` is the string the
UI shows; `purchase` carries `{stock_len_mm, bars}` so a future "compare stock
lengths" screen needs no new endpoint.

### 6.5 How PHP refuses a plan

`ResultValidator` rebuilds every group total from `bars[].pieces_mm` and rejects
(`E3004`) unless: each bar's remainder equals `stock − trim − Σ(pieces) − kerf × n`,
the reusable flag matches the minimum offcut, `useful + kerf + trim + reusable +
scrap == bars × stock`, every demanded length (and no other) was cut,
`optimality` is a known label, `PROVEN_OPTIMAL` implies `bars == lower_bound`,
and the engine's own totals agree with the recomputation.
