# API contract — Axumatic RebarCut

Three contracts live here:

1. **Browser ↔ PHP** — JSON over HTTPS. Writes are same-origin and
   `content-type: application/json`; accounts and sessions are not built yet.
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
| IDs | 32 hex characters (file store `storage/`, plan ids), opaque to the client |
| Timestamps | ISO-8601 UTC, `2026-12-28T09:15:00Z` |
| Lengths | integers, millimetres, field names end in `_mm` |
| Counts | integers, field names are plural (`bars`, `pieces`) |
| Percentages | numbers with 2 decimals (`98.48`) |
| Auth | none yet: single operator, local install. Writes are refused cross-origin (`E2008`) until accounts ship |
| Error shape | `{"error":{"code":"E2003","message":"…","details":{…},"correlation_id":"…"}}` |
| Success shape | `{"data":…}` always, success or not; failures are `{"error":…}` |
| Versioning | additive changes only; breaking changes require `/api/v2` |
| Request size | JSON bodies ≤ 256 KiB; the optimisation request carries a schedule id, never the sheet itself |

Every error code in §7 of `SYSTEM-DESIGN.md` is returned verbatim in `code`.
`message` is user-facing and translatable; `details` is machine-readable and
never contains paths or stack traces.

---

## 2. Endpoints

> **Status:** the import → optimise → plan path is implemented
> (`app/Http/SchedulesApi.php`, `public/index.php`) and covered by
> `tests/php/SchedulesApiTest.php` + `tests/php/ApiRequestTest.php`. Exports and
> settings are not built yet; they stay in §5. Everything below is the shape the
> code returns today — the envelope is `{"data":…}` on success and
> `{"error":{…}}` on failure, never both.

| Method | Path | Purpose | Status |
|---|---|---|---|
| `POST` | `/api/uploads` | upload a workbook, store it, parse it once, return sheets + preview | built |
| `GET` | `/api/uploads` | stored schedules, newest first, with `bars_needed` when a plan exists | built |
| `POST` | `/api/uploads/{id}/preview` | re-read a stored schedule (other sheet, manual mapping) | built |
| `POST` | `/api/optimisations` | run one optimisation with one stock length | built |
| `GET` | `/api/optimisations` | stored plans, newest first, optional `?upload_id=` | built |
| `GET` | `/api/optimisations/{id}` | one stored plan, including the bar-by-bar cutting list | built |
| `GET` | `/api/optimisations/{id}/export.csv` | cutting list as CSV (Excel/phone friendly) | built, §2.6 |
| `GET` | `/api/optimisations/{id}/export.xlsx` | Excel workbook: summary, bar-by-bar plan with a drawn bar, offcuts | built, §2.6 |
| `GET` | `/api/optimisations/{id}/export.pdf` | A4 cutting plan: the answer, every bar drawn, offcuts | built, §2.6 |
| `GET` | `/api/optimisations/{id}/export.pdf` | PDF cutting schedule | planned, §5 |
| `GET`/`PUT` | `/api/settings` | account defaults (kerf, trim, offcut, stock lengths) | planned, §5 |
| `GET` | `/api/health` | engine status: interpreter, OR-Tools, last probe | built, §2.7 |
| `GET` | `/api/error-catalog` | every error code with its user-facing message | built |

Writes (`POST`) are refused with `E2008` when the body is not JSON with
`content-type: application/json`, when the body exceeds 256 KiB, or when a
cross-origin page posts to the API (`Origin` host/port ≠ `Host`). Reads are
plain `GET`s.

Errors used on this path:

| Code | HTTP | When |
|---|---|---|
| `E1001` | 400 | no file, wrong extension, or not an upload the server accepted |
| `E1002` | 400 | larger than `limits.max_upload_bytes` |
| `E1005` | 404 | the schedule id is not in the workspace any more |
| `E1006` | 404 | the plan id does not exist |
| `E2005` | 422 | a requested length fits no stock bar, or the row has no length |
| `E3003` | 500 | the engine failed, timed out or wrote nothing usable |
| `E3004` | 422 | the engine's result failed verification (bar accounting, quantities) |
| `E4001` | 507 | the workspace could not be written; the envelope carries a `correlation_id` |
| `E2008` | 400 | malformed request: bad JSON, wrong type, out-of-range parameter |

### 2.1 `POST /api/uploads`

`multipart/form-data` with one field, `file` (`.xlsx`, `.xlsm`, `.csv`, or an
`.xls` that carries an OOXML/CSV payload). Server-side checks: extension, size ≤
`limits.max_upload_bytes` (10 MiB), and that PHP really received an upload.

The file is written to `storage/schedules/{id}/source.xlsx` and read once, so a
retry does not need the browser to upload again. Response `201`:

```json
{
  "data": {
    "upload": {
      "id": "2f7c9a41b0e34d6f8a1c5d0e7b9a2c33",
      "filename": "axumatic-footing-reinforcement-schedule.xlsx",
      "bytes": 6124,
      "uploaded_at": "2026-12-28T09:15:00Z",
      "sheet": { "index": 0, "name": "Reinforcement Schedule" },
      "stats": { "rows": 8, "importable_rows": 8, "flagged_rows": 0,
                 "pieces": 104, "total_length_mm": 261180, "by_diameter": [ … ] }
    },
    "format": "xlsx",
    "sheets": [
      { "index": 0, "name": "Reinforcement Schedule", "detected_rows": 8,
        "header": { "row_index": 2, "score": 15.0,
                    "columns": { "member_ref": 0, "diameter_mm": 3, "spacing_mm": 4,
                                 "quantity": 5, "length_mm": 6, "notes": 2 },
                    "headers": ["Footing ID","Mat","Direction","Dia (mm)","Spacing (mm)",
                                "No. of Bars","Cutting Length (mm)","Total Length (m)","Weight (kg)"],
                    "missing": [], "reasons": ["3/3 required columns, 6 recognised"] },
        "sample_rows": [ ["F1","Bottom","X","12","150","16","2350","",""] ] }
    ],
    "preview": { "sheet": {…}, "header": {…}, "units": {"length":"mm"},
                 "rows": [ … §2.3 … ], "summary": {…} },
    "preview_error": null
  }
}
```

An upload **succeeds even when the header row cannot be detected**: the file is
stored, `sheets[]` still lists every sheet, `preview` is `null` and
`preview_error` explains what was looked for:

```json
{ "preview_error": { "code": "E1003",
                     "detail": "No header row among the first 40 rows of sheet 'Notes': expected diameter, length and quantity columns." } }
```

The UI shows that as a form where the operator picks the sheet and the columns,
then posts §2.3. A schedule that is stored but not understood is never silently
dropped.

### 2.2 `GET /api/uploads`

```json
{
  "data": {
    "uploads": [
      { "id": "2f7c…", "filename": "…xlsx", "bytes": 6124,
        "uploaded_at": "2026-12-28T09:15:00Z",
        "sheet": { "index": 0, "name": "Reinforcement Schedule" },
        "stats": { "rows": 8, "pieces": 104, "total_length_mm": 261180, … },
        "bars_needed": 23 }
    ]
  }
}
```

`bars_needed` is `null` until a plan exists for that schedule (it is read from
the newest stored plan, not recomputed). Ordering is newest first, by whole
milliseconds, so two uploads in the same second still come back in the order
they happened.

### 2.3 `POST /api/uploads/{id}/preview`

Used to switch sheets or to supply a mapping by hand after `preview_error`.
Body (`content-type: application/json`):

```json
{
  "sheet_index": 0,
  "mapping": { "diameter_mm": 3, "length_mm": 6, "quantity": 5 },
  "default_grade": "B500BWR",
  "length_unit": "mm"
}
```

* `mapping` is optional. When present it **replaces** the detected mapping for
  the fields it names; the rest stay as detected.
* `default_grade` fills rows whose grade cell is empty.
* `length_unit` is `mm` (default), `cm` or `m`.

Response `200` — the preview plus the updated upload record:

```json
{
  "data": {
    "upload": { … },
    "preview": {
      "sheet": { "index": 0, "name": "Reinforcement Schedule" },
      "header": { … },
      "units": { "length": "mm" },
      "rows": [
        { "source_row": 4, "bar_mark": "", "member_ref": "F1",
          "diameter_mm": 12, "length_mm": 2350, "quantity": 16,
          "grade": "B500BWR", "spacing_mm": 150, "notes": "X",
          "total_length_mm": 37600, "status": "ok", "problems": [],
          "raw": { "Footing ID": "F1", "Dia (mm)": "12", … } }
      ],
      "summary": {
        "rows": 8, "importable_rows": 8, "flagged_rows": 0,
        "pieces": 104, "total_length_mm": 261180,
        "by_diameter": [
          { "diameter_mm": 12, "grade": "B500BWR", "rows": 6, "pieces": 76, "total_length_mm": 185800 },
          { "diameter_mm": 16, "grade": "B500BWR", "rows": 2, "pieces": 28, "total_length_mm": 75380 }
        ]
      }
    }
  }
}
```

`source_row` is the 1-based spreadsheet row, so the operator can look at the
cell the app is complaining about. A flagged row keeps its `problems[]` and is
excluded from `summary` and from the optimisation; nothing is deleted from the
table the operator sees.

### 2.4 `POST /api/optimisations`

One request, one plan: PHP builds the job file, starts `python -m optimizer.cli`
through `proc_open`, verifies the result and stores it under `storage/plans/`.
There is no queue and no worker (ADR-0002).

```json
{
  "upload_id": "2f7c…",
  "sheet_index": 0,
  "mapping": { "diameter_mm": 3, "length_mm": 6, "quantity": 5 },
  "default_grade": "B500BWR",
  "length_unit": "mm",
  "stock_len_mm": 12000,
  "kerf_mm": 5,
  "trim_mm": 20,
  "min_reusable_offcut_mm": 1000,
  "accept_source_rows": [4, 5, 6, 7, 8, 9, 10, 11]
}
```

`mapping`, `default_grade`, `length_unit` and `accept_source_rows` are optional;
omitting them means "as detected" / "every valid row". `accept_source_rows` lets
a screen re-run with a subset — the API re-reads the workbook, so a wrong mapping
can never leak into a plan.

Response `201` (this is the real output for the customer's workbook at 12 m):

```json
{
  "data": {
    "plan": {
      "id": "9c1e7d0b4a5f4c2e9b8d6a1f3c7e5d24",
      "upload_id": "2f7c…",
      "filename": "axumatic-footing-reinforcement-schedule.xlsx",
      "created_at": "2026-12-28T09:15:04Z",
      "stock_len_mm": 12000,
      "bars_needed": 23,
      "pieces": 104,
      "utilisation_pct": 94.63,
      "waste_pct": 1.12,
      "weight_kg": 284.3,
      "stock_weight_kg": 303.4,
      "reusable_offcut_mm": 10900,
      "scrap_mm": 2940,
      "answer": "104 pieces → 23 bars of 12 000 mm (Ø12: 16, Ø16: 7) · 94.6 % used",
      "optimality": ["PROVEN_OPTIMAL"],
      "verification": { "calculation": "checked", "optimisation": "proven",
                        "engineering_input": "not_checked" },
      "params": { "stock_len_mm": 12000, "kerf_mm": 5, "trim_mm": 20,
                  "min_reusable_offcut_mm": 1000, "sheet_index": 0,
                  "default_grade": "B500BWR", "length_unit": "mm" },
      "preview": { "rows": 8, "importable_rows": 8, "flagged_rows": 0,
                   "pieces": 104, "total_length_mm": 261180, "by_diameter": [ … ] },
      "groups": [
        { "diameter": 12, "grade": "B500BWR",
          "bars_needed": 16, "bars": [
            { "pieces_mm": [2350, 2350, 2350, 2350], "remainder_mm": 2560,
              "reusable": true, "utilisation_pct": 78.33 }
          ],
          "pieces": 76, "useful_mm": 185800,
          "kerf_loss_mm": 380, "trim_loss_mm": 320,
          "reusable_offcut_mm": 2560, "reusable_offcuts": 1,
          "scrap_mm": 2940, "total_consumption_mm": 192000,
          "utilisation_pct": 96.77, "waste_pct": 1.9,
          "lower_bound_bars": 16, "optimality": "PROVEN_OPTIMAL", "gap_pct": 0.0,
          "weight_kg": 165.2, "stock_weight_kg": 170.7 }
      ],
      "totals": { "bars_needed": 23, "pieces": 104, "useful_mm": 261180,
                  "kerf_loss_mm": 520, "trim_loss_mm": 460,
                  "reusable_offcut_mm": 10900, "reusable_offcuts": 5,
                  "scrap_mm": 2940, "total_consumption_mm": 276000,
                  "utilisation_pct": 94.63, "waste_pct": 1.12,
                  "weight_kg": 284.3, "stock_weight_kg": 303.4 },
      "fingerprint": "sha256:…"
    }
  }
}
```

Every number above is recomputed from the cutting list before the plan is
stored, and the API refuses the plan (`E3004`) when any invariant fails:

* `Σ pieces_mm + remainder_mm + trim_mm + kerf × cuts == stock_len_mm` per bar
* every demanded length is cut exactly as often as the schedule asks, and
  nothing else is cut
* `optimality == "PROVEN_OPTIMAL"` ⇒ `bars_needed == lower_bound_bars`
* `gap_pct == (bars_needed − lower_bound_bars) / bars_needed × 100`

`fingerprint` is the job fingerprint (`sha256` of the canonical job JSON), so the
same request twice is visibly the same job.

**One request, one solve.** Two guards sit in front of the engine:

* **Idempotency.** The request is canonicalised — `upload_id`, `sheet_index`,
  `mapping` (keys sorted), `default_grade`, `length_unit`, stock/kerf/trim/offcut
  and `accept_source_rows` (sorted) — and hashed. If a plan for the same
  `upload_id` and the same hash was stored within **10 minutes**, that plan is
  returned unchanged with `"reused": true`, and the engine is not started. A
  second click, or a browser retry after a slow response, therefore costs
  nothing and cannot create a duplicate in the history. A *different* question
  (6 m instead of 12 m) hashes differently and does solve again.
* **Lock.** While a solve is running, a lock file in `storage/locks/` is held for
  that upload. A second request for the same schedule at that moment gets:

```json
{"error": {"code": "E3002", "message": "Another optimisation is running. Try again shortly.",
           "details": {"detail": "Another optimisation for this schedule is already running.",
                       "retry_after_s": 15},
           "correlation_id": "…"}}
```

  HTTP `429`. `retry_after_s` is present on every `E3002`, so a client has
  something to count down instead of guessing. The lock is released in a
  `finally`, so a failed run cannot wedge the schedule; a lock file older than
  120 s is treated as abandoned (the PHP process died mid-solve) and is stolen.
  The lock key is hashed, so nothing a user types reaches a path.

**Two masses, two meanings.** `weight_kg` is the mass of the **pieces** (the
lengths actually cut). `stock_weight_kg` is the mass of the **bars bought** —
`bars × stock_len_mm × d²/162 kg per metre` — and is always larger; the
difference is the offcut and scrap already in the totals. Nominal mass, not a
weighbridge ticket.

**`verification` keeps three claims apart** (ADR-0011). `calculation` is
`"checked"` when every bar re-derived from its cut list; `optimisation` is
`"proven"` only when every diameter carries `PROVEN_OPTIMAL`, otherwise
`"best_found"`; `engineering_input` is `"not_checked"` — the cut lengths come
from the schedule as given, and bending allowances, bar shapes and the
kerf/trim are not something this service can verify.

### 2.5 `GET /api/optimisations` and `GET /api/optimisations/{id}`

The list returns `{"data":{"plans":[ … ]}}` with the summary fields only — no
`groups`, so a history screen does not download every cutting list. `?upload_id=`
filters to one schedule.

`GET /api/optimisations/{id}` returns the same object as the `201` above,
including `groups[].bars[]`. Unknown id → `E1006`.

### 2.6 Exports

**CSV — built.** `GET /api/optimisations/{id}/export.csv` →
`text/csv; charset=utf-8`, `content-disposition: attachment`. Rendered from the
stored plan only (`App\Job\PlanCsv`), so it cannot disagree with the screen:

```text
Axumatic RebarCut — cutting plan
Schedule,axumatic-footing-reinforcement-schedule.xlsx
Planned,2026-12-28T09:15:04Z
Plan id,9c1e7d0b4a5f4c2e9b8d6a1f3c7e5d24
Stock bar length (mm),12000
Stock bars required,23
Pieces,104
Steel utilisation (%),94.63
Reusable offcut (mm),10900
Scrap (mm),2940
Optimality,PROVEN_OPTIMAL

Diameter (mm),Grade,Bar,Cuts (mm),Pieces,Bar total (mm),Remainder (mm),Offcut
12,B500BWR,1,2350 + 2350 + 2350 + 2350,4,9400,2560,reusable
16,B500BWR,1,2435 + 2435 + 2435 + 2435,4,9740,2220,reusable
```

Details that matter on a shop floor: CRLF line endings, a UTF-8 BOM so Excel
renders `Ø` correctly, one line per **stock bar** in the order the optimiser
produced, and a guard against CSV formula injection (a cell that starts with
`=`, `+`, `-` or `@` gets a leading apostrophe, so a hostile filename cannot
execute). Unknown id → `E1006` as a JSON error envelope, not a broken download.

**XLSX — built.** `GET /api/optimisations/{id}/export.xlsx` →
`application/vnd.openxmlformats-officedocument.spreadsheetml.sheet`, attachment.
Written by `App\Spreadsheet\CuttingPlanWorkbook` with a dependency-free writer
(`app/Spreadsheet/Xlsx.php` + `Zip.php`): no PhpSpreadsheet, no `ext-zip`, pure
PHP, so it works on shared hosting and can be tested without a spreadsheet app.

It is written as a **report**, not as a printed spreadsheet (see
[ADR-0010](ADR/0010-workbook-is-a-report.md)): a filled header banner, the plain
answer line first, four KPI figures, then named sections with a hairline rule.
There is no autofilter and no gridlines.

| Sheet | What it is for |
|---|---|
| `Summary` | One screen (25 rows): banner, the answer, four figures (bars to buy, utilisation, reusable offcut, **steel bought** in kg), one line with the mass cut, `BARS BY DIAMETER`, `COLOUR KEY`, then three lines of small print — the material balance, the cutting rules, and what has and has not been verified |
| `Cutting plan` | One row per stock bar: bar number, the cuts in order, pieces, cut total, remainder, offcut class — and the bar drawn to scale in 48 painted cells using the same colours as the screen, with a white cut mark wherever one piece ends |
| `Patterns` | One row per distinct way a bar is cut, with how many bars use it (the saw set-ups, not the bars): repeated lengths collapsed as `2350 × 5`, used/left mm, offcut class, and a total that reconciles to the cutting plan's bar count |
| `Offcuts` | Remainders grouped by length and class, longest first, with what to keep and its metres back to the rack |

The drawing is built from `pieces_mm`, not from a summary: the cell a piece
covers is the millimetre range it occupies on the bar, so a full bar looks full.

**The same plan always exports to the same bytes.** The ZIP uses a fixed DOS
timestamp and `docProps/core.xml` is stamped with the plan's own `created_at`
rather than the moment of export, so two downloads of one stored plan are
byte-identical and can be diffed. `tools/export_check.py` builds the workbook
twice and compares the sha256 to keep that true.
Each sheet is fitted to one page wide and prints portrait, except the cutting
plan, which prints landscape; the banner rows are frozen on the cutting plan and
the Summary is the tab Excel opens. Every number is a real number (no text that
only looks like a number) and machine labels such as `PROVEN_OPTIMAL` are
translated on the page — the raw label stays in the JSON.

**PDF — built.** `GET /api/optimisations/{id}/export.pdf` →
`application/pdf`, attachment named `cutting-plan-{id}.pdf`. Written by
`App\Pdf\CuttingPlanPdf` with the app's own PDF writer
([ADR-0016](ADR/0016-a-pdf-without-dependencies.md)): no Dompdf, no
Composer, no `vendor/` — PDF 1.4, A4 portrait, the two standard Helvetica fonts
(nothing embedded), one uncompressed content stream per page.

It is the same report as the screen ([ADR-0015](ADR/0015-the-printed-plan.md)),
fitted to a printer rather than to a browser:

| Page | What is on it |
|---|---|
| 1 | The plain answer sentence, four figures (bars to buy, utilisation, reusable offcut, steel bought), the mass line, `BARS BY DIAMETER` (diameter, **grade**, bars, pieces, cut, used — six columns, six headings), `COLOUR KEY`, then the Balance / Rules / Verified small print. If any group has no grade, an amber sentence says so above the colour key ([ADR-0017](ADR/0017-a-plan-names-what-the-schedule-did-not.md)) |
| 2…n | Every stock bar as one 25 pt block: bar number, the cuts in order, pieces, cut total, remainder and offcut class, with the bar drawn to scale beside them under its diameter band |
| last | `Offcuts and scrap` grouped by diameter, longest first, with `Length / Qty / Total / Class` headings and metres as `2.56 m` — or appended to the bars page when the remaining space allows |

Each page carries a footer with the page number (`Page 2 of 3`), the plan id in
six characters and the file name. A bar block is never split across a page
break, so a strip is always read with its numbers. The 12 m fixture plan is 3
pages / 34 792 B, the 6 m plan 4 pages / 51 307 B, and a 2 000-bar schedule 73
pages / 2 113 901 B (1.6 s under php-wasm). `tools/export_pdf.php --no-grade`
renders the customer's case (no grade column) at 3 pages / 35 141 B.

Text is **WinAnsi (CP1252)**, because the standard fonts have no Unicode:
`Ø`, `·`, `—`, `×` are exact, and a character CP1252 lacks is transliterated
(`→` becomes `->`) rather than dropped. The PDF is deterministic like the
workbook — `/CreationDate` is the plan's `created_at`, never the clock — so two
downloads of one stored plan are byte-identical. `tools/pdf_check.py` re-opens
the file with pypdf and asserts the page count, A4 geometry, extractable text
with `Ø12` intact, and that the bars are actually drawn (filled rectangles).

**Printing — built.** The plan screen has a print stylesheet: the sidebar,
topbar, toolbar and toggles disappear, every folded cutting list is forced open,
each bar row is kept on one page, and the bar drawings keep their colours
(`print-color-adjust: exact`).

### 2.7 `GET /api/health`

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

### 2.8 HTML routes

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

## 3. Run states

There is no stored status column and no queue: a plan either exists (validated
and written to `storage/plans/{id}.json`) or the request failed with an error
envelope. The states below describe one request, not a database row.

```mermaid
stateDiagram-v2
  [*] --> reading : upload / preview
  reading --> failed : E1003 header or column not found
  reading --> solving : rows validated
  solving --> failed : E3003 engine failed or timed out
  solving --> verifying : result JSON parsed
  verifying --> failed : E3004 invariant broken
  verifying --> stored : plan written, 201
  stored --> [*]
  failed --> [*]
```

If a future hosting test forces a queue, the request returns `202` with the plan
id and the same `GET /api/optimisations/{id}` poll; nothing in the shapes above
has to change.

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
| `2` | invalid job (geometry/empties) | `E3001` (422) with the engine's own sentence from `{"ok":false,"error":…}`  the schedule asks for something that cannot be cut, so the operator can fix it |
| `3` | reserved (solver degrades instead of failing) | treat as internal error if ever seen |
| `4` | internal error | `E3005` (503) with the engine's message, log correlation id, no retry |
| `≥128` / `−1` | killed by a signal (OOM killer, hosting watchdog) | `E3005` with the exit code in the detail. `E3003` (504) is reserved for **our own** deadline, where "it was stopped because it took too long" is true |
| runner throws | interpreter missing, `proc_open` disabled, spawn failed | `E3005` before the engine starts; never `E4001` — a `ProcessException` is caught before the storage catch-all |

### 4.5 Compatibility rule

The result carries no schema version of its own; the job does. If a result field
is missing, PHP fails validation (`E3004`) rather than defaulting. When the job
schema changes, bump `schema` and teach PHP to reject unknown versions — old
stored results are never re-read through new code.

---

## 5. Planned but not built

| Endpoint | When | Why it is listed now |
|---|---|---|
| `GET/PUT /api/settings` | MVP polish | kerf/trim/offcut defaults are currently config, not per account |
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
