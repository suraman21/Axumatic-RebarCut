# Axumatic RebarCut — Benchmarks

Everything here is reproducible from the repository. Instances are generated
from fixed seeds, so the same command on the cPanel server produces directly
comparable numbers.

> **Where these numbers come from:** a 2-vCPU Linux sandbox (glibc 2.36,
> CPython 3.11.2, OR-Tools 9.15.6755). They are **not** hosting measurements.
> They establish the solver's behaviour and give the baseline that the
> on-server go/no-go test compares against. Do not quote them as server
> performance.

## How to reproduce

```bash
python3 -m venv .venv && .venv/bin/pip install ortools
.venv/bin/python tools/benchmark.py --instances XS,S,M,L,XL,XXL,XXXL --repeat 3 \
    --out docs/benchmarks/realistic-multigroup.json
.venv/bin/python tools/benchmark.py --instances M,L,XL,XXL,XXXL --single-group \
    --lengths-per-group 12 --repeat 3 --out docs/benchmarks/single-group-12-types.json
.venv/bin/python tools/benchmark.py --instances M,L,XL,XXL --single-group \
    --lengths-per-group 30 --out docs/benchmarks/single-group-30-types.json
.venv/bin/python tools/benchmark.py --instances M,L,XL,XXL --single-group \
    --lengths-per-group 8 --stock 6000 --out docs/benchmarks/stock-6000mm.json
.venv/bin/python tools/benchmark_baseline.py --sizes XS,S,M --out docs/benchmarks/baseline-vs-mip.json
.venv/bin/python tools/validate.py --trials 200 --seed 11

# Reading a schedule (the cost before the solver), §7
.venv/bin/python tools/gen_schedule.py --rows 2000 --out /tmp/site-2000.xlsx
.venv/bin/python tools/benchmark_parse.py --sizes 500,2000,5000,10000 \
    --out docs/benchmarks/parse-cost.json   # --runs 5 for the table above
```

Shared parameters for every run below: stock 12,000 mm (except the 6,000 mm
set), kerf 5 mm, end trim 20 mm, minimum reusable offcut 1,000 mm.
`wall` is end-to-end `solve_job` time including pricing, integer master,
repair and the fallback heuristic, i.e. what the user waits for.

## 1. Realistic jobs: several diameter/grade groups

A real BBS splits into groups, and each group is a separate, smaller cutting
stock problem. This is the case the product will actually see.

| Instance | Pieces | Groups | Distinct lengths | Bars | Utilisation | Waste | Worst of 3 | Median | Peak RSS | Status |
|---|---|---|---|---|---|---|---|---|---|---|
| XS | 60 | 2 | 9 | 18 | 78.61% | 0.61% | 0.14s | 0.09s | 49 MB | PROVEN_OPTIMAL |
| S | 152 | 2 | 14 | 36 | 96.63% | 2.00% | 0.30s | 0.29s | 52 MB | PROVEN_OPTIMAL |
| M | 400 | 2 | 18 | 108 | 96.06% | 2.42% | 0.32s | 0.32s | 53 MB | PROVEN_OPTIMAL |
| L | 1,001 | 4 | 40 | 242 | 97.90% | 1.60% | 1.97s | 1.95s | 81 MB | PROVEN_OPTIMAL |
| XL | 1,999 | 2 | 20 | 593 | 97.94% | 1.82% | 0.51s | 0.51s | 81 MB | PROVEN_OPTIMAL |
| XXL | 4,996 | 4 | 33 | 1,426 | 96.67% | 3.16% | 0.80s | 0.79s | 81 MB | PROVEN_OPTIMAL |
| XXXL | 9,998 | 2 | 22 | 2,176 | 98.73% | 1.26% | 2.04s | 1.96s | 81 MB | PROVEN_OPTIMAL |

XS shows low utilisation because the group is tiny: one 4 m bar leaves a big
remainder, and with only 60 pieces overall there are few pieces to pair. This
is expected, not a solver defect.

## 2. Worst case: everything in one group, 12 distinct lengths

| Instance | Pieces | Bars | Utilisation | Waste | Worst of 3 | Median | Peak RSS | Status |
|---|---|---|---|---|---|---|---|---|
| M | 397 | 81 | 97.79% | 1.27% | 0.69s | 0.68s | 91 MB | PROVEN_OPTIMAL |
| L | 1,000 | 233 | 98.52% | 1.30% | 0.44s | 0.42s | 93 MB | PROVEN_OPTIMAL |
| XL | 1,999 | 481 | 98.68% | 1.25% | 0.53s | 0.52s | 93 MB | PROVEN_OPTIMAL |
| XXL | 5,001 | 1,338 | 98.27% | 1.69% | 1.40s | 1.24s | 93 MB | PROVEN_OPTIMAL |
| XXXL | 9,998 | 2,319 | 98.75% | 1.25% | 2.94s | 2.85s | 94 MB | PROVEN_OPTIMAL |

Cost grows with piece count, not with bar count: more pieces means more
BFD/repair work and larger integer masters, while the pricing DP is bounded
by `capacity_mm × distinct_lengths` per iteration.

## 3. Worst case: 30 distinct lengths in one group

| Instance | Pieces | Bars | Utilisation | Worst of 3 | Peak RSS | Status |
|---|---|---|---|---|---|---|
| M | 399 | 95 | 98.55% | 5.58s | 112 MB | PROVEN_OPTIMAL |
| L | 997 | 241 | 98.46% | 2.67s | 112 MB | PROVEN_OPTIMAL |
| XL | 1,999 | 429 | 98.60% | 2.39s | 112 MB | PROVEN_OPTIMAL |
| XXL | 4,999 | 1,334 | 98.68% | 3.66s | 112 MB | PROVEN_OPTIMAL |

Many distinct lengths hurt more than many pieces at the small end: each
column-generation iteration costs `capacity × types`, and the near-optimal
column enumeration widens. Still under 6 s.

## 4. Stock length 6,000 mm instead of 12,000 mm

Same piece distribution, only the stock changes.

| Instance | Pieces | Bars | Utilisation | Waste | Worst of 3 | Peak RSS | Status |
|---|---|---|---|---|---|---|---|
| M | 401 | 158 | 95.78% | 3.68% | 0.14s | 47 MB | PROVEN_OPTIMAL |
| L | 1,000 | 795 | 76.51% | 1.84% | 0.28s | 47 MB | PROVEN_OPTIMAL |
| XL | 2,001 | 903 | 94.55% | 5.34% | 0.40s | 47 MB | PROVEN_OPTIMAL |
| XXL | 5,001 | 2,036 | 93.40% | 6.57% | 1.83s | 49 MB | PROVEN_OPTIMAL |

Two product-relevant observations: halving the stock roughly doubles bar
count, and utilisation on 6 m stock is materially worse (86–95% vs 96–99% on
12 m). The L row is the pathological one for 6 m stock — many sampled pieces
are 3–5.9 m so most bars carry a single piece. This is why the app must show
the chosen stock length prominently and offer a comparison, not silently pick
one.

## 5. Why the pattern model is the primary method (naive MIP baseline)

Single group, 8 distinct lengths, SCIP with a 10 s limit on the
piece-to-bin assignment model (one binary per piece × bin).

| Instance | Pieces | Model size | Naive MIP (10 s limit) | FFD heuristic | Pattern solver |
|---|---|---|---|---|---|
| XS | 62 | 3,906 binaries | **OPTIMAL** in 0.64s, 12 bars | 12 bars in 0.001s | **12 bars in 0.25s, proven** |
| S | 148 | 22,052 binaries | **FEASIBLE only**, 10.02s, 48 bars — no proof | 43 bars in 0.001s | **40 bars in 0.12s, proven** |
| M | 401 | 161,202 binaries | **NO SOLUTION FOUND**, 10.14s | 92 bars in 0.003s | **89 bars in 0.23s, proven** |

At 148 pieces the assignment model still had not proven anything after ten
seconds, and the plan it did return was 48 bars against 40 from the pattern
solver — a 17% worse plan. At 401 pieces it returned nothing usable. This is
the reproduced basis for the decision to use Gilmore–Gomory as the primary
method rather than piece-to-bin assignment.

## 6. Correctness: cross-validation against exact MIPs

`tools/validate.py` generates random small instances, solves them with the
pattern solver, and compares with an exact piece-to-bin MIP (ground truth).

| Seed | Trials with ground truth | Claims of proven optimality | Outcomes worse than exact | Failures |
|---|---|---|---|---|
| 7 | 120 | 120 | 0 | 0 |
| 11 | 199 | 199 | 0 | 0 |
| 3 | 149 | 149 | 0 | 0 |
| 21 | 148 | 148 | 0 | 0 |

Every claim of `PROVEN_OPTIMAL` matched the exact optimum, every demand was
met exactly, and the waste-accounting invariant
`useful + kerf + trim + reusable + scrap = bars × stock` held in all trials.

Two defects were found and fixed during this validation, and both would have
produced wrong plans in production:

1. **Over-production.** With `>=` coverage constraints and a pattern pool that
   allowed a pattern to cut more of one length than the schedule needed, the
   optimiser happily "used up" a bar by cutting three 2,450 mm pieces where
   one was required. Fixed by making coverage an equality (`== demand`).
2. **Degenerate price-and-branch.** Column generation converged on LP optima
   where several patterns tie, and taking only the single best pricing pattern
   each iteration lost columns the integer master needed (e.g. the perfectly
   filling 1000+2000+3000 pattern). Fixed by enumerating near-optimal columns
   after convergence and by adding a bar-elimination repair pass.

## 7. Reading the schedule: the cost before the solver

The numbers above start from clean numeric data. In production the first thing
that happens is a workbook being read: `python -m optimizer.bbs parse`, started by
PHP as a fresh child process on every request (ADR-0002). This section is that
cost, at the sizes a real building produces.

`tools/gen_schedule.py` builds the input in the customer's layout — two title
rows, header on row 3, `Dia (mm)` / `No. of Bars` / `Cutting Length (mm)`, a
`TOTAL` footer — with 28 distinct cut lengths across three diameters, four bars
per footing, and a fixed seed so the file is identical on every machine.

| Format | Data rows | CLI wall (a real child process, median of 3) | `parse_file` alone (warm) | Pieces |
|---|---|---|---|---|
| CSV | 500 | 134 ms | 87 ms | 6 777 |
| CSV | 2 000 | **225 ms** | 152 ms | 27 722 |
| CSV | 5 000 | 379 ms | 316 ms | 69 414 |
| CSV | 10 000 | 685 ms | 564 ms | 139 519 |
| XLSX | 500 | 288 ms | 161 ms | 6 777 |
| XLSX | 2 000 | **482 ms** | 357 ms | 27 722 |
| XLSX | 5 000 | 963 ms | 864 ms | 69 414 |
| XLSX | 10 000 | 1 491 ms | 1 414 ms | 139 519 |

Read that table as follows:

* **A 2 000-row workbook costs about 0.48 s**, of which roughly 0.36 s is the
  importer's own work and the rest is `openpyxl` reading the file. Against the
  60 s wall deadline in `PythonRunner` that is **0.8 %** — the parse is not the
  bottleneck, the solver is.
* **The importer's own work grew when the reader learned to read more**
  ([ADR-0023](ADR/0023-a-heading-may-put-words-in-front-of-the-name.md),
  [ADR-0024](ADR/0024-a-misspelt-heading-is-still-a-heading.md),
  [ADR-0025](ADR/0025-the-sheets-own-total-is-a-checksum.md)): the heading tiers
  score every cell against every alias. Two things keep that honest — the typo
  test runs a `quick_ratio` bound first and skips the quadratic comparison when
  the bound is already too low (exact prune, no behaviour change), and the
  workbook is now read **once**; it used to be read twice when no sheet was
  named, and the first read was thrown away.
* **The gap between the two columns is interpreter start plus imports** (~60 ms
  for CSV, ~270 ms for XLSX where `openpyxl` has to load). It is paid on every
  request because there is no resident worker; that is the price of ADR-0002 and
  it is comfortably affordable at these sizes.
* **Growth is linear**, about 0.08 ms per row for XLSX and 0.03 ms for CSV, so
  the 20 000-row `MAX_ROWS` guard sits at roughly 2 s of reading — still an order
  of magnitude inside the deadline. The guard exists to bound a hostile or
  pathological file, not because the reader is slow.
* **`source_row` is 1-based and matches Excel** at scale (sheet row 4 is the
  first data row for the customer layout), which is what makes a "row 1 847 is
  flagged" message findable in the file. Asserted at 2 000 rows, not just on the
  8-row fixture.
* **Read the numbers as an order of magnitude.** The figures are medians of three
  child processes on a shared 2-vCPU sandbox and the spread is real: repeat runs
  of the same 2 000-row workbook have landed between 388 ms and 570 ms. The
  conclusion — about half a second for a two-thousand-row workbook, and no more
  than a couple of seconds at the 20 000-row cap — holds across every run.

Measured 2026-12-28 on the 2-vCPU sandbox (CPython 3.11.2, openpyxl 3.1.5), five
child processes and three warm parses per row of the table —
`docs/benchmarks/parse-cost.json`. Not the hosting server: LVE CPU throttling and
slow disk on a cPanel account can multiply all of the above, which is exactly what
`tools/hosting_check.php?bench=1` is for.

## 8. What is still unmeasured

* **The real server.** Everything above must be re-run on the cPanel account
  (`tools/hosting_check.php?bench=1`), including LVE CPU throttling behaviour,
  which the sandbox cannot simulate.
* **Reading a workbook on the server.** §7 measures the Python reader in the
  sandbox; the PHP side (`BbsReader` → `proc_open`) and a cold page cache on the
  cPanel account are still unmeasured, and PhpSpreadsheet is no longer on that
  path at all (ADR-0009).
* **Concurrency.** Two simultaneous solves on the same account may hit
  `NPROC`/CPU limits. Needs a deliberate two-browser test on the real host.
