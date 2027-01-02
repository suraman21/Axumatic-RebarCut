# API contract — Axumatic RebarCut

Three contracts live here:

1. **Browser ↔ PHP** — JSON over HTTPS. JSON writes are same-origin and use
   `content-type: application/json`; workbook upload uses `multipart/form-data`.
   Clerk is the initial identity provider, but PHP verifies every protected
   request and owns the authorization decision.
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
| IDs | File-store upload/plan ids are 32 hex characters; internal user ids are canonical UUIDs. All are opaque to the client. |
| Timestamps | ISO-8601 UTC, `2026-12-28T09:15:00Z` |
| Lengths | integers, millimetres, field names end in `_mm` |
| Counts | integers, field names are plural (`bars`, `pieces`) |
| Percentages | numbers with 2 decimals (`98.48`) |
| Auth | `Authorization: Bearer <Clerk session JWT>` on protected routes. PHP verifies RS256, issuer, time claims and optional audience; ownership uses the internal user UUID, never Clerk's `sub` |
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
| `GET` | `/api/auth/me` | authenticated internal user, role and provider; no external identity in the response | built |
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
| `E1010` | 422 | the file is a cutting plan this app exported, not a schedule |
| `E2005` | 422 | a requested length fits no stock bar, or the row has no length |
| `E3003` | 500 | the engine failed, timed out or wrote nothing usable |
| `E3004` | 422 | the engine's result failed verification (bar accounting, quantities) |
| `E4001` | 507 | the workspace could not be written; the envelope carries a `correlation_id` |
| `E2008` | 400 | malformed request: bad JSON, wrong type, out-of-range parameter |
| `E1100` | 401 | no Bearer credential, or a malformed Authorization header |
| `E1101` | 401 | JWT signature, issuer, audience or time validation failed |
| `E1102` | 503 | Clerk keys or the account store are temporarily unavailable |
| `E1103` | 403 | an authenticated user attempted an operation outside their permission |
| `E1104` | 409 | a local account already uses the profile email; automatic linking is refused |

### 2.0 Authentication and the shared web/Android session

The web app and the Flutter Android client in `mobile/` use **one Clerk application**.
The browser publishable key and the native app's public configuration identify
that application; neither contains a Clerk secret key. The PHP backend does not
need a Clerk secret either: it retrieves Clerk's public JWKS over HTTPS and
verifies the token itself on every protected API request.

The web client obtains a fresh session token with Clerk's `getToken()` and sends
it as `Authorization: Bearer …`. Set `VITE_CLERK_TOKEN_TEMPLATE` to the same
session-token template name used by Flutter when a custom template is needed.
If that template adds an `aud` claim, set `CLERK_AUDIENCE` to the same value on
PHP. The audience check is optional for Clerk's default session token, but must
be configured whenever the deployment relies on it.

PHP verifies the signature and `iss`, `exp`, `nbf`/`iat` (when present), then
maps the verified `sub` through `auth_identities`. The first authenticated
request creates a permanent internal `users.id` UUID when necessary. Project
and schedule ownership, roles and permission checks use only that UUID. Clerk's
`sub` is an external reference, not a foreign key, and an email match never
automatically links two accounts.

Protected routes are `/api/auth/me`, all upload/preview/optimisation/history
routes, and all plan export routes. `/api/health`, `/api/error-catalog` and the
API index remain public. A missing or invalid token returns `E1100`/`E1101`;
frontend route guards are only a convenience, never the security boundary.

Configuration is in `.env` (see `docs/LOCAL-SETUP.md`):

```dotenv
CLERK_DOMAIN=your-instance.clerk.accounts.dev
# Or set CLERK_ISSUER and CLERK_JWKS_URL explicitly.
CLERK_AUDIENCE=
VITE_CLERK_PUBLISHABLE_KEY=pk_test_...
VITE_CLERK_TOKEN_TEMPLATE=
```

Apply `database/migrations/0004_authentication.sql` before the first protected
request. No Node.js server or background authentication service is required.
The online Flutter client's build-time settings and verification limits are in
[`mobile/README.md`](../mobile/README.md); it uses the same routes and does not
introduce a second identity or calculation service.

Profile management stays in Clerk rather than in a second RebarCut profile
store. The web `/account` page uses Clerk's `UserProfile`; the Flutter Account
tab exposes the public `ClerkUserButton` Profile action. The pinned Flutter
beta SDK does not publicly export its full profile widget, so native password
and security coverage can differ from the web and needs device verification.
Editing a Clerk profile does not change the permanent internal UUID or any
owner-filtered API rule.

### 2.1 `POST /api/uploads`

`multipart/form-data` with one field, `file` (`.xlsx`, `.xlsm`, `.csv`, or an
`.xls` that carries an OOXML/CSV payload). Server-side checks: extension, size ≤
`limits.max_upload_bytes` (10 MiB), and that PHP really received an upload.

The file is written to `storage/schedules/{id}/source.xlsx` and read **once, with
no instructions**: no sheet index and no unit are sent, so the reader chooses the
worksheet that holds the schedule and infers the unit per column and per cell.
Response `201`:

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
                 "pieces": 104, "total_length_mm": 261180, "by_diameter": [ … ],
                 "needs_attention": 1, "open_question": { … } }
    },
    "format": "xlsx",
    "best_sheet": 0,
    "sheets": [
      { "index": 0, "name": "Reinforcement Schedule", "detected_rows": 8,
        "score": 19.0, "best": true,
        "header": { "row_index": 2, "header_rows": [2], "score": 18.0,
                    "columns": { "member_ref": 0, "diameter_mm": 3, "spacing_mm": 4,
                                 "quantity": 5, "length_mm": 6, "notes": 2 },
                    "headers": ["Footing ID","Mat","Direction","Dia (mm)","Spacing (mm)",
                                "No. of Bars","Cutting Length (mm)","Total Length (m)","Weight (kg)"],
                    "missing": [], "rows": 8,
                    "reasons": ["3/3 required columns, 6 recognised"],
                    "match": { "member_ref": "exact", "length_mm": "prefix", … } },
        "tables": [ { "header_row": 2, "header_rows": [2], "rows": 8, "score": 18.0 } ],
        "sample_rows": [ ["F1","Bottom","X","12","150","16","2350","",""] ] }
    ],
    "preview": { … §2.3 … },
    "preview_error": null
  }
}
```

* `sheets[].tables` lists **every** table on the worksheet, top to bottom; a
  sheet with two schedules reports two, and both are imported.
* `score` ranks worksheets; `best` marks the one the reader picked, and
  `best_sheet` repeats it at the top level.
* `header.header_rows` has two entries when a merged group title sits above the
  column titles ("Bar | Cutting" over "Mark | Dia | Length").
* `header.match` says how each field was recognised: `exact` (the heading *is*
  a known name), `prefix` (it starts with one), `contains` (the name is in the
  heading with words in front of it), `fuzzy` (the heading is a letter or two
  from the name — "Quanity", "Daimeter"), or absent.

An upload **succeeds even when nothing can be read**: the file is stored,
`sheets[]` still lists every sheet, `preview` is `null` and `preview_error`
explains what was looked for. `context` carries the columns that *were*
recognised, so the screen can offer the exact next step:

```json
{ "preview_error": { "code": "E2002",
                     "detail": "could not find these columns: quantity; map them by hand",
                     "context": { "reader_code": "missing_columns",
                                  "missing": ["quantity"],
                                  "found": { "diameter_mm": { "column": 0, "header": "Dia" },
                                             "length_mm": { "column": 1, "header": "Cutting Length" } } } } }
```

That is the **only** case that opens the manual mapping form. Uncertainty about
units, duplicate lines or several tables is not an error — it comes back in the
preview as a note (see §2.3). A schedule that is stored but not understood is
never silently dropped.

### 2.2 `GET /api/uploads`

```json
{
  "data": {
    "uploads": [
      { "id": "2f7c…", "filename": "…xlsx", "bytes": 6124,
        "uploaded_at": "2026-12-28T09:15:00Z",
        "sheet": { "index": 0, "name": "Reinforcement Schedule" },
        "stats": { "rows": 8, "pieces": 104, "total_length_mm": 261180, … },
        "bars_needed": 23, "copies": 1, "copy_ids": ["2f7c…"] }
    ]
  }
}
```

`bars_needed` is `null` until a plan exists for that schedule (it is read from
the newest stored plan, not recomputed). Ordering is newest first, by whole
milliseconds, so two uploads in the same second still come back in the order
they happened.

**One file is one row.** Uploads are grouped by the SHA-256 of their bytes, so a
schedule imported three times — same content, any name — is one row with
`copies: 3` and every id in `copy_ids`, each still fetchable. `bars_needed` is
looked for across all the copies, because the plan may have been run on any of
them. The screen says "the same file was imported 3 times" rather than showing
three rows the operator has to guess between.

### 2.3 `POST /api/uploads/{id}/preview`

Re-reads the stored workbook. Every field is optional; an empty body `{}` means
"read it your way", which is what the screen sends after an upload.

```json
{
  "sheet_index": 0,
  "mapping": { "diameter_mm": 3, "length_mm": 6, "quantity": 5 },
  "default_grade": "B500BWR",
  "length_unit": "m",
  "dedupe": "drop",
  "incomplete": "include_rest"
}
```

* `sheet_index` — omit it and the reader keeps its own choice; send it only when
  the operator picked a worksheet.
* `mapping` — optional override for the fields it names; the rest stay as
  detected. This is the advanced path **and** the answer to "which column holds
  the diameter?": a field named here becomes `match: "confirmed"`,
  `confidence: "high"` and is no longer asked about.
* `default_grade` — fills rows whose grade cell is empty. Grading is never
  invented from a diameter.
* `length_unit` — **an answer, not a default.** Omit it and the unit is inferred
  per column and per cell; send `mm`, `cm` or `m` when the operator answered the
  unit question.
* `dedupe` — **an answer, not a default.** Omit it (or send `ask`) and bars that
  read the same on two worksheets are a question; `drop` imports the first copy
  and lists the second as skipped; `keep` counts both and says so.
* `incomplete` — **an answer, not a default.** When a block on the sheet could
  not be read, omitting it leaves `table_incomplete` a question (`check`) and the
  plan is refused; `include_rest` says "plan the rest of the schedule without
  it", which turns the note into a `warn` and stamps the plan's `coverage` with
  the block count. Nothing is ever read from that block either way.

Response `200` — the preview plus the updated upload record:

```json
{
  "data": {
    "upload": { … },
    "preview": {
      "sheet": { "index": 0, "name": "Reinforcement Schedule",
                 "auto_selected": true, "sheets_scanned": 3,
                 "sheets": [ { "index": 0, "name": "Footings", "tables": 1, "tables_read": 1,
                                "rows": 8, "selected": true },
                              { "index": 1, "name": "Beams", "tables": 1, "tables_read": 1,
                                "rows": 3, "selected": false },
                              { "index": 2, "name": "Cover", "tables": 0, "tables_read": 0,
                                "rows": 0, "selected": false } ] },
      "header": { … },
      "tables": [ { "sheet_index": 0, "sheet_name": "Footings",
                    "header_row": 2, "rows": 8, "first_data_row": 3, "last_data_row": 10,
                    "columns": { … }, "inferred": [], "segment": null,
                    "confidence": { "diameter_mm": "high", "length_mm": "high",
                                     "quantity": "high" } } ],
      "tables_incomplete": [ { "sheet_name": "Beams", "header_row": 14,
                                "missing": ["quantity"],
                                "has": ["diameter_mm", "length_mm"], "inferred": [] } ],
      "skipped": [ { "sheet": "Footings", "source_row": 12, "reason": "summary",
                      "label": "GRAND TOTAL", "text": "GRAND TOTAL 104", "value": 104 },
                    { "sheet": "Footings", "source_row": 13, "reason": "note",
                      "label": "1) Lengths are not all in the same unit.",
                      "text": "1) Lengths are not all in the same unit.", "value": null } ],
      "answers": { "mapping": {}, "dedupe": null, "length_unit": null, "incomplete": null },
      "columns": {
        "diameter_mm": { "column": 0, "header": "Item", "match": "inferred",
                         "confidence": "low", "unit": "", "table_row": 4 },
        "length_mm":   { "column": 6, "header": "Cutting Length (mm)", "match": "prefix", "unit": "mm" },
        "quantity":    { "column": 5, "header": "No. of Bars", "match": "prefix", "unit": "" }
      },
      "units": {
        "length": "mm", "unit": "mm",
        "source": "header",
        "ambiguous": false,
        "mixed": false,
        "header": "Cutting Length (mm)",
        "candidates": [],
        "samples": []
      },
      "fields": [
        { "field": "member_ref", "label": "Member / footing ID", "header": "Footing ID",
          "state": "confirmed", "note": "Read from “Footing ID”", "unit": "" },
        { "field": "diameter_mm", "label": "Diameter", "header": "Dia (mm)",
          "state": "confirmed", "note": "Read from “Dia (mm)”", "unit": "" },
        { "field": "length_mm", "label": "Cutting length", "header": "Cutting Length (mm)",
          "state": "check", "note": "Which unit is 2.45 in?", "unit": "m" },
        { "field": "bar_mark", "label": "Bar mark", "header": "",
          "state": "missing", "note": "Not in this file", "unit": "" }
      ],
      "notes": [
        { "code": "column_conflict", "kind": "columns", "state": "check",
          "field": "diameter_mm", "confidence": "low", "column": 0, "table_row": 4,
          "title": "Check the diameter column",
          "detail": "The heading “Item” does not say what the column is, and its values (Ø12, D12) look like bar diameters. The same numbers could also be a quantity, so the values alone do not decide it.",
          "question": "Which column holds the bar diameter?",
          "suggested": "0",
          "options": [ { "value": "0", "label": "“Item”", "sample": "Ø12, D12, Ø16" },
                       { "value": "5", "label": "“No. of Bars”", "sample": "64, 12, 28" } ] },
        { "code": "length_unit_ambiguous", "kind": "unit", "state": "check",
          "field": "length_mm",
          "title": "Check the cutting-length unit",
          "detail": "The heading “Cutting Length” does not name a unit, and the values are plain numbers.",
          "question": "Which unit is 2.45 in?",
          "suggested": "m",
          "options": [ { "value": "m",  "unit": "m",  "label": "metres",      "sample": "2.45 m = 2 450 mm" },
                       { "value": "mm", "unit": "mm", "label": "millimetres", "sample": "2.45 mm = 2 mm" },
                       { "value": "cm", "unit": "cm", "label": "centimetres", "sample": "2.45 cm = 24 mm" } ] },
        { "code": "duplicate_across_sheets", "kind": "sheets", "state": "check",
          "title": "2 bar lines appear on more than one worksheet",
          "detail": "The same bar lines were read from “Footings” and “Summary”.",
          "question": "Import them once, or keep both copies?",
          "suggested": "drop",
          "options": [ { "value": "drop", "label": "Import them once", "sample": "the second copy of 2 lines is listed as skipped" },
                       { "value": "keep", "label": "Keep both copies", "sample": "12 pieces counted twice" } ] }
      ],
      "duplicates": { "groups": 1, "rows": 2, "pieces": 4,
                      "details": [ { "source_rows": [5,6], "member_ref": "F1", "bar_mark": "A1",
                                     "diameter_mm": 12, "length_mm": 2350, "quantity": 4 } ] },
      "rows": [ … as before … ],
      "summary": {
        "rows": 8, "importable_rows": 8, "flagged_rows": 0,
        "pieces": 104, "total_length_mm": 261180,
        "by_diameter": [ … ],
        "needs_attention": 3,
        "open_question": { "code": "column_conflict", … }
      }
    }
  }
}
```

* `notes[]` is what needs a decision, in the operator's words. `state: "check"`
  means the plan waits for it; `state: "warn"` is something to look at that does
  not hold the plan (a block that could not be read, rows kept out of it);
  `state: "ok"` is information (several tables, headings understood from their
  values, subtotal rows skipped, repeats kept as asked). Codes:
  `column_uncertain`, `column_conflict`, `length_unit_ambiguous`,
  `duplicate_across_sheets`, `repeats_kept`, `duplicate_rows`,
  `rows_need_attention` (warn), `several_tables`, `columns_interpreted`,
  `columns_borrowed`, `summary_rows_skipped`, `note_rows_skipped`,
  `totals_agree` (ok) and `totals_disagree` (warn — the sheet's own total does
  not add up to the rows that were read),
  `table_incomplete` (check until answered, then warn). `open_question` is the first `check` note — the one
  question the screen is waiting for.
* **A question is answerable from the payload.** `notes[].options[]` carries the
  values to send back (`value`), a label for a person (`label`, e.g. the column
  heading) and `sample` (the numbers that made it a candidate). Answer a column
  question by sending `mapping: { "<field>": <column> }`; answer the repeats
  question by sending `dedupe`; the unit question by sending `length_unit`; the
  unread-block question by sending `incomplete: "include_rest"`.
* **`answers`** echoes the decisions in force — `mapping`, `dedupe`,
  `length_unit`, `incomplete` — so the next preview and the plan request can carry
  them instead of asking again. Send it back verbatim.
* `columns[field].match` is `exact` (the heading *is* the field's name),
  **`contains`** (the name appears in the heading with words around it, as in
  "Required Qty" or "Rebar Dia." — [ADR-0023](ADR/0023-a-heading-may-put-words-in-front-of-the-name.md)),
  `prefix` (the heading starts with the name), **`fuzzy`** (the heading is the
  name misspelt by a letter or two — "Quanity", "Daimeter", "Lenght" —
  [ADR-0024](ADR/0024-a-misspelt-heading-is-still-a-heading.md)), `assumed`,
  **`inferred`** — the heading did not say what the column is and the **values**
  did ([ADR-0019](ADR/0019-read-the-values-when-the-heading-is-not-a-heading.md)) —
  or **`confirmed`**, which means a person answered the question. The preview
  prints the heading it came from, not just the field. `exact`, `prefix`,
  `contains` and `fuzzy` are *stated*: the sheet named the column, so its own
  values only have to not contradict it. A fuzzy match is allowed only when no
  second field fits the heading nearly as well — two fields guessed at equally
  leave the column unmapped, which makes it a question instead of a guess.
* `columns[field].confidence` is `high`, `medium` or `low`
  ([ADR-0020](ADR/0020-confidence-questions-and-what-may-not-reach-a-plan.md)).
  **Only `high` is silent**: anything below it appears as a `check` note, so a
  plan cannot be built over an uncertain column. Confidence and `match` are
  different questions — `inferred` says *how* the column was read, `confidence`
  says *how sure* the reader is.
* `tables[]` is one entry per table read, each with its own `columns`, the fields
  it `inferred`, a `segment` (`[index, total]`) when the worksheet holds tables
  **side by side** rather than one below the other, and `sheet_index` /
  `sheet_name` so a table on the third worksheet is not mistaken for the first.
  `confidence` per required field, and `tables_incomplete[]` names a block the
  reader would not guess at — it has no diameter, cutting length or quantity
  column of its own — with the sheet it is on, what it is `missing` and what it
  `has`. **A block that cannot be read is a question, not a warning**
  ([ADR-0022](ADR/0022-a-plan-says-what-it-covers.md)): `table_incomplete`
  arrives as `check` with a `question` and the answer `include_rest`, so a plan
  over part of a schedule cannot be built — let alone look complete — until a
  person says the rest may go ahead without it. `stats.blocks_unread` counts
  them either way.
* `sheet.sheets[]` is the whole workbook: every worksheet with its `tables`,
  `tables_read` and `rows`, and which one was `selected`. A sheet with no table is
  listed with `tables_read: 0`, not omitted — a workbook that splits its bars over
  three sheets says so.
* `skipped[]` is every line of the sheet that is not a bar: `SUB TOTAL`,
  `GRAND TOTAL`, `S/Total`, `TOTAL:`, `Σ` (`reason: "summary"`), a legend printed
  inside or under a block — `1) Lengths are not all in the same unit.`
  (`reason: "note"`) — and, when the operator answered `drop`, the second copy of
  a bar read from another worksheet (`reason: "repeat"`). They are **not** rows
  and **not** errors; they are listed with their label, their sheet row, their
  sheet and the value they state, so the operator can check the import against
  them. The figures those rows state are then **checked against the rows that were
  read** (`totals`, below). A note line is recognised by being a sentence with no measurement in it,
  so it is neither a bar with three empty fields nor a question about a mistake
  the sheet did not make.
* `fields[]` is the same information per schedule field, in reading order —
  `confirmed`, `interpreted`, `check` or `missing`, with the reader's
  `confidence` beside it so a confirmed-but-unsure column still shows as such. A field the file does not
  contain is `missing` and simply not asked for: only diameter, cutting length
  and quantity are required.
* `units.source` is *how* the unit was decided: `header`, `cell` (each value
  carried its own suffix), `magnitude` (inferred from the numbers — the
  `ambiguous` case), `answer` or `default`. `samples[]` carries the readings the
  question offers, e.g. `{"raw": "2.45", "readings": {"mm": 2, "cm": 24, "m": 2450}}`.
* `totals` is the sheet's own arithmetic held against the import:
  `{pieces, length_mm, checked, agree, figures[], mismatches[]}`. Each figure is
  a total the sheet printed (`SUB TOTAL Ø12 76 pcs`) with `label`, `source_row`,
  `value`, the `diameter_mm` it belongs to, `read` (what this import counted) and
  a `state` of `agree`, `disagree` or `unchecked`. `agree` is `true` only when
  every checkable figure agreed, `false` when one did not, and **`null` when
  nothing was checkable** — a sheet with no totals, or with totals in kilograms
  and square metres, which are never treated as a wrong count. A disagreement is
  the one defect per-row validation cannot see: a block that was never read leaves
  no bad row, only a missing one. `summary.totals_agree` repeats it for screens
  that only read the summary; a plan built over a file that disagreed says so in
  its own words (`coverage.totals_agree`, `coverage.totals_expected`). When the
  same bar is read from two worksheets the check is suppressed (`agree: null`,
  with a `note`), because a de-duplicated import legitimately holds fewer pieces
  than the sheets add up to.
* `duplicates` is a report, not a filter: rows that repeat **every cell** stay in
  `rows[]`, stay in the totals, and are listed here. Rows that differ in a column
  the import ignores (a layer, a mat, a remark) are separate lines, not repeats.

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
  "dedupe": "drop",
  "accept_source_rows": [4, 5, 6, 7, 8, 9, 10, 11]
}
```

`sheet_index`, `mapping`, `default_grade`, `length_unit`, `dedupe`, `incomplete`
and `accept_source_rows` are optional; omitting them means "as detected" / "the
sheet it picked" / "every valid row". `length_unit` is the operator's **answer to
the unit question**, `mapping` the columns they **confirmed**, `dedupe`
(`drop` | `keep`) their **answer about bars repeated on two worksheets**, and
`incomplete` (`include_rest`) their **answer about a block that could not be
read** — a preview echoes all four back in `answers`, so the plan uses exactly
what is on screen. `accept_source_rows` lets a screen re-run with a subset — the API
re-reads the workbook, so a wrong mapping can never leak into a plan.

**Any open import question refuses the plan** with **`E2009` (422)**, and the
engine is not started. `message` is the question itself, so the operator sees
their own schedule's numbers rather than a generic sentence:

```json
{ "error": { "code": "E2009", "status": 422,
             "message": "Which column holds the bar diameter?",
             "details": { "detail": "Which column holds the bar diameter?" } } }
```

The same code covers the unstated unit (`"Which unit is 2.45 in?"`) and the
repeated-bars question (`"Import them once, or keep both copies?"`). Guessing
here would be a wrong cutting list with no warning, which is the one thing the
import must never do; the preview lists every question with its options, so a
screen can answer it and send the plan again in one request.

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
      "coverage": { "rows": 8, "flagged_rows": 0, "blocks_unread": 0,
                    "tables": 1, "pieces": 104,
                    "totals_agree": true, "totals_expected": null },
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

`coverage` is what the plan was built from, and it travels to every surface —
the screen, the PDF, the Excel workbook and the CSV. `blocks_unread` above zero
means the workbook held a block the reader could not read and a person chose to
plan the rest anyway ([ADR-0022](ADR/0022-a-plan-says-what-it-covers.md)):
`optimality` still says `PROVEN_OPTIMAL`, because it is proven *for the pieces in
the plan*, and `PlanText::coverageNote()` prints the sentence that stops anyone
reading it as a plan for the whole schedule.

`coverage.totals_agree` is the second half of the same promise, for a file whose
totals did not add up: `false` means the sheet printed a total the imported rows
do not account for (typically a block that was not read), and `totals_expected`
carries that figure — `{label, value, read, source_row}`. `PlanText::coverageNote()`
then prints *"the sheet says 104 pieces, and 28 could be read from it"* on the
screen, the PDF, the workbook and the CSV. `true` and `null` are not complaints:
`null` means the sheet printed nothing that could be checked.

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

It is written as a **designed spreadsheet**, not as a printed report (see
[ADR-0010](ADR/0010-workbook-is-a-report.md) and
[ADR-0031](ADR/0031-the-bars-are-drawn-and-the-grid-stays-on.md)): a filled
header banner, the plain answer line first, four KPI figures, then named sections
with a hairline rule. There is no autofilter, and Excel's gridlines stay on —
every cell also carries its own hairline box, so a table reads as a table on a
sheet that still looks like a spreadsheet.

| Sheet | What it is for |
|---|---|
| `Summary` | One screen (25 rows): banner, the answer, four figures (bars to buy, utilisation, reusable offcut, **steel bought** in kg), one line with the mass cut, `BARS BY DIAMETER`, `COLOUR KEY`, then three lines of small print — the material balance, the cutting rules, and what has and has not been verified |
| `Cutting plan` | One row per stock bar: bar number, the cuts in order, pieces, cut total, remainder, offcut class — and the bar **drawn to scale** in a single 64-character column (`xl/drawings/drawing1.xml`: one anchored rectangle per cut, a green or red tail for the offcut, a white 1.4 px edge round every shape, 8 px of padding and 15 px of height in a 25 pt row) using the same colours as the screen |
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
python3 -m optimizer.bbs parse   --file S.xlsx [--sheet N] \
        [--map length_mm=6,quantity=5] [--grade B500BWR] \
        [--length-unit mm|cm|m] [--out -]
```

`--sheet` is **optional**: without it the reader picks the worksheet that holds
the schedule. `--length-unit` is optional too, and means "the operator answered":
without it the unit is inferred per column and per cell, and a genuinely
ambiguous column is reported (not guessed) in `attention`.

Exit codes: `0` ok, `2` the file could not be read (unreadable, unsupported
type, or a required column is missing — the JSON carries `error.detail`), `3`
nothing that looks like a schedule was found, `4` internal error.
Both subcommands print one JSON object on **stdout, encoded as UTF-8 bytes**
(not the console code page — a Windows pipe is cp1252, which would turn `Ø` into
a lone `0xD8` and break `json_decode()`); `--out FILE` writes it atomically like
the solver does.

A run that prints **nothing** and exits `0` is treated as a broken invocation and
reported as such (`E1003`, *"The schedule reader printed nothing…"*), not as
unreadable JSON: that is what a missing `if __name__ == "__main__"` looks like
from PHP.

### 6.2 `inspect` response

Describes the whole workbook: every sheet, every table on it, the heading that
would be used, and which sheet the reader would pick.

```json
{
  "ok": true,
  "format": "xlsx",
  "best_sheet": 0,
  "sheets": [{
    "index": 0,
    "name": "Reinforcement Schedule",
    "detected_rows": 12,
    "score": 19.0,
    "best": true,
    "header": {
      "row_index": 2,
      "header_rows": [2],
      "columns": {"member_ref": 0, "notes": 2, "diameter_mm": 3,
                  "spacing_mm": 4, "quantity": 5, "length_mm": 6},
      "headers": ["Footing ID", "Mat", "Direction", "Dia (mm)", "Spacing (mm)",
                  "No. of Bars", "Cutting Length (mm)", "Total Length (m)", "Weight (kg)"],
      "missing": [],
      "score": 18.0,
      "rows": 8,
      "match": {"member_ref": "exact", "length_mm": "prefix"}
    },
    "tables": [{"header_row": 2, "header_rows": [2], "rows": 8, "score": 18.0}],
    "sample_rows": [["F1", "Bottom", "X", "12", "150", "16", "2350", "", ""]]
  }]
}
```

`row_index` is zero-based. `match` says how each field was recognised (`exact`,
`prefix`, `contains`, or absent when the field is not in the file). `missing` lists required
fields that were not found — an empty list means the sheet can be parsed without
asking the user anything. `tables[]` is the whole worksheet, top to bottom.

### 6.3 `parse` response

```json
{
  "ok": true,
  "sheet": {"index": 0, "name": "Reinforcement Schedule",
            "auto_selected": true, "sheets_scanned": 1},
  "header": {"row_index": 2, "header_rows": [2], "columns": {"…": 0},
             "headers": ["…"], "match": {"…": "exact"}},
  "tables": [{"header_row": 2, "rows": 8, "first_data_row": 3, "last_data_row": 10,
              "columns": {"…": {"column": 0, "header": "…", "match": "exact"}},
              "inferred": [], "segment": null}],
  "tables_incomplete": [],
  "skipped": [{"source_row": 12, "label": "TOTAL", "text": "TOTAL", "value": null}],
  "columns": {
    "diameter_mm": {"column": 3, "header": "Dia (mm)", "match": "prefix", "unit": ""},
    "length_mm":   {"column": 6, "header": "Cutting Length (mm)", "match": "prefix", "unit": "mm"}
  },
  "units": {
    "length": "mm", "unit": "mm", "source": "header",
    "ambiguous": false, "mixed": false, "header": "Cutting Length (mm)",
    "candidates": [], "samples": []
  },
  "duplicates": {"groups": 0, "rows": 0, "pieces": 0, "details": []},
  "attention": [{"kind": "tables", "code": "several_tables", "severity": "info",
                  "tables": 2, "rows": 44}],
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
  "stats": {"rows": 8, "tables": 1, "skipped": 1, "clean": 8, "with_problems": 0,
            "questions": 0, "pieces": 104, "pieces_flagged": 0,
            "total_length_mm": 261180}
}
```

`units.source` is one of `header`, `cell`, `magnitude`, `answer`, `default`.
`attention` is a list of machine codes — `length_unit_ambiguous`,
`duplicate_rows`, `rows_need_attention`, `several_tables`,
`columns_interpreted`, `columns_borrowed`, `summary_rows_skipped`,
`note_rows_skipped`, `table_incomplete` — each with a
`severity`: **`action`** (a human must resolve it: the unit, duplicates, rows with
problems, a table that could not be read) or **`info`** (how the file was read).
`stats.questions` counts only the first kind, so a workbook the reader understood
completely answers `0` even when it explains itself. PHP turns the codes into
sentences (`app/Import/ImportAttention.php`).

Rules the reader follows, and why:

| Rule | Reason |
|---|---|
| Every sheet is read; the one with the most schedule wins | a workbook's sheet 1 is often a cover sheet |
| The heading is the best-scoring text row in the first 40, alone or merged with the row below | schedules have titles, notes, merged banners and two-row headings |
| Every table on the sheet is read, top to bottom | one worksheet often holds two structures |
| A subtotal is skipped, and a run of three empty rows ends a table | a footer is not a piece, and a second table may follow one |
| A sentence with no measurement in it is a note line, not a bar | schedules explain themselves: "1) Lengths are not all in the same unit." is commentary in the diameter column, and asking the operator to fix it is a false alarm |
| A heading missing from a repeated block is taken from the block above, when the column lines up and the values agree | the second block of a schedule often repeats its heading with one name lost; the heading is in the sheet, one row up |
| A totals row is never part of a heading | "SUB TOTAL 28" above the next block is arithmetic, not a column called "28" |
| A single text cell above a heading ("FOOTING F2") names the members below it | the member is optional data, so it is a fallback, never an override |
| Unknown fields are dropped, never invented; only diameter, cutting length and quantity are required | PHP maps only the fields it knows (`FIELD_ALIASES`) |
| Headings are matched by name first, then by value: a "Size" column of 12/16/20 is a diameter, a "Size" column of 2350 is a length | real schedules do not use the words in the manual |
| A heading the values contradict is dropped and the field is looked for again | "Qty" over a column of cutting lengths is a mislabelled length, not a count |
| A required field may take a column from an optional one whose values say nothing | "Item" over `Ø12`/`D12` is the diameter, whatever the label says |
| Inference needs two supporting values and clears a per-field evidence threshold, and a constant column never counts | a spacing of 150 is not a quantity, and a grade is not the number inside it |
| A row needs one required field recognised **by a heading** before it can be a header | a title row also has data beneath it, and is still a title |
| Tables side by side on one heading row are split at the repeated required heading | the right-hand block was being read into the left-hand rows |
| A caption inside a table's rows is skipped unless a heading follows it | "FOOTING F2" starts a block; "Lap lengths to BS 8666" does not |
| A heading a letter or two from a known name is that name (`fuzzy`) | "Quanity", "Daimeter", "Lenght" are how schedules are typed |
| The typo test never runs on cells that carry numbers | "Ø12 · 6 nos" is a bar, not a heading |
| Two fields fitting one heading about equally well → no match, one question | a guess between two columns is a wrong plan |
| The sheet's own totals are checked against the rows that were read | a missing block leaves no bad row to flag |
| A total in kilograms or money is `unchecked`, never `disagree` | a weight is not a wrong count |
| Our own exported cutting plan is refused by name (`E1010`) | it lands in the same download folder as the schedules |
| Subtotal rows are skipped and listed, never flagged | they are the sheet's own arithmetic, and the plan is recalculated from rows |
| A unit in the header beats everything; a unit on the cell beats the header default | the engineer already said what the column is in |
| Bare numbers under 1 000 are reported as ambiguous, not guessed | 235 mm and 235 cm are both plausible, and the plan differs |
| A number that would exceed 25 m in its stated unit is refused (`too_large`) | 2,950 in a metre column is a unit error, not a 2.95 km bar |
| Repeated rows are reported, never removed | it may be a second pour; only the engineer can tell |
| A cell that cannot be read becomes a `problems` entry, not an exception | one bad cell must not lose the other 800 rows |
| `pieces` counts only rows without problems | the operator is told what is importable |

Problem codes (machine-readable; the wording is PHP's, via `ErrorCatalog`):
`empty`, `not_a_number`, `not_positive`, `too_large`, `not_a_whole_number`.
File-level codes: `unreadable_workbook` → `E1003`, `unsupported_format` → `E1001`,
`no_header` → `E2001`, `missing_columns`/`bad_mapping` → `E2002` (with the columns
that *were* found in `error.detail.found`), `not_a_schedule` → `E1010` (the file is
a cutting plan this app wrote; `error.detail.sheets` names its worksheets).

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
