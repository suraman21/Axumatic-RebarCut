# Axumatic RebarCut

Free, web-based reinforcement bar cutting optimisation for contractors and
fabricators. Upload a Bar Bending Schedule (Excel or CSV), get a practical
cutting plan that minimises waste, and export it as Excel or PDF.

**Status: Step 1 in progress.** The optimisation engine is implemented, tested
and benchmarked. The current work is the PC-independent Laravel 12 foundation
on PHP 8.2+ and additive schema compatibility. The current deployment target
is a **small VPS**, starting at 2 vCPU / 2 GB RAM with measured scaling
headroom; no provider is selected. Composer lockfile/vendor delivery was
generated and committed through GitHub Actions. No local PC is required. See
[ADR-0038](docs/ADR/0038-pc-independent-hosted-targets.md),
[ADR-0039](docs/ADR/0039-self-contained-composer-small-vps.md), and
[ADR-0041](docs/ADR/0041-php-8-2-laravel-12-rollback.md).

## Why this approach

* **Pattern-based optimisation, not piece-to-bin assignment.** Gilmore–Gomory
  column generation with an exact knapsack pricing subproblem. A naive
  assignment model is still unproven after 10 s on a 148-piece schedule and
  returned a plan 17% worse; the pattern solver proves optimality for the same
  schedule in 0.12 s. Reproduced by `tools/benchmark_baseline.py`.
* **Optimality is certified, never assumed.** A plan is labelled `PROVEN_OPTIMAL`
  only when the feasible bar count equals `ceil(LP lower bound)`. Otherwise it is
  `BEST_FOUND` (with the gap) or `FEASIBLE` (time budget hit). Cross-validated
  against exact MIPs on 616 random instances with zero mismatches.
* **No permanently running services.** PHP parses the schedule once, starts the
  Python optimiser on demand, stores the result, and the process exits. No
  worker, no Passenger, no Cron.
* **Honest waste accounting.** Useful steel, reusable offcuts, unusable scrap,
  kerf loss and end-trim loss are reported separately and reconciled to the
  stock consumed. They are never merged into one "wastage %".

## Repository layout

| Path | Contents |
|---|---|
| `optimizer/` | The optimisation engine (Python 3.11–3.13, OR-Tools 9.15) and its CLI contract |
| `tests/` | Correctness tests: optimality vs exact MIP, accounting invariants, validation |
| `tools/` | Benchmark harness, naive-MIP baseline, randomised validator, cPanel go/no-go probe |
| `docs/` | Technical proposal, benchmarks, research |
| `docs/benchmarks/` | Raw benchmark JSON (reproducible from fixed seeds) |

## Documentation

* **[docs/TECHNICAL-PROPOSAL.md](docs/TECHNICAL-PROPOSAL.md)** — the current plan:
  PHP→Python CLI reliability on cPanel, solver architecture and measured
  performance, hosting incompatibility register, recommended implementation,
  and the go/no-go test. Start here.
* [docs/BENCHMARKS.md](docs/BENCHMARKS.md) — measured results and how to reproduce them.
* [docs/STATUS.md](docs/STATUS.md) — where the project is right now
* [docs/README.md](docs/README.md) — documentation index (design, data model, API, ADRs, tasks)
* [CONTRIBUTING.md](CONTRIBUTING.md) — setup, standards, review checklist
* [docs/RESEARCH.md](docs/RESEARCH.md) — background research (market, theory,
  earlier hosting assessment). Superseded for decisions by the proposal.

## Quick start — available runtime or hosted target

No local PC is required. Use an available PHP/Python/Node environment for the
repository checks, or the selected small-VPS target for runtime and deployment
validation. The target-neutral guide is
**[docs/LOCAL-SETUP.md](docs/LOCAL-SETUP.md)**.

```bash
git clone <repository-url> Axumatic-RebarCut
cd Axumatic-RebarCut
cp .env.example .env                     # fill in target credentials

python3 -m venv .venv
.venv/bin/pip install --only-binary=:all: -r requirements.txt
npm ci --no-audit --no-fund
npm run build

# Version-neutral PHP 8.2+ runtime check; vendor/ is already committed:
php tools/target_check.php

# Optional verification or reinstall with Composer:
composer install --no-interaction --no-progress
composer validate --strict
```

`composer.lock` and `vendor/` are committed, so a clone or pull does not need a
separate Composer installation for PHP dependencies. Normal installs use the
lockfile; dependency updates require the explicitly dispatched Actions update.
The PowerShell scripts under `scripts/` are optional legacy tooling, not a
prerequisite for Step 1.

The whole product question — *how many 12 m bars does this schedule need?* — can
be answered from the command line before any UI is touched:

```bash
php tools/pipeline.php --file tests/fixtures/bbs/footing-schedule.xlsx
# 104 pieces → 23 bars of 12 000 mm (Ø12: 16, Ø16: 7) · 94.6 % used
php tools/pipeline.php --file mysite-schedule.xlsx --stock 6000 --json
```

It reads the workbook with the same reader and optimiser the web endpoints use,
verifies the plan bar by bar, and exits non-zero with an `E`-code if anything is
wrong. Excel Bar Bending Schedules (`.xlsx`/`.xlsm`/`.csv`) are read as they come
from site: title rows, `TOTAL` footers, `Ø12`/`T12`, `1,234`, lengths in mm/cm/m.

On a temporary available runtime, open `/` for the product page and `/app` for
the workspace; `/api/health` reports missing database or engine capabilities.
The repository front controller dispatches React and the existing `/api` routes
through Laravel 12. React and the installed Flutter client open the workspace
immediately without an account. Browser guests use a private Laravel session;
the installed app uses an opaque guest capability. Existing backend owner checks
keep each visitor's schedules and plans separate. Earlier account/Passport/Clerk
compatibility remains available for rollback, but is not required by the new
clients. This is a repository change, not a hosted deployment or browser/device
validation; `legacy/index.php` remains available for the documented operator
rollback.

The interface is React 18 + TypeScript, built by Vite into `public/assets/`
(generated, never committed). PHP serves the same bundle for `/` and `/app/*`, so
a deep link or a refresh works on shared hosting without a Node runtime:

```bash
npm ci                 # once
npm run build          # public/assets/, hashed filenames
npm run dev            # Vite on :5173, proxies /api to PHP on :8080
```

Requirements for the Laravel 12 target: PHP 8.2+ with ctype, curl, dom, fileinfo,
filter, gd, hash, mbstring, openssl, pdo, pdo_mysql, session, tokenizer, xml and
zip · Python 3.11–3.13 · Node 20/22 LTS (build-time only) · MariaDB 10.4+ or
MySQL 8. No Docker. The Actions workflow has produced and committed
`composer.lock` and `vendor/`; locked direct versions include Laravel `12.78.0`,
Fortify `1.45.0`, Passport `13.15.0`, Socialite `5.33.0`, PhpSpreadsheet `5.14.0`,
and Dompdf `3.1.6`. First run `php tools/target_check.php` in the target
environment and require its JSON `PASS` verdict; the full sequence is in
[docs/LOCAL-SETUP.md](docs/LOCAL-SETUP.md).

## Hosted-target development and deployment

The current target is a **small VPS**, starting at 2 vCPU / 2 GB RAM and scaling
only from measured need (up to 4 vCPU / 8 GB RAM). Shared hosting remains an
optional later target. Do not wait for a local PC, and do not claim the VPS is
compatible without running the probes there. The hosting probe is part of
current Step 1 readiness, not a later local-PC gate. File sessions, file cache
and synchronous queues keep the target free of Redis, daemons and a resident
queue worker. The upgrade and rollback procedure is in
[docs/LARAVEL-UPGRADE.md](docs/LARAVEL-UPGRADE.md).

## Quick start — engine only (any OS)

```bash
python3 -m venv .venv
.venv/bin/pip install --only-binary=:all: -r requirements.txt
.venv/bin/python -m unittest discover -s tests -v          # 118 tests
.venv/bin/python -m optimizer.bbs parse --file tests/fixtures/bbs/footing-schedule.xlsx
.venv/bin/python tools/validate.py --trials 200 --seed 11  # vs exact MIPs
.venv/bin/python tools/benchmark.py --instances M,L --repeat 1
.venv/bin/python -m optimizer.cli --job examples/job-example.json --out result.json
```

A job is grouped by diameter and steel grade, with integer millimetres:

```json
{"schema": 1, "stock_len_mm": 12000, "kerf_mm": 5, "trim_mm": 20,
 "min_reusable_offcut_mm": 1000,
 "groups": [{"diameter": 12, "grade": "B500BWR",
             "lengths": [1200, 2400, 3600, 4800],
             "quantities": [40, 30, 20, 15]}]}
```

## Hosting go/no-go test for the selected target

When a shared-hosting or VPS target is available, upload
`tools/hosting_check.php` and `tools/hosting_check.py` to that account, set the
token if using the web form, and open:

```
https://yourdomain/_diag/hosting_check.php?token=…&bench=1&long=1
```

It tests the ten gates that decide the architecture — most importantly whether
PHP may launch a Python child (`proc_open`), whether OR-Tools imports on the
account's Python/glibc, and whether a request survives a slow solve. Record the
JSON output, then **delete the probe**.

## Principles

Free to use · minimal recurring hosting cost · mature libraries · no unnecessary
infrastructure · built for large schedules · optimisation runs on the server, not
the user's machine · no optimality claim without mathematical verification.
