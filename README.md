# Axumatic RebarCut

Free, web-based reinforcement bar cutting optimisation for contractors and
fabricators. Upload a Bar Bending Schedule (`.xlsx`, `.xlsm`, `.csv` or `.txt`),
get a practical cutting plan that minimises waste, and export it as a designed
Excel `.xlsx` workbook or PDF. CSV is an import format, not an export format.

**Status: pre-development.** The architecture is confirmed and the optimisation
engine is implemented, tested and benchmarked. Application development starts
after the hosting go/no-go test passes (see below).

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

## Quick start — Windows PC

Development is local; hosting comes later. Full guide with expected outputs:
**[docs/LOCAL-SETUP.md](docs/LOCAL-SETUP.md)**.

```powershell
git clone <repository-url> Axumatic-RebarCut
cd Axumatic-RebarCut
Copy-Item .env.example .env
notepad .env                              # DB credentials

powershell -ExecutionPolicy Bypass -File scripts\doctor.ps1   # tools + PHP extensions
powershell -ExecutionPolicy Bypass -File scripts\setup.ps1    # venv, composer, npm build, database, migrations
powershell -ExecutionPolicy Bypass -File scripts\test.ps1     # all suites
powershell -ExecutionPolicy Bypass -File scripts\serve.ps1    # http://127.0.0.1:8080
```

The whole product question — *how many 12 m bars does this schedule need?* — can
be answered from the command line before any UI is touched:

```powershell
php tools\pipeline.php --file tests\fixtures\bbs\footing-schedule.xlsx
# 104 pieces → 23 bars of 12 000 mm (Ø12: 16, Ø16: 7) · 94.6 % used
php tools\pipeline.php --file mysite-schedule.xlsx --stock 6000 --json
```

It reads the workbook with the same reader and optimiser the web endpoints use,
verifies the plan bar by bar, and exits non-zero with an `E`-code if anything is
wrong. Bar Bending Schedules (`.xlsx`/`.xlsm`/`.csv`/`.txt`) are read as they come
from site: title rows, `TOTAL` footers, `Ø12`/`T12`, `1,234`, lengths in mm/cm/m.
The supported export deliverables are exactly one OOXML Excel workbook (`.xlsx`)
and one PDF; legacy `.xls`, `.tsv`, and CSV exports are not offered.

Then open `http://127.0.0.1:8080/` for the product page and
`http://127.0.0.1:8080/app` for the workspace. `http://127.0.0.1:8080/api/health`
reports exactly what is missing instead of failing silently.

The interface is React 18 + TypeScript, built by Vite into `public/assets/`
(generated, never committed). PHP serves the same bundle for `/` and `/app/*`, so
a deep link or a refresh works on shared hosting without a Node runtime:

```powershell
npm install            # once
npm run build          # public/assets/, hashed filenames
npm run dev            # Vite on :5173, proxies /api to PHP on :8080
```

Requirements: PHP 8.2+ with mbstring, zip, dom, gd, fileinfo, pdo_mysql ·
Python 3.12 (3.11–3.13) · Node 20/22 LTS (build-time only) · MariaDB 10.4+ or
MySQL 8 · Composer 2.7+. No Docker.

## Quick start — engine only (any OS)

```bash
python3 -m venv .venv
.venv/bin/pip install --only-binary=:all: -r requirements.txt
.venv/bin/python -m unittest discover -s tests -v          # 31 tests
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

## Hosting go/no-go test (before development)

Upload `tools/hosting_check.php` and `tools/hosting_check.py` to the cPanel
account, set the token, and open:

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
