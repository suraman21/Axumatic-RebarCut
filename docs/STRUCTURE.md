# Repository structure — Axumatic RebarCut

The tree below is canonical. Directories marked *(empty, Phase 1)* exist as
placeholders with a `.gitkeep` so the shape is visible before code lands.

```
rebar/
├── app/                          shared legacy/Laravel application; Laravel 12 target requires PHP 8.2+ (PSR-4: App\)
│   ├── Http/                     routing, guest/account identity, JSON, CSRF and rate limits
│   ├── Import/                   reader client, row validation, import preview (exists, tested)
│   │   ├── BbsReader.php  PythonBbsReader.php   calls optimizer.bbs, maps error codes
│   │   ├── RowValidator.php  ScheduleRow.php  ImportPreview.php  ImportException.php
│   │   ├── ImportAttention.php   the words for an uncertain import (ADR-0018)
│   ├── Job/                      grouping, job JSON, result verification, plan summary (exists, tested)
│   │   ├── JobRequest.php  JobBuilder.php  ResultValidator.php  PlanSummary.php
│   │   ├── OptimisationService.php  reader → validate → job → solve → verify → summary
│   │   ├── PlanText.php          the words for a value the schedule did not give (ADR-0017)
│   │   └── PlanReport.php        plain-text report (tools/pipeline.php)
│   ├── Process/                  PythonRunner: proc_open, deadlines, exit codes (Phase 2)
│   ├── Auth/                     private guest capabilities + legacy/binary-UUID identity adapters
│   │   ├── GuestToken.php          opaque mobile capability → stable private owner
│   │   └── LegacyUserProvider.php  canonical UUID ↔ existing BINARY(16) lookup adapter
│   ├── Models/User.php           Laravel auth model; password_hash, binary UUID and canonical lookup compatibility
│   ├── Passport/                 Passport token/auth-code adapters + shared binary-UUID query builder
│   │   ├── BinaryUuidConverter.php  dependency-free UUID boundary conversion + tests
│   │   ├── BinaryUuidBuilder.php    Eloquent where/insert/update binding adapter
│   │   └── Concerns/                model mutator and canonical JSON serialization
│   ├── Providers/                application and authentication service registration
│   ├── Spreadsheet/              .xlsx writer (no extensions) + cutting-plan report workbook (exists, tested)
│   │   ├── Zip.php  Xlsx.php  Sheet.php  StyleBook.php  Palette.php
│   │   └── CuttingPlanWorkbook.php   Summary / Cutting plan / Patterns / Offcuts
│   ├── Storage/                  file store: schedules/{id}/, plans/{id}.json (exists, tested)
│   ├── Pdf/                      PDF writer + the printed cutting plan (exists, tested)
│   │   ├── PdfDocument.php  PdfPage.php    PDF 1.4, A4, Helvetica, WinAnsi, xref
│   │   └── CuttingPlanPdf.php    the report: answer, every bar drawn, offcuts
│   └── Support/                  DB, config, logging, locks, helpers + target requirements
├── bootstrap/autoload.php        legacy PSR-4 autoloader (works without Composer)
│   ├── app.php  providers.php    active Laravel bootstrap and providers
│   └── cache/                    framework cache placeholder
├── artisan                       Laravel console entry point (uses the committed Composer/vendor tree)
├── composer.lock                 Composer-generated exact dependency lockfile (ADR-0039)
├── vendor/                       Composer-generated locked PHP dependencies; intentionally committed
├── .github/workflows/            Actions workflow for reproducible Composer lock/vendor updates
├── routes/                       active Laravel web/api/console routes after the approved cutover
├── config/app.php                dual-mode legacy/Laravel configuration read from .env
├── config/laravel.php            versioned, framework-neutral target requirements (ADR-0041)
├── config/{auth,cache,database,filesystems,fortify,logging,mail,passport,queue,services,session}.php
│                                 Laravel runtime and legacy auth compatibility configuration
├── scripts/                      optional legacy Windows tooling (PowerShell; not a Step 1 prerequisite)
│   ├── _common.ps1  doctor.ps1  setup.ps1  serve.ps1  test.ps1
├── public/                       the ONLY web-served directory
│   ├── index.php                 Laravel front controller (HTML for SPA/auth; JSON for /api/*)
│   ├── .htaccess                 rewrite to index.php, immutable cache for hashed assets
│   └── assets/                   Vite build output (generated, git-ignored)
├── legacy/index.php              previous front controller for explicit rollback only; outside public/
├── resources/                    React + TypeScript front end (exists, built by npm)
│   ├── index.html                Vite entry (served at / and /app by PHP)
│   ├── main.tsx  App.tsx         mount + route switch (marketing vs workspace)
│   ├── pages/                    Landing.tsx, Workspace.tsx
│   ├── components/              Icons, Brand, MarketingChrome, PlanPreview, StatusChip
│   ├── api/client.ts             typed fetch of /api/health
│   ├── lib/                      history router, guest session/XSRF helpers, useHealth hook
│   ├── styles/app.css            design tokens + every component style
│   └── public/favicon.svg        copied to public/assets/ by Vite
├── mobile/                       online-first Flutter Android client (ADR-0032)
│   ├── pubspec.yaml              Flutter, HTTP, file picker and shared-preferences dependencies
│   ├── lib/api/                  HTTPS API client with opaque guest Bearer capability
│   ├── lib/screens/              upload, mapping, workspace and plan screens
│   ├── lib/app.dart              direct no-account workspace entry and API configuration
│   ├── lib/guest_token.dart      persistent random guest capability
│   ├── android/                  Android shell; local keys/properties ignored
│   └── test/                     API/request/model/guest-token contract regressions
├── optimizer/                    Python optimisation engine (exists, tested)
│   ├── __init__.py  solver.py  cli.py  health_probe.py
│   ├── bbs.py                    reads a Bar Bending Schedule (openpyxl/csv) → normalised rows
├── tools/                        developer and operations tooling (exists)
│   ├── pipeline.php              one real run: xlsx → job → engine → verified bar count
│   ├── benchmark.py  benchmark_baseline.py  validate.py
│   ├── gen_schedule.py           a 500–10 000-row BBS in the customer's layout, fixed seed
│   ├── benchmark_parse.py        cost of reading that schedule: cli wall vs parse alone
│   ├── hosting_check.php  hosting_check.py
│   ├── target_check.php          version-neutral read-only target runtime probe
│   ├── laravel13_check.php       deprecated compatibility alias; use target_check.php
│   ├── export.php                fixture → workbook (the file to open in Excel)
│   ├── export_check.py           opens that workbook with openpyxl and asserts the design
│   ├── export_pdf.php            fixture → PDF (--stock, --bars to stress the layout)
│   ├── fixture_plan.php          one solved plan from the fixtures, shared by the exporters
│   ├── pdf_check.py              opens that PDF with pypdf and asserts what a reader sees
│   ├── plan_alternatives.py      every minimum-bar plan for a group, and the offcuts each leaves
│   ├── render_workbook.py        paints a sheet into a PNG (design aid, not a renderer)
│   └── migrate.php               (Phase 1)
├── tests/
│   ├── test_solver.py            Python unit + invariant tests (exists)
│   ├── test_bbs.py               schedule-reader tests incl. the customer's own file
│   ├── test_plan_alternatives.py the enumeration agrees with the engine and with the audit
│   ├── php/                      dependency-free PHP tests (exists: run.php + *Test.php)
│   └── fixtures/bbs/             footing-schedule.xlsx + parsed/job/engine golden JSON
├── database/
│   ├── migrations/               NNNN_name.sql, forward-only; 0005 adds auth compatibility tables
│   └── seed/                     allowlists, default settings
├── docs/                         see docs/README.md for the index
│   ├── TECHNICAL-PROPOSAL.md  SYSTEM-DESIGN.md  STRUCTURE.md
│   ├── LARAVEL-UPGRADE.md     PC-independent upgrade and hosted-target runbook
│   ├── DATA-MODEL.md  API.md  TESTING.md  BENCHMARKS.md  RESEARCH.md
│   ├── AGENTS.md  STATUS.md  TASKS.md
│   ├── ADR/                      decision records, append-only
│   ├── benchmarks/               raw benchmark JSON
│   └── hosting-evidence/         raw Phase 0 probe output, dated
├── examples/job-example.json     sample job payload
├── storage/                      runtime contents NEVER committed; framework placeholders are tracked
│   ├── uploads/  jobs/  results/  logs/
│   ├── app/  framework/          Laravel file disk, sessions, cache and compiled views
├── config/                       app config (real values not committed)
├── requirements.txt              ortools==9.15.6755 (prebuilt wheels only)
├── package.json                  React 18 + Vite 5 + TypeScript (scripts: dev, build, typecheck)
├── composer.json                 Laravel 12/Fortify/Passport/Socialite requirements
├── pyproject.toml                Python lint/format/test configuration
├── .editorconfig
└── README.md
```

## Rules

### Where code goes

| You are adding… | It goes in | Never in |
|---|---|---|
| An HTTP endpoint | `app/Http/` + route table | `public/index.php` |
| Anything that reads a spreadsheet | `app/Spreadsheet/` | the endpoint |
| Anything that builds or validates a job/result | `app/Job/` | the endpoint |
| Anything that starts or supervises Python | `app/Process/` | anywhere else — one place only |
| Excel rendering | `app/Spreadsheet/` | the endpoint, and never in Python |
| PDF rendering | `app/Pdf/` | the endpoint, and never in Python |
| Optimisation mathematics | `optimizer/solver.py` | PHP or the online Flutter client |
| Flutter API transport/models/screens | `mobile/lib/` | `optimizer/` or a second backend |
| A benchmark, probe or maintenance script | `tools/` | `app/` |
| A decision | `docs/ADR/` | a commit message or chat |
| Work to be done | `docs/TASKS.md` | code comments, TODOs, issues |

### Naming

| Kind | Convention | Example |
|---|---|---|
| PHP classes | `StudlyCase.php`, one class per file, namespace matches directory | `app/Process/PythonRunner.php` |
| PHP methods/vars | `camelCase`; constants `SCREAMING_SNAKE` | `runJob()` |
| DB tables/columns | `snake_case`, plural tables, `_mm` suffix for lengths | `optimisation_groups.stock_len_mm` |
| Python modules | `snake_case`, pure functions where possible | `column_generation_solve` |
| React components | `PascalCase.tsx`; hooks `useThing.ts` | `MappingGrid.tsx` |
| API fields | `snake_case` JSON, `_mm` / `_pct` suffixes | `reusable_offcut_mm` |
| Migrations | `NNNN_short_name.sql` | `0003_add_bar_pieces.sql` |
| Tasks | `P{phase}-{nn}` | `P2-04` |

### Forbidden in this repository

* `.env`, credentials, DB passwords, probe tokens with real values.
* `storage/` contents, `node_modules/`, `.venv/`, `__pycache__/`. The explicit
  ADR-0039 exception is the Composer-generated `composer.lock` and `vendor/` tree.
* Generated assets in `public/assets/` (build output, git-ignored).
* Large binary fixtures over 1 MB — use a generator script instead.
* Any second source of truth for progress (`TODO.md`, `PROGRESS.md`, issues).

### Root-level discipline

Only these files belong at the repository root: `README.md`, `requirements.txt`,
`pyproject.toml`, `.editorconfig`, `.gitignore`, `package.json`,
`composer.json`, `composer.lock`, and the directories listed above. If a new root
file appears, justify it in `STATUS.md` or move it.

### Generated vs committed

| Generated | Committed |
|---|---|
| `public/assets/*` | `resources/` source |
| `storage/**` | `database/migrations/*.sql` |
| `docs/benchmarks/*.json` (committed — they are evidence) | — |
| `__pycache__`, `.venv` | `requirements.txt` |
| `vendor/` is Composer-generated | `composer.lock` and `vendor/` are intentionally committed under ADR-0039 |

Benchmark JSON is deliberately committed: it is the evidence behind performance
claims and must be reviewable in a diff.
