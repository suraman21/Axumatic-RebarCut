# Data model — Axumatic RebarCut

MariaDB 10.4+ (11.4 is a supported target), InnoDB, `utf8mb4_unicode_ci`. All lengths are **integer
millimetres** (`INT UNSIGNED`); percentages are `DECIMAL(6,2)`; money, if added
later, is `DECIMAL(18,2)` and never `FLOAT`.

Two rules dominate this schema:

* **I10 — optimisations are immutable snapshots.** A new parameter or mapping
  creates a new optimisation. Nothing edits stored results.
* **I7 — every cut is traceable** to a source workbook row and its original bar
  mark, through the whole chain below.

---

## 1. Provenance chain

```
uploads ──< sheets
   │           │
   └──< mapping_versions ──< bbs_rows (raw + normalised, bar mark preserved)
                                   │
optimisations ──< optimisation_groups ──< cutting_patterns
                        │                       │
                        └──< bars ──< bar_pieces ┘
                                    │
                                    └── references bbs_rows.id  ← traceability
```

`bar_pieces` is what makes an export auditable: each physical cut knows which
scheduled bar mark it satisfies.

---

## 2. Entity-relationship diagram

```mermaid
erDiagram
  users ||--o{ uploads : owns
  users ||--o{ auth_identities : authenticates_with
  uploads ||--o{ sheets : contains
  uploads ||--o{ mapping_versions : has
  mapping_versions ||--o{ bbs_rows : normalises
  sheets ||--o{ bbs_rows : sources
  uploads ||--o{ optimisations : optimises
  mapping_versions ||--o{ optimisations : uses
  optimisations ||--o{ optimisation_groups : splits_into
  optimisation_groups ||--o{ cutting_patterns : generates
  cutting_patterns ||--o{ bars : instantiates
  bars ||--o{ bar_pieces : composed_of
  bbs_rows ||--o{ bar_pieces : fulfilled_by
```

---

## 3. Tables

### 3.1 `users`

| Column | Type | Notes |
|---|---|---|
| `id` | `BINARY(16)` PK | UUIDv4 |
| `email` | `VARCHAR(190)` UNIQUE NULL | optional profile email; never used for automatic account linking |
| `password_hash` | `VARCHAR(255)` NULL | local password accounts only; externally managed users have NULL |
| `email_verified_at` | `DATETIME` NULL | additive Laravel verification metadata from migration `0005`; null until verified |
| `role` | `ENUM('admin','member')` | backend role; defaults to `member` |
| `created_at`, `updated_at` | `DATETIME` | UTC |

The internal `users.id` UUID is the permanent application identity. Clerk (or a
future PHP provider) is represented by `auth_identities`, not by this primary
key. Ownership and permission checks always compare internal UUIDs. Laravel
session and Passport token subjects use the canonical UUID string; the user
provider converts it back to the same 16 bytes for database lookups. Passport's
token/auth-code query adapter also converts canonical `user_id` bindings, while
JSON serialization exposes canonical UUIDs rather than binary values. The
Laravel user model opts into the same query adapter for `id` and `user_id`, so
canonical user lookups do not bypass the binary representation; token and
client primary keys remain unchanged.

Migration `0005` adds only `email_verified_at` to `users`; it does not change
existing IDs, nullable email/password storage, roles, or ownership keys.

### 3.2 `uploads`

| Column | Type | Notes |
|---|---|---|
| `id` | `BINARY(16)` PK | |
| `user_id` | `BINARY(16)` FK | |
| `original_name` | `VARCHAR(255)` | display only, never a path |
| `stored_path` | `VARCHAR(512)` | under `storage/uploads/`, server-generated |
| `sha256` | `CHAR(64)` | dedupe + reproducibility |
| `size_bytes` | `INT UNSIGNED` | |
| `mime` | `VARCHAR(100)` | detected, not trusted from client |
| `status` | `ENUM('uploaded','parsed','failed')` | |
| `parse_ms` | `INT UNSIGNED` | observability budget check |
| `created_at` | `DATETIME` | |

Index: `(user_id, created_at)`, `(sha256)`.

### 3.3 `sheets`

| Column | Type | Notes |
|---|---|---|
| `id` | `BINARY(16)` PK | |
| `upload_id` | FK → `uploads` | |
| `name` | `VARCHAR(120)` | workbook sheet name |
| `sheet_index` | `SMALLINT UNSIGNED` | |
| `header_row` | `INT UNSIGNED NULL` | 1-based; null if not detected |
| `row_count` | `INT UNSIGNED` | data rows |
| `selected` | `TINYINT(1)` | user may exclude sheets |

### 3.4 `mapping_versions`

Immutable once written; a correction creates version *n+1*.

| Column | Type | Notes |
|---|---|---|
| `id` | `BINARY(16)` PK | |
| `upload_id` | FK | |
| `version` | `INT UNSIGNED` | 1,2,3… unique per upload |
| `columns` | `JSON` | `{"bar_mark":2,"diameter":3,"length":4,"quantity":5,"grade":null,…}` column indexes per role |
| `units` | `JSON` | `{"length":"mm","quantity":"count"}` |
| `created_by` | FK → `users` | |
| `created_at` | `DATETIME` | |

Unique: `(upload_id, version)`.

### 3.5 `bbs_rows`

The normalised schedule. Raw values are kept so a mapping error is auditable.

| Column | Type | Notes |
|---|---|---|
| `id` | `BINARY(16)` PK | referenced by `bar_pieces` |
| `upload_id`, `sheet_id`, `mapping_version_id` | FK | |
| `source_row` | `INT UNSIGNED` | 1-based row in the sheet |
| `bar_mark` | `VARCHAR(64)` | **preserved verbatim** (I7) |
| `diameter_mm` | `SMALLINT UNSIGNED NULL` | null if not mapped |
| `grade` | `VARCHAR(32) NULL` | normalised to allowlist or kept raw |
| `length_mm` | `INT UNSIGNED` | imported as-is (I6) |
| `quantity` | `INT UNSIGNED` | pieces required |
| `member_ref` | `VARCHAR(120) NULL` | beam/column/slab reference |
| `notes` | `VARCHAR(255) NULL` | |
| `status` | `ENUM('valid','warning','error','excluded')` | |
| `error_code` | `VARCHAR(16) NULL` | e.g. `E2003` detail |
| `raw` | `JSON` | the source cells as strings |

Indexes: `(upload_id, mapping_version_id, status)`, `(upload_id, bar_mark)`.

Rule: an invalid row never becomes a `valid` row by coercion. It is either fixed
in a new mapping version or explicitly `excluded` by the user, and either way
the report states how many rows were excluded.

### 3.6 `optimisations`

| Column | Type | Notes |
|---|---|---|
| `id` | `BINARY(16)` PK | |
| `upload_id`, `mapping_version_id` | FK | |
| `params` | `JSON` | stock, kerf, trim, min offcut, included sheets |
| `params_hash` | `CHAR(64)` | hash of params + mapping version + upload hash |
| `status` | `ENUM('queued','running','succeeded','failed')` | |
| `error_code` | `VARCHAR(16) NULL` | §7 taxonomy |
| `exit_code` | `TINYINT NULL` | CLI exit code |
| `parse_ms`, `solve_ms`, `total_ms` | `INT UNSIGNED` | budgets |
| `result_bytes` | `INT UNSIGNED` | size guard |
| `engine` | `VARCHAR(64)` | e.g. `column-generation (ortools 9.15.6755)` or `heuristic-bfd` |
| `git_commit` | `CHAR(40)` | which build produced it |
| `created_at`, `finished_at` | `DATETIME` | |

Unique: `(params_hash)` is **not** unique — it is the idempotency lookup key,
and a user may legitimately re-run identical parameters later. Idempotency is
applied at the API layer (return the most recent matching success within N
minutes) rather than by a DB constraint.

### 3.7 `optimisation_groups`

One row per (diameter, grade) — mirrors the solver's group output exactly.

| Column | Type | Notes |
|---|---|---|
| `id` | `BINARY(16)` PK | |
| `optimisation_id` | FK | |
| `diameter_mm`, `grade` | | group key (I8) |
| `stock_len_mm`, `kerf_mm`, `trim_mm`, `min_reusable_mm` | | echo of params for immutability |
| `bars_used`, `total_pieces` | `INT UNSIGNED` | |
| `useful_mm`, `kerf_loss_mm`, `trim_loss_mm`, `reusable_offcut_mm`, `scrap_mm`, `total_consumption_mm` | `BIGINT UNSIGNED` | four categories kept separate (I3) |
| `utilisation_pct`, `waste_pct` | `DECIMAL(6,2)` | |
| `lower_bound_bars` | `INT UNSIGNED` | `ceil(lp_bound)` |
| `lp_bound` | `DECIMAL(18,6) NULL` | |
| `optimality` | `ENUM('PROVEN_OPTIMAL','BEST_FOUND','FEASIBLE')` | I4 |
| `gap_pct` | `DECIMAL(6,2) NULL` | I5 |
| `solver`, `runtime_ms`, `patterns_count`, `cg_iterations`, `converged` | | solver self-report |

DB-level guard: a `CHECK` that `optimality <> 'PROVEN_OPTIMAL' OR bars_used = lower_bound_bars`
is *not* used, because MariaDB would reject legitimate near-miss data; instead
the API validator and a test enforce I4. (Recorded here so nobody "adds" the
constraint later and breaks a real case.)

### 3.8 `cutting_patterns`

| Column | Type | Notes |
|---|---|---|
| `id` | `BINARY(16)` PK | |
| `group_id` | FK | |
| `signature` | `VARCHAR(255)` | canonical `length:count` list, for dedupe and display |
| `pieces` | `JSON` | `{"1200":2,"2400":1}` grouped representation |
| `multiplicity` | `INT UNSIGNED` | how many bars follow this pattern |
| `useful_mm`, `remainder_mm` | `INT UNSIGNED` | |
| `remainder_class` | `ENUM('reusable','scrap')` | |

### 3.9 `bars` and `bar_pieces`

Per-physical-bar records, needed for cut lists and traceability.

| `bars` column | Type | Notes |
|---|---|---|
| `id` | `BINARY(16)` PK | |
| `group_id` | FK | |
| `bar_index` | `INT UNSIGNED` | 1..n, stable order for printing |
| `pattern_id` | FK → `cutting_patterns` | |
| `useful_mm`, `kerf_mm`, `trim_mm`, `remainder_mm` | `INT UNSIGNED` | per-bar reconciliation |
| `remainder_class` | `ENUM('reusable','scrap')` | |

| `bar_pieces` column | Type | Notes |
|---|---|---|
| `id` | `BIGINT UNSIGNED` PK | |
| `bar_id` | FK | |
| `ordinal` | `SMALLINT UNSIGNED` | cut order within the bar |
| `length_mm` | `INT UNSIGNED` | |
| `bbs_row_id` | FK → `bbs_rows` | **the traceability link** |

Storage note: a 10,000-piece job produces 10,000 `bar_pieces` rows. Acceptable
in MariaDB; if it becomes a hotspot, patterns can be stored as JSON and pieces
derived — but `bbs_row_id` linkage must survive, since it is I7.

### 3.10 `account_locks`

Advisory lock, one row per key, no daemon required.

| Column | Type | Notes |
|---|---|---|
| `lock_key` | `VARCHAR(64)` PK | e.g. `optimise:{user_id}` |
| `owner_token` | `CHAR(36)` | request token |
| `acquired_at`, `expires_at` | `DATETIME` | TTL 120 s, so a crashed request self-heals |

### 3.11 `settings`

Per-account defaults: kerf, trim, min reusable offcut, stock lengths offered,
diameter/grade allowlists, report options (weight display, page layout).
`JSON` value column, keyed by name, versioned by `updated_at`.

### 3.12 `auth_identities`

Provider-specific external references, added by forward-only migration
`0004_authentication.sql`. The `user_id` foreign key is always the internal
`users.id` UUID; `external_id` is never used as a project or ownership key.

| Column | Type | Notes |
|---|---|---|
| `id` | `BINARY(16)` PK | internal identity-row UUID |
| `user_id` | `BINARY(16)` FK → `users` | permanent RebarCut user UUID; cascades on user deletion |
| `provider` | `VARCHAR(32)` ASCII, case-sensitive | e.g. `clerk`; allows a future PHP provider |
| `external_id` | `VARBINARY(191)` | exact verified provider-subject bytes, such as Clerk `sub`; case-sensitive and index-safe |
| `created_at` | `DATETIME` | UTC |

Unique keys are `(provider, external_id)` and `(user_id, provider)`. Email is
not a linking key: a matching email cannot silently attach a Clerk identity to
an existing local account. The current file-backed schedules store the same
internal UUID in their record metadata; the MariaDB relationships remain
`uploads.user_id` and `mapping_versions.created_by`.

### 3.13 Laravel authentication support tables

Migration `0005_laravel_auth_compatibility.sql` adds `password_reset_tokens`
and Passport's `oauth_clients`, `oauth_auth_codes`, `oauth_access_tokens`,
`oauth_refresh_tokens`, and `oauth_device_codes` tables. OAuth `user_id`
columns are `BINARY(16)` and use the existing `users.id` bytes; OAuth `client_id`
and `oauth_clients.id` are separate `CHAR(36)` Passport UUIDs. These tables do
not replace or redesign `users`, and no default Laravel users/cache/jobs
migration is part of the existing database workflow.

---

## 4. Retention and housekeeping

| Data | Retention | Mechanism |
|---|---|---|
| Original uploads | 12 months, or user deletion | nightly job *inside a web request* is forbidden; a maintenance endpoint run on demand, or hosting Cron — **Cron is not planned for MVP**, so retention is manual until V1 |
| Job files (`job.json`) | deleted after solve | PHP post-solve |
| `result.json` | kept while the optimisation row exists | same lifecycle |
| Optimisations + groups + bars + pieces | indefinite (documents) | user deletion cascades |
| Logs | 30 days | rotation by size/date |

Quota guard: before storing an upload, check free space; refuse with `E4001`
under 200 MB free rather than failing mid-write.

---

## 5. Migration convention

* Plain SQL files in `database/migrations/`: `NNNN_short_name.sql`, forward-only,
  never edited after being applied.
* Applied by `tools/migrate.php`, which records a SHA-256 per file in
  `schema_migrations` — no framework, no ORM migration magic. Re-running applies
  only what is pending; an already-applied file whose bytes changed stops the run
  and applies nothing.
* `php tools/migrate.php --status` is read-only and is part of
  `scripts\test.ps1`, so "the schema is behind" shows up as a failing suite.
* Shipped: `0001_uploads_and_schedule.sql` (users, uploads, sheets,
  mapping_versions, bbs_rows), `0002_optimisations.sql` (optimisations,
  optimisation_groups, cutting_patterns, bars, bar_pieces),
  `0003_operations.sql` (account_locks, settings),
  `0004_authentication.sql` (nullable local credentials and auth_identities),
  `0005_laravel_auth_compatibility.sql` (nullable verification metadata,
  password-reset storage, and Passport support tables).
* The DDL is written for **MariaDB 10.4** as the minimum target and therefore
  also runs on 11.4: no `utf8mb4_0900_*` collations, no 10.6+ functions, no
  `DEFAULT (expr)` tricks, integers only for every mm value.
* Every migration ships with: the DDL, a one-line purpose in its header comment,
  and a note in `STATUS.md`.
* Destructive changes (drop/rename) require an ADR and a backup step.

---

## 6. Integrity checks (run in tests and on demand)

| Check | Query intent | Failure meaning |
|---|---|---|
| Accounting identity (I1) | `useful + kerf + trim + reusable + scrap = bars × stock` per group | solver or import bug |
| Coverage (I2) | Σ `bar_pieces` per `bbs_row` = `quantity`, and no piece without a row | traceability or bundling bug |
| Optimality label (I4) | `optimality='PROVEN_OPTIMAL'` implies `bars_used = lower_bound_bars` | labelling bug |
| Immutability (I10) | no `UPDATE` path exists for result tables | architecture breach |
| Orphan cuts (I7) | every `bar_pieces.bbs_row_id` exists and belongs to the same upload | data corruption |

---

## 7. What is intentionally not stored

* Recalculated lengths, converted units or "corrected" quantities — the imported
  value is the truth (I6), and the raw cells are kept for audit.
* Rendered PDFs/XLSX (regenerated on demand from stored results, so they can
  never diverge).
* Sheet cell positions beyond `source_row` and column mapping — a pointer is
  enough to re-read the original file if ever needed.
