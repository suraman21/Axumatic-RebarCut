# Axumatic RebarCut — Technical Proposal and Development Plan

**Status:** revision 6 — PHP 8.2/Laravel 12 rollback; small VPS is the current target
**Supersedes:** revision 5 on PHP/Laravel runtime and dependency rollback only; the solver and technical analysis remain useful
**Supersedes:** revision 4 on hosting-target and Composer-delivery sequencing only; the solver and technical analysis remain useful
**Supersedes:** revision 3 on development environment and hosting sequencing only; the solver and technical analysis remain useful
**Supersedes:** `docs/RESEARCH.md` (revision 1), which remains as background research
**Date:** 2026-12-28
**Scope:** evaluate on-demand PHP→Python CLI execution on shared hosting or a cheap VPS, evaluate the pattern-based solver, identify target incompatibilities, and define the benchmark and go/no-go test

---

## 0. Revision 6 — current direction (ADR-0038, ADR-0039, and ADR-0041)

The user may not have a local PC. **No Windows PC, local PHP upgrade, PowerShell
setup, or local end-to-end test is a prerequisite for Step 1.** The current
target is a **small VPS**, starting at 2 vCPU / 2 GB RAM with measured scaling
headroom up to 4 vCPU / 8 GB RAM. The provider and final size are not confirmed;
shared hosting is an optional later target. No hosted compatibility is claimed
without actual target evidence.

ADR-0039 also requires the real `composer.lock` and `vendor/` tree to be
committed, with GitHub Actions producing them under PHP 8.2. A clone or pull
therefore contains PHP dependencies, but still needs target configuration,
MariaDB, Python/OR-Tools, and the frontend build. ADR-0041 scopes the current
runtime to PHP 8.2+ with Laravel 12; earlier PHP 8.3/Laravel 13 results are
historical and do not validate this rollback.

The current Step 1 scope is P7-01–P7-06. The hosting gates in §5 are prepared
now and run against the actual VPS when access is available; they are not
deferred until after a local-PC test. The current operational procedure is
[`LARAVEL-UPGRADE.md`](LARAVEL-UPGRADE.md), and the live state is
[`STATUS.md`](STATUS.md).

The technical analysis below is retained for its solver, process, schema, and
risk evidence. Older statements about a particular existing cPanel account,
local-first sequencing, or treating a VPS only as a last resort are historical;
ADR-0038, ADR-0039, ADR-0041, and this revision's current direction take precedence.

## 1. Executive summary

**The plan is workable, and the only single point of structural failure is one hosting policy setting: whether the account's PHP may spawn a child process (`proc_open`).** Everything else in the confirmed design is supportable on the described server, and is supported by measurements already made in this repository.

| Question asked | Answer | Confidence |
|---|---|---|
| Is direct PHP→Python CLI execution reliable on cPanel? | Yes, *if* `proc_open` is available on the web-facing PHP. This is policy, not capability, and it varies by host. It must be tested in the first hour of work. | Medium until tested, high afterwards |
| Does the pattern-based solver meet the performance need? | Yes. 5,001 pieces in one diameter group solves to a **proven optimal** plan in 1.24 s median; 10,000 pieces in 2.85 s; 30 distinct lengths in 3.66 s. Peak memory 94–112 MB. | High (sandbox-measured, see §4.7) |
| Are there hosting incompatibilities to find first? | Ten gates, listed in §5. Two are potentially fatal (G1 `proc_open`, G3 OR-Tools import); the rest degrade gracefully. A single probe script tests all of them. | High |
| What is the simplest reliable implementation? | PHP page → validate+parse once with PhpSpreadsheet → write job JSON → `proc_open` the Python CLI → read result JSON → store in MariaDB → render results/exports. No worker, no Flask, no Passenger, no Cron. | High |
| Is a realistic benchmark and go/no-go test definable? | Yes: a two-hour, ten-gate test with numeric thresholds and a decision tree, run before any application code is written (§7). | High |

Two things this proposal deliberately does **not** do:

* It targets a small VPS with a 2 vCPU / 2 GB RAM starting profile; it does not introduce a resident worker or queue by default. Any escalation remains evidence-led (§7.4).
* It does not claim the sandbox numbers will hold on either target. They are the reference point the on-target test compares against, nothing more.

### What has been built to support this proposal

The solver is not a sketch. Included in this repository and passing tests:

| Path | Purpose | Size |
|---|---|---|
| `optimizer/solver.py` | Gilmore–Gomory column generation, pricing DP, near-optimal column enumeration, integer restricted master, bar-elimination repair, pure-Python fallback, waste accounting, optimality labelling | 550 lines |
| `optimizer/cli.py` | The PHP-callable CLI contract (`--job`, `--out`, exit codes, atomic result write, input validation) | 120 lines |
| `tests/test_solver.py` | Optimality vs exact MIP on small instances, accounting invariants, demand satisfaction, input validation | 123 lines |
| `tools/benchmark.py` | Deterministic, seeded benchmark harness (7 sizes, single/multi group, configurable stock) | 209 lines |
| `tools/benchmark_baseline.py` | Reproduces the piece-to-bin MIP comparison that justifies the pattern method | 116 lines |
| `tools/validate.py` | Randomised cross-validation against exact MIPs (616 trials run, 0 failures) | 126 lines |
| `tools/hosting_check.php` / `.py` | The go/no-go probe for the real cPanel account | 741 lines |
| `docs/BENCHMARKS.md`, `docs/benchmarks/*.json` | Results and raw data | — |

Reproduce with `python3 -m unittest discover -s tests` and the commands in `docs/BENCHMARKS.md`.

---

## 2. Confirmed decisions adopted

These are now fixed inputs, not options. Where a decision replaces revision 1, the change is noted.

| Area | Decision | Effect on this plan |
|---|---|---|
| Product | Axumatic RebarCut; web app; minimise waste, reduce procurement cost, practical cut plans | Scope of §6, §8 |
| Input | `.xlsx`, `.xls`, `.csv`; varied layout; multiple worksheets; variable header row; auto-detect + manual correction; bar marks preserved; lengths imported as-is | Phase 1 design (§8.2) |
| Optimisation unit | One stock length per optimisation; diameters and steel grades optimised separately | Solver called once per (diameter, grade) group (§4.4) |
| Method | Gilmore–Gomory pattern-based column generation with OR-Tools; **not** piece-to-bin assignment | Implemented and measured (§4) |
| Optimality | Claim optimality only with a certificate; otherwise report the gap and label honestly | Three-state labelling (§4.5) |
| Runtime | On-demand Python CLI per optimisation; **no** worker, Flask, Passenger or Cron | §6.1, §6.3 |
| Hosting | Small VPS is the current target; start at 2 vCPU / 2 GB RAM and scale only from measurements; provider is unconfirmed | §5, §7; ADR-0038 and ADR-0039 |
| Stack | React + TypeScript, PHP 8.2+ for the Laravel 12 target, Python `>=3.11,<3.14`, OR-Tools 9.15, MariaDB 10.4+; the `.xlsx` and PDF writers are our own (no PhpSpreadsheet, no Dompdf) | §6.2 |
| Reporting | Bars required, patterns, consumption, reusable offcuts, scrap, kerf, end trim, utilisation/waste %, Excel + PDF | §4.6, §6.6 |
| Roadmap | MVP / V1 / V2 as listed | §8.5 |
| Principles | Free software, minimal recurring cost, mature libraries, no unnecessary infrastructure, server-side optimisation, no unverified optimality claims | Throughout |

**Changed from revision 1:** the Cron + queue + resident worker design is withdrawn. Revision 1's hosting risk assessment stands, but its mitigation (background processing) is now a *later* option that may only be introduced if the on-server test shows request timeouts are unavoidable.

---

## 3. Q1 — Is direct PHP→Python CLI execution reliable on cPanel?

### 3.1 What the mechanism actually is

The web request is served by PHP (PHP-FPM under Apache via cPanel's EasyApache). Inside that request, PHP calls `proc_open()` with an **argument array** (no shell), passing the job file path and result path. Python starts, imports OR-Tools, solves, writes JSON, exits. PHP reads the JSON, validates it, stores it.

```
User → React SPA ──HTTP──> PHP endpoint (validate → parse → job.json → proc_open)
                                     │                              │
                                     │        stdout/stderr/exit code│
                                     ▼                              ▼
                            result.json ←──────── python3 -m optimizer.cli
                                     │
                                     ▼
                          MariaDB + Excel/PDF rendering
```

No listening port, no daemon, no scheduled task. If the user closes the tab mid-solve, the child finishes or is killed; nothing is left running.

### 3.2 The real constraint is hosting policy, not technology

`proc_open`, `proc_close`, `proc_get_status`, `proc_terminate` and the rest of the process-control family are commonly listed in PHP's `disable_functions` on shared platforms, because a compromised site with shell access is a shared-server liability. Evidence from provider documentation and knowledge bases is consistent:

* Typical cPanel hardening blocks `exec, passthru, shell_exec, system, proc_open, popen, pcntl_exec` — and hosting knowledge bases explicitly note that Composer, Symfony Process, WP-CLI and Laravel's scheduler-child tasks all break as a result.
* `disable_functions` is **`PHP_INI_SYSTEM`**: it cannot be changed from `.user.ini`, `.htaccess`, or `ini_set()`. On CloudLinux cPanel it *is* sometimes editable per account via **Select PHP Version → Options** (the PHP Selector), and some hosts remove entries on request; others state flatly that they will not for any account.
* **Command-line PHP often has a looser `php.ini` than the FPM pool that serves the site.** Therefore "it works over SSH" proves nothing. The test must run through the web SAPI, from the same PHP-FPM pool the application will use.
* Blocking is often partial: `proc_open` may be available while `proc_close`/`proc_get_status` are blocked, or `exec` is blocked while `proc_open` survives. The probe checks the whole family, because the implementation needs all four.

**Consequence for the proposal:** the architecture is sound and is the simplest thing that can work, but its viability is decided by one account-level setting. That setting is the first item in the go/no-go test, and it costs minutes to check. It must be checked before writing application code, because the fallback shapes are structurally different.

### 3.3 The timeout chain — the second real risk

An optimisation request passes through several independent limits. The application's target is a **median solve under 3 s and a hard cap of 30 s**, but the request path must be able to survive at least 60 s for large schedules and slow shared hardware.

| Layer | Typical shared-hosting value | Which limit it enforces | What we can do |
|---|---|---|---|
| Browser/SPA | none (our code) | user patience; we show progress | polling + cancel button |
| Apache / `mod_proxy_fcgi` read timeout | 60–300 s | connection dropped, 502/504 | keep solves well under it; keep-alive polling |
| PHP-FPM `request_terminate_timeout` | often 300 s, sometimes 60 s | worker killed | measure it; must be > our cap |
| PHP `max_execution_time` | 30 s default, up to 600 s | **CPU time of PHP itself** | `set_time_limit(180)`; note child CPU does *not* count, so the Python solve is invisible to this limit |
| `max_input_time` | 60 s | upload parsing | usually irrelevant for <10 MB uploads |
| CloudLinux LVE (CPU, EP, NPROC, PMEM, IO) | plan-dependent | throttling → apparent hangs, 508 | measure with a real solve; concurrency cap of 1–2 |
| Python solver budget | our code | hard internal wall clock | `--time-budget`, default 45 s |

Two subtleties matter and are often missed:

1. On Linux, `max_execution_time` counts **CPU time, not wall time**, and time spent in a child process does not count against PHP. So a long solve will not be killed by PHP's own timer — it will be killed by Apache/FPM/proxy timeouts or by LVE, which is why those are the ones to measure.
2. `set_time_limit()` may itself be disabled or restricted. The probe tests whether calling it actually raises the limit.

### 3.4 Reliability assessment and mitigations

| Failure mode | Likelihood on a quality shared plan | Symptom | Mitigation designed in |
|---|---|---|---|
| `proc_open` disabled | Medium (host policy) | PHP fatal "has been disabled" | Gate G1; escalation ladder §7.4 |
| Python not on `PATH` for the FPM user | Medium | `proc_open` succeeds, exit 127 | Absolute interpreter path from a venv we create, stored in config; probe reports the path |
| OR-Tools wheel will not import (glibc/ABI/python tag) | Low–Medium | `ImportError`, `undefined symbol` | Gate G3; pin `ortools==9.15.6755`; pure-Python fallback keeps the app useful (§4.8); alternate install route (older wheel, or `manylinux` variant matching glibc) |
| venv exceeds disk quota | Low–Medium | install fails, quota error | Measured 267 MB per venv; probe reports free space; one shared venv, no per-user venvs, clean `pip cache` |
| Request killed mid-solve | Medium | 502/504, spinner forever | Hard 30 s solve cap, 45 s absolute; client polls a status endpoint; result file written atomically so a killed PHP never leaves a half result |
| Two users optimise at once | Medium | LVE throttling, both slow | Session-scoped advisory lock; queue depth of 1 with 429 "busy, retry in N s"; solves are milliseconds to seconds for realistic jobs |
| Zombie process after timeout | Low | stray `python3` processes | `proc_terminate` + `proc_close` in a `finally`; probe verifies `proc_terminate` exists |
| Output deadlock on large stdout | Low | request hangs | CLI writes results to a **file**, not stdout; stderr captured separately with a size cap |
| Child inherits wrong cwd/env | Medium | relative imports fail | Absolute paths only; `cwd` set explicitly; `PYTHONPATH` set explicitly; `-m optimizer.cli` used from the project root |

**Verdict on Q1:** the mechanism is reliable in the engineering sense — it is simple, has no persistent state, fails loudly, and every failure mode above has a deterministic mitigation. Its viability reduces to the two hosting facts of §3.2 and §3.3, both measurable in under an hour, and both gated before development.

---

## 4. Q2 — Pattern-based solver architecture and performance on large BBS

### 4.1 Why not piece-to-bin assignment

Measured, reproducibly (`tools/benchmark_baseline.py`, SCIP, 10 s limit):

| Pieces (one group) | Assignment model size | Result | Pattern solver |
|---|---|---|---|
| 62 | 3,906 binaries | OPTIMAL, 0.64 s, 12 bars | 12 bars, proven, 0.25 s |
| 148 | 22,052 binaries | **FEASIBLE only after 10.02 s, 48 bars, no proof** | **40 bars, proven, 0.12 s** |
| 401 | 161,202 binaries | **no solution found in 10.14 s** | **89 bars, proven, 0.23 s** |

At 148 pieces the assignment model is still unproven after ten seconds and returns a plan 17% worse than the pattern solver's. That is the concrete justification for the confirmed decision.

### 4.2 Algorithm as implemented

For one (diameter, grade) group with `m` distinct lengths, demand `d_i`, stock `L`, kerf `k`, end trim `t`:

1. **Capacity** `C = L − t`. Each piece consumes `ℓ_i = length_i + k`.
2. **Seed columns**: one single-piece pattern per length (guarantees feasibility) plus each maximal single-type pattern.
3. **Restricted master LP** (OR-Tools GLOP):
   `min Σ x_p  s.t.  Σ_p a_ip x_p = d_i ∀i,  x_p ≥ 0`.
   Coverage is an **equality** — a plan must not over-produce (see §6 in `docs/BENCHMARKS.md` for the production bug this fixed).
4. **Pricing** (dual values `π_i` from the master): bounded knapsack
   `max Σ π_i a_i  s.t.  Σ ℓ_i a_i ≤ C,  a_i ∈ ℤ≥0`,
   solved exactly by DP over capacity. Complexity `O(C·m)` per iteration. Integer millimetres keep this cheap and exact — no floating-point capacity drift.
5. **Iterate** 3–4 until no column has dual value `> 1 + ε`. That LP optimum is the Gilmore–Gomory lower bound `z_LP`.
6. **Near-optimal column enumeration.** At a degenerate optimum many columns share the optimal dual value; adding only the single best one loses columns the integer master needs. After convergence we enumerate *all* patterns with dual value `≥ 1 − 10⁻⁶` by pruned DFS over a suffix-DP bound (capped at 4,000 columns / 10 s).
7. **Integer restricted master** over the enriched pool (SCIP, time-limited): `min Σ x_p, x_p ∈ ℤ≥0`, same equalities. This is price-and-branch.
8. **Bar-elimination repair**: take the emptiest bar, spill its pieces into the rest by best-fit, drop it if everything fits; repeat. Compare against a repaired best-fit-decreasing plan and keep whichever uses fewer bars.
9. **Certify and label** (§4.5).

Grouping is preserved end-to-end: the solver only ever sees `(length → quantity)` pairs, and every quantity maps back to the BBS bar marks it came from (§4.4).

### 4.3 Complexity and practical limits

| Cost driver | Behaviour | Practical consequence |
|---|---|---|
| Distinct lengths `m` | pricing `O(C·m)`, LP `O(m × columns)` | 30 lengths is the slow case (5.6 s at 399 pieces) |
| Piece count `n` | BFD/repair `O(n × bars)`, integer master grows | 10,000 pieces in one group is 2.9 s |
| Capacity `C` (stock in mm) | linear in pricing and enumeration DP | 12 m stock is fine; a 24 m stock doubles pricing cost |
| Column count | grows with iterations, capped at 4,000 | memory stays under ~112 MB |
| Number of groups | additive; independent subproblems | 8 groups × 500 pieces behaves like 8 small solves |

Memory measured at 47–112 MB peak RSS including interpreter and OR-Tools. That fits comfortably in a 768 MB–1 GB account allowance; it would *not* fit in a 256 MB one, which is why G7 exists.

### 4.4 Grouping, bar marks and traceability

The BBS is normalised by PHP once into groups keyed by `(diameter, steel_grade)`:

```
group 12mm/B500BWR
  length 1200 × 40   ← bar marks B12-03, B12-07, … (list of source rows)
  length 2400 × 30   ← …
```

* The solver receives `lengths[]` + `quantities[]` only — never one variable per physical piece.
* Every returned pattern is exploded back into individual cuts, each carrying its `(sheet, row, bar_mark, diameter, grade)` provenance stored in MariaDB. The results table and both exports show the original bar mark, not an internal id.
* Steel grade is part of the group key because B400 and B500 must never be mixed in one bar, even at the same diameter.
* One stock length per optimisation. If the user wants to compare 12 m against 6 m, that is two optimisation requests (cheap: 0.2–2 s) presented side by side, not a mixed-stock model.

### 4.5 Optimality labelling — the rule and its implementation

`z_LP` is a valid lower bound on the integer optimum, so `ceil(z_LP)` is the certificate target.

| Label | Condition | UI wording |
|---|---|---|
| `PROVEN_OPTIMAL` | feasible bars `= ceil(z_LP)` (or `=` a valid counting bound) | "Proven optimal — no better plan exists for this schedule and stock length." |
| `BEST_FOUND` | converged LP, feasible plan, bars `> ceil(z_LP)` | "Best plan found. It is at most *g* bars (x%) above the theoretical minimum; a better plan may exist." |
| `FEASIBLE` | time budget hit before convergence | "A valid plan, but optimality was not evaluated — the schedule was too large for the time budget." |

The gap is `(bars − ceil(z_LP)) / bars`. In the 616 cross-validation trials, every `PROVEN_OPTIMAL` claim was checked against an exact MIP and all matched; the solver also correctly declined to claim optimality on instances where the integer optimum genuinely exceeds `ceil(z_LP)`.

What we explicitly do **not** claim: that price-and-branch over a pool proves integer optimality in general. It only certifies when the plan hits the LP bound. Closing remaining gaps would require branch-and-price; that is deferred (V1 candidate, §8.5) because measured gaps on realistic schedules are zero.

### 4.6 Waste accounting (kept separate, as required)

Per bar: `stock = useful + kerf + trim + remainder`, where
`kerf = k × pieces_on_bar`, `trim = t`, `remainder = stock − useful − kerf − trim`.
Each remainder is classified `reusable` if `≥ min_reusable_offcut_mm` (default 1,000 mm), else `scrap`.

Reported separately and never merged: **useful steel, reusable offcuts, unusable scrap, kerf loss, end-trim loss, total consumption, utilisation %, waste %** where
`utilisation = useful / consumed` and `waste = (scrap + kerf + trim) / consumed` — reusable offcuts are excluded from waste and shown as a separate recoverable figure. An assertion in the solver enforces the invariant on every result; a bad result fails loudly rather than displaying wrong money.

### 4.7 Measured performance (sandbox, 2 vCPU, CPython 3.11.2, OR-Tools 9.15.6755)

Worst case is a single (diameter, grade) group, because real jobs split:

| Scenario | Pieces | Distinct lengths | Median wall | Peak RSS | Status |
|---|---|---|---|---|---|
| One group, 12 lengths | 5,001 | 12 | 1.24 s | 93 MB | proven optimal |
| One group, 12 lengths | 9,998 | 12 | 2.85 s | 94 MB | proven optimal |
| One group, 30 lengths | 4,999 | 30 | 3.66 s | 112 MB | proven optimal |
| Realistic, 4 groups | 4,996 | 33 total | 0.79 s | 81 MB | proven optimal |
| Realistic, 2 groups | 9,998 | 22 total | 1.96 s | 81 MB | proven optimal |
| 6 m stock, one group | 5,001 | 8 | 1.83 s | 49 MB | proven optimal |

Utilisation lands at 96–99% on 12 m stock and 86–96% on 6 m stock for the same
piece mix — a commercially significant difference that the app should surface
(§8.5, V1 savings calculator). Full tables and reproduction commands:
`docs/BENCHMARKS.md`.

### 4.8 Degradation strategy inside the solver

* OR-Tools missing or broken → `ImportError` is caught and a pure-Python
  best-fit-decreasing + repair plan is returned with label `FEASIBLE`. The user
  still gets a usable cutting plan; the UI states the optimiser is degraded.
  (This is also a genuine hosting fallback for G3.)
* Integer master fails or times out → heuristic plan plus an explanatory error
  field; never an empty result.
* Wall-clock budget exceeded → return the best plan so far, label `FEASIBLE`.
* Bad input (piece longer than usable stock, zero quantity, empty group) → exit
  code 2 with a field-specific message that PHP surfaces in the import preview.

---

## 5. Q3 — Hosting incompatibilities to identify before development

Ten gates. Each has a pass criterion, a detection method and a designed
mitigation. G1, G3 and G8 are the ones that can change the plan.

| # | Gate | Pass criterion | If it fails | Likelihood |
|---|---|---|---|---|
| **G1** | PHP may spawn a child (`proc_open`, `proc_close`, `proc_get_status`, `proc_terminate` all present) | all four present **and** a test child runs | blocking — see §7.4 ladder | Medium |
| **G2** | Python 3.11–3.13 executable from the web process | version confirmed, absolute path recorded | use PHP Selector / venv; else blocking | Low |
| **G3** | OR-Tools 9.15 imports; GLOP and SCIP both present | `ortools.__version__` prints, both solvers non-null | try older wheel; pure-Python fallback; else optimisation quality drops | Low–Medium |
| **G4** | `memory_limit ≥ 256M` | value, or `-1` | raise in `.user.ini`/MultiPHP INI Editor; PhpSpreadsheet needs it | Low |
| **G5** | Request survives ≥ 120 s, or is raisable in code | `set_time_limit(180)` takes effect and a 45 s child survives | shorten the budget; queue becomes necessary | Medium |
| **G6** | Upload ≥ 10 MB, POST ≥ 12 MB | values | raise in MultiPHP INI Editor; or chunk uploads | Low |
| **G7** | Subprocess memory headroom ≥ 768 MB | cgroup `memory.max` or measured solve RSS | reduce concurrency; smaller stock/length domain | Low–Medium |
| **G8** | 5,000-piece single-group solve ≤ 30 s on the account | probe benchmark | if 30–60 s: cap schedule size per request, warn user; if > 60 s: queue becomes necessary | Medium |
| **G9** | 45 s child survives the web request end to end | probe `&long=1` | shorten budget; queue becomes necessary | Medium |
| **G10** | End-to-end PHP→CLI→JSON contract works | probe `&bench=1` | fix deployment (paths, perms); not architectural | Low |

### 5.1 Other incompatibilities that are easy to miss

| Item | Why it bites | Handling |
|---|---|---|
| `pip` unavailable / no build toolchain | OR-Tools must install from a **prebuilt wheel**, never compile; shared hosts often lack `gcc`, `python3-dev` | Use `pip install --only-binary=:all: ortools==9.15.6755` inside a venv; verify wheel tag matches CPython and glibc |
| glibc vs `manylinux` tag | Wheel must satisfy the host's glibc (manylinux_2_17/2_28) | Probe reports `getconf GNU_LIBC_VERSION`; pick the newest compatible wheel |
| 267 MB venv vs disk quota | Venv is bigger than the wheel (measured 267 MB installed) | One shared venv outside the web root; `pip cache purge`; monitor quota |
| `/tmp` mounted `noexec` | A venv or script under `/tmp` may not execute | Install venv under `/home/USER/`, never `/tmp` |
| `open_basedir` | PHP may be confined; the venv path and job/result dirs must be inside it | Keep venv, app, and temp files under the account home; probe reports `open_basedir` |
| File permissions | Python files must be world-readable, dirs traversable, interpreter executable by the FPM user | Deploy with `755` dirs / `644` files (`700` private dirs); probe runs as the same user |
| Inode quota | Many small venv files | Single venv, no per-request copies |
| `NPROC`/EP limits | Two concurrent solves may exceed the process allowance | Session lock + queue depth 1 (§6.4) |
| Backup/scanning interference | Nightly scans touching hundreds of venv files can spike IO | One venv; nothing writes into it at runtime |
| PHP's own timeout on upload parsing | Large `.xls` (binary) parsing in `max_input_time` | Parse **after** the upload completes, in a request with a raised limit |
| Antivirus/WAF blocking `.py` uploads | Some hosts block script uploads | Deploy via file manager/SFTP, not a web upload endpoint |
| Proc-open environment | `PATH`, `HOME`, `LD_LIBRARY_PATH` may be empty in the child | Pass `env` explicitly; use absolute interpreter path |

### 5.2 The probe

`tools/hosting_check.php` (+ `hosting_check.py`), uploaded to the account, opened
once with a token:

```
https://yourdomain/_diag/hosting_check.php?token=…&bench=1&long=1
```

It reports all ten gates with PASS/WARN/FAIL, the effective `disable_functions`,
`open_basedir`, upload/time/memory limits, the interpreter candidates it found
and the one it recommends, glibc, cgroup/LVE limits, OR-Tools import and solve,
a 5,000-piece benchmark, a 45 s child-survival test, and a full end-to-end
job→result run. It prints copyable JSON for the record and must be deleted
afterwards.

---

## 6. Q4 — Recommended simplest reliable implementation

### 6.1 Architecture (and what is deliberately absent)

```
public/            React SPA build (Vite) — upload, mapping, results, exports
app/               PHP 8.2 application (no framework required; PSR-4 autoload)
  Http/            endpoints: upload, sheets, mapping, optimise, status, results
  Spreadsheet/     header/column detection, validation, dependency-free .xlsx writer
  Job/             job.json builder, record persistence (MariaDB)
  Process/         PythonRunner — proc_open wrapper, timeouts, termination
  Pdf/             the printed cutting plan and its dependency-free PDF writer
optimizer/         Python 3.12 + OR-Tools (this repository)
  solver.py        pattern-based solver
  cli.py           --job / --out JSON contract
storage/            uploads/, jobs/, results/ (outside web root)
var/venv/          the one shared Python virtual environment
```

**Absent by decision:** resident Python service, Flask/FastAPI, Passenger
application, Cron queue, Redis, message broker, second host. Nothing here runs
when no user is working.

### 6.2 Request lifecycle (single optimisation)

1. `POST /api/uploads` — PHP validates extension, MIME, size, and zip structure; stores the file outside the web root; computes a hash for dedupe.
2. `GET /api/uploads/{id}/sheets` — sheet list, header row guesses, detected column mapping with confidence, sample rows.
3. `POST /api/uploads/{id}/mapping` — user corrections; PHP re-validates every row: numeric length > 0, integer quantity, diameter in {6,8,10,12,14,16,20,24,25,28,32,36,40}, grade in configured set, bar mark preserved verbatim, duplicates flagged, rows failing validation reported per-row (never silently dropped).
4. `POST /api/optimisations` — body: upload id, sheet(s), stock length, kerf, trim, min reusable offcut, groups (auto-derived from diameter × grade). PHP:
   a. acquires a session/account lock (queue depth 1, else `429`);
   b. writes `storage/jobs/{job_id}/job.json` atomically;
   c. `proc_open([venv_python, '-m', 'optimizer.cli', '--job', …, '--out', …, '--time-budget', '30'])` with absolute `cwd`, explicit `env`, and no shell;
   d. captures stderr with a size cap, waits with a hard wall-clock deadline;
   e. on deadline: `proc_terminate`, mark job failed with a precise code;
   f. validates the result JSON **as untrusted input** (schema, integer ranges, accounting invariant, demand coverage) before persisting.
5. `GET /api/optimisations/{id}` — status, per-group summary, patterns, accounting.
6. `GET /api/optimisations/{id}/export.xlsx` / `.pdf` — rendered in PHP from stored results; Python never runs for exports.

### 6.3 The JSON contract

Deliberately small, versioned, all-integer millimetres so nothing drifts:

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

Result: `{"ok": true, "result": {"groups": [...], "totals": {...}}}`, each group
carrying `bars[]` (pieces, remainder, reusable flag), the accounting block, and
`optimality` / `lp_bound` / `lower_bound_bars` / `gap_pct` / `solver` /
`runtime_s`. Exit codes: `0` ok, `2` invalid job, `3` solver unavailable, `4`
internal error. Full example in Appendix A.

### 6.4 Concurrency, timeouts and failure behaviour

* **Solver budget** default 30 s, hard cap 45 s, absolute file deadline 60 s. Any realistic schedule finishes in 0.1–3 s; the budget exists to guarantee an answer rather than to be approached.
* **One solve at a time per account** (advisory lock in the DB or `flock`). Second request gets `429` with a retry hint. This is correct because a solve is sub-second, and it protects the LVE limits from self-inflicted throttling.
* **Idempotency**: the job key is a hash of (upload hash, mapping hash, parameters). Re-submitting identical parameters returns the stored result instead of re-solving.
* **Never lose work**: results are written to a temp file and `os.replace`d, so a killed PHP cannot leave a truncated JSON. On any failure the job row records `failed` + code + message; the UI shows an actionable message, not a spinner.
* **Fallback ladder inside the app**: CG → heuristic (if OR-Tools fails) → explicit user-facing error. The plan is always produced if the input is valid.

### 6.5 Storage (MariaDB)

`uploads`, `sheets`, `mapping_versions`, `bbs_rows` (raw + normalised, bar marks included), `optimisations`, `optimisation_groups`, `cutting_patterns`, `pattern_cuts` (each with its source row / bar mark), `account_settings` (defaults for kerf, trim, min offcut, stock lengths). Results are immutable snapshots — a mapping change creates a new optimisation, never mutates an old one, so a printed cutting plan can always be reproduced.

### 6.6 Exports

Excel and PDF both rendered from stored results in PHP by the app's own writers ([ADR-0016](ADR/0016-a-pdf-without-dependencies.md)): summary per group, cutting list per bar with pattern diagram, offcut register (reusable offcuts with lengths, so they can be reused on site), scrap totals, kerf/trim reconciliation, and an optimality statement matching the label in §4.5. No Python involvement, so a report can be re-issued years later on a rebuilt server.

---

## 7. Q5 — Benchmark and go/no-go test for the real server

### 7.1 Purpose and shape

Decide, with numbers, whether the confirmed architecture runs on the existing
account — before any application code is written. Total effort: **about two
hours**, mostly waiting. Output: a JSON record of the probe plus a signed
GO / NO-GO decision stored in `docs/hosting-evidence/`.

### 7.2 Procedure

| Step | Action | Time | Pass criterion |
|---|---|---|---|
| 0 | Record baseline facts (cPanel 140.0, kernel, Python, MariaDB, 24 CPUs, 22.39% server memory) in the evidence file | 5 min | recorded |
| 1 | Create a venv on the account: `python3 -m venv /home/USER/var/venv` | 5 min | venv created |
| 2 | Install OR-Tools with prebuilt wheel only: `pip install --only-binary=:all: ortools==9.15.6755` | 10 min | installs, no compilation, disk delta ≤ 400 MB |
| 3 | Upload `tools/hosting_check.php` and `hosting_check.py` under a token-protected directory; open with `?token=…` | 5 min | G1–G7, G10 evaluated |
| 4 | Re-run with `&bench=1` | 15 min | G8: 5,000-piece single-group solve ≤ 30 s |
| 5 | Re-run with `&long=1` | 90 s | G9: 45 s child survives |
| 6 | Run the CLI directly over SSH/jailed shell with the same benchmark, for comparison with the web path | 10 min | numbers within ~30% of the web path |
| 7 | Repeat the web benchmark 5× in a loop and record spread | 15 min | worst case ≤ 30 s, no 5xx |
| 8 | Upload a real 2,000-row BBS (`xlsx` and `xls`) and time PHP parsing with PhpSpreadsheet separately | 15 min | parse ≤ 10 s under `memory_limit` |
| 9 | Two concurrent benchmark requests from two browsers | 5 min | no 508/LVE kill; second request either queued (429) or completes |
| 10 | Record results, delete the probe, decide | 10 min | decision matrix §7.3 |

### 7.3 Decision matrix

| Observed | Decision |
|---|---|
| All gates PASS | **GO** — build the confirmed architecture. Record the measured baseline for regression tests. |
| WARN on G4/G6/G7 only (limits adjustable) | **GO** — fix `.user.ini`/MultiPHP INI values, re-run affected gates. |
| G3 FAIL (OR-Tools will not import) | **CONDITIONAL** — try the previous wheel, then a different `manylinux` tag. If still failing, ship the pure-Python fallback as the engine and re-plan optimisation quality; do not silently accept worse plans. |
| G8/G9 FAIL (solve or request exceeds limits) | **CONDITIONAL** — cap schedule size per request to what fits (measure the cap), and only then consider a later queue. No worker until this is proven. |
| G1 FAIL (`proc_open` blocked) | **NO-GO for on-demand CLI** — run the escalation ladder §7.4. |
| G2 FAIL (no usable Python) | Try PHP Selector versions; then escalation ladder. |

### 7.4 Escalation ladder if `proc_open` is blocked

Cheapest first; each step is a deliberate decision, not a redesign:

1. **Ask the host to enable `proc_open`, `proc_close`, `proc_get_status`, `proc_terminate` for the account only.** Many hosts do this on request for a stated legitimate use; the risk is contained to one account. Response often within a day.
2. **Try CloudLinux PHP Selector → Options** on the account (`Select PHP Version`), which on some servers lets the account owner remove entries from `disable_functions`. Verify through the web SAPI, not SSH.
3. **Switch the optimisation endpoint to a different PHP handler** the host offers (e.g. a CLI-only invocation via a supported mechanism), only if the host confirms it is permitted — never via an unsupported bypass.
4. **Move only the optimiser to a second, Python-capable host** and call it over HTTPS from PHP, with a shared secret and no user data retention. This keeps the main app on the existing plan but adds a dependency and a small (possibly free-tier) cost.
5. **Evaluate an inexpensive VPS / dedicated target** as a candidate from the outset under ADR-0038. Compare its cost and operational requirements with shared hosting; do not assume it is compatible without the same web-SAPI, Python, database, and rollback evidence.

Note what is *not* on this ladder: rewriting the optimiser in PHP. A from-scratch PHP implementation of column generation would be slower, unproven, and would discard the tested engine — a strictly worse outcome than any step above.

### 7.5 Acceptance thresholds to carry into the build

| Metric | Target | Hard limit |
|---|---|---|
| Median optimisation (realistic BBS, 500–2,000 pieces) | ≤ 3 s | 30 s |
| Worst case (5,000 pieces, one group) | ≤ 10 s | 30 s |
| Python peak RSS | ≤ 200 MB | 512 MB |
| PHP parse of 2,000-row workbook | ≤ 5 s | 20 s |
| Result JSON size | ≤ 2 MB | 8 MB |
| Upload size | ≤ 10 MB | 20 MB |
| Failed solves per 100 valid jobs | 0 | 1 |

---

## 8. Development plan

### 8.1 Phase 0 — hosting verification (gate)

Deliverable: `docs/hosting-evidence/<date>.json` + GO/NO-GO note for the
selected shared-hosting or VPS target.
Exit criteria: §7.3 decision recorded; selected interpreter path, measured
benchmark, and effective limits documented; probe deleted from the server.
**Repository implementation can continue in the sandbox, but no hosted
compatibility or production-release claim is made before this passes.**

### 8.2 Phase 1 — spreadsheet ingestion (PHP, no solver)

* PhpSpreadsheet reader for `.xlsx`, `.xls`, `.csv`; multiple worksheets; header
  row detection by content (scan first 30 rows for a row with ≥ 3 recognised
  headers across ≥ 4 columns).
* Column classifier with confidence per column: bar mark, diameter, grade,
  length, quantity, shape/legs, spacing, member reference, notes. Synonyms in
  English (and Amharic terms where provided) — e.g. *bar mark / mark / ref /
  bar no*, *length / cutting length / cut length / L*, *qty / quantity / no /
  count*, *dia / diameter / Ø / bar size*.
* Mapping UI: preview grid, per-column override, unit handling (mm/m),
  comma decimals, duplicate detection.
* Validation report per row; nothing dropped silently; totals reconciled against
  any schedule subtotal found in the sheet.
* Exit criteria: ≥ 95% correct auto-mapping on the agreed sample set of real
  BBS files; every rejected row explained; round-trip of 2,000 rows under the
  Phase 0 time budget.

### 8.3 Phase 2 — optimiser integration

* `PythonRunner` (`proc_open`, absolute paths, job/result files, deadlines,
  termination, stderr capture, result schema validation).
* Group derivation, job JSON, result persistence, optimality labels, gap
  reporting.
* Concurrency lock, idempotency, retry policy, precise error codes.
* Exit criteria: 20 generated schedules spanning 50–10,000 pieces solve through
  the real PHP path with zero failed jobs; every label matches an independent
  verification; accounting invariant asserted on every stored result.

### 8.4 Phase 3 — results, visualisation, exports

* Cutting pattern diagrams (SVG/CSS per bar, kerf and offcut marked), offcut
  register, per-group summary, waste breakdown that keeps the four categories
  separate.
* Excel workbook and PDF cutting schedule with bar marks preserved.
* Exit criteria: an export reproduced byte-identically from stored results on a
  different machine; a fabricator can cut from the PDF without the app open;
  printed values reconcile to the solver's totals.

### 8.5 Phase 4 — hardening and release; then roadmap

Rate limiting, upload sandboxing (zip-bomb and XML-entity defence via
`libxml_disable_entity_loader` defaults / `defusedxml`-style checks), CSV formula
injection escaping, error telemetry, backup/restore drill, and the free-tier
operating notes.

| Release | Contents |
|---|---|
| **MVP** | upload/parse/mapping, one stock length, per-diameter/grade optimisation, pattern visualisation, statistics, Excel + PDF |
| **V1** | reusable offcut handling across jobs, savings calculator (bar count × price, waste in kg/currency), stock-length comparison, more cutting settings, branch-and-price for gap closure if measured gaps appear |
| **V2** | BVBS import, offcut inventory, production features (barcode/labels), multi-user accounts |

### 8.6 Indicative sequencing

Target probing is a readiness gate for hosted claims and release, not a
local-PC prerequisite for implementation. The current Step 1 Laravel foundation
is P7-01–P7-06; the MVP phases remain ingestion → integration → presentation,
because ingestion is where real BBS variety creates the most risk.

---

## 9. Risk register

| # | Risk | Impact | Likelihood | Mitigation | Trigger to act |
|---|---|---|---|---|---|
| R1 | `proc_open` blocked | Architecture blocked | Medium | Gate G1; ladder §7.4 | G1 FAIL |
| R2 | Request killed mid-solve | Failed jobs | Medium | 30 s budget, 60 s deadline, atomic writes, status polling | G9 FAIL |
| R3 | OR-Tools incompatible | Degraded plans | Low–Med | Pin wheel, probe, pure-Python fallback | G3 FAIL |
| R4 | BBS layout variety defeats detection | Users cannot import | High | Confidence-scored detection + always-editable mapping + real-file test set | < 95% auto-map |
| R5 | Wrong lengths imported | **Wrong steel cut** | Medium | Import-as-is with per-row validation, reconciliation totals, confirmation step before optimisation | any silent row change |
| R6 | Optimality over-claimed | Loss of trust | Low | Three-state labels, LP certificate, 616-trial validation | any label mismatch |
| R7 | Disk quota exhausted | Deploy/upgrade fails | Medium | One venv, cache purge, quota monitor, size budget | > 70% quota |
| R8 | Concurrency throttling | Slow/timeout under load | Medium | Session lock, queue depth 1, 429 | any 508 |
| R9 | Kerf/trim defaults wrong for user's saw | Plans not practical | Medium | Defaults 5/20 mm, per-account settings, shown on every report | user feedback |
| R10 | Excel parsing memory blow-up | 500 errors | Medium | Read-only mode, chunked rows, `memory_limit` gate | parse > 20 s |
| R11 | Report loses bar-mark traceability | Fabricator confusion | Low | Provenance stored per cut, asserted in export tests | any orphan cut |

---

## 10. Inputs needed from you

1. **Provide access to a shared-hosting or VPS target when available** so the
   Phase 0 probe can run. This gates hosted claims and release, not the
   PC-independent Step 1 implementation.
2. **3–5 real BBS files** covering the variety you actually receive (different
   consultants' formats, multiple sheets, `.xls` and `.xlsx`). These define the
   ingestion test set.
3. **Cutting practice defaults**: kerf width (abrasive saw 2–3 mm, shear 0–2 mm),
   end trim per bar, minimum reusable offcut length, and which stock lengths you
   buy (6 m / 12 m / 11.7 m).
4. **Steel grades and diameters** you actually use, to pin the validation
   allowlists (B400BWR/B500BWR, Grade 60; 8–32 mm).
5. **Report format** you want in the PDF (one page per bar vs one page per
   pattern type) and whether weights in kg are required alongside lengths.
6. **Language** for the UI and exports (English only, or English + Amharic).

---

## Appendix A — Contract example

Job:

```json
{
  "schema": 1,
  "stock_len_mm": 12000,
  "kerf_mm": 5,
  "trim_mm": 20,
  "min_reusable_offcut_mm": 1000,
  "groups": [
    {"diameter": 12, "grade": "B500BWR",
     "lengths": [1200, 2400, 3600, 4800], "quantities": [40, 30, 20, 15]}
  ]
}
```

Result (abridged, one group — this is real output from the included solver):

```json
{"ok": true, "result": {
  "groups": [{
    "diameter": 12, "grade": "B500BWR",
    "bars_used": 25, "total_pieces": 105,
    "useful_mm": 264000, "kerf_loss_mm": 525, "trim_loss_mm": 500,
    "reusable_offcut_mm": 34975, "scrap_mm": 0,
    "total_consumption_mm": 300000,
    "utilisation_pct": 88.0, "waste_pct": 0.34,
    "lower_bound_bars": 25, "lp_bound": 24.4444,
    "optimality": "PROVEN_OPTIMAL", "gap_pct": 0.0,
    "solver": "column-generation (ortools 9.15.6755)",
    "runtime_s": 0.026, "patterns_generated": 24, "cg_iterations": 3,
    "bars": [
      {"pieces_mm": [4800, 4800], "remainder_mm": 2370,
       "reusable": true, "utilisation_pct": 80.0},
      {"pieces_mm": [4800, 3600, 2400], "remainder_mm": 1165,
       "reusable": true, "utilisation_pct": 90.0}
    ]
  }],
  "totals": {"bars_used": 25, "utilisation_pct": 88.0, "waste_pct": 0.34}
}}
```

Read this example carefully, because it is exactly the case where a single
"wastage %" figure would mislead a customer: 88.0% of the purchased steel is
useful, 11.66% is **reusable offcut** (34.98 m of bar kept in store), and only
0.34% is true loss (kerf + trim + scrap). The app reports all four categories
separately, as required, and never presents 0.34% as the whole story.

## Appendix B — Definitions

| Term | Meaning in this system |
|---|---|
| Group | One (diameter, steel grade) pair; optimised independently |
| Distinct length | One row of the grouped demand, with its list of source bar marks |
| Pattern | A multiset of cut lengths that fits in one stock bar |
| Kerf | Saw cut width consumed per cut |
| End trim | Unusable length at the bar ends |
| Reusable offcut | Remainder ≥ configured minimum, returned to store |
| Scrap | Remainder below that minimum |
| Utilisation | useful steel ÷ consumed steel |
| Waste | (scrap + kerf + trim) ÷ consumed steel — reusable offcuts excluded |
| Certificate | Feasible bar count equals `ceil(LP lower bound)` |
| Gap | (bars − `ceil(LP)`) ÷ bars |
