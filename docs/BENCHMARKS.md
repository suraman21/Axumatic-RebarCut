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

## 7. What is still unmeasured

* **The real server.** Everything above must be re-run on the cPanel account
  (`tools/hosting_check.php?bench=1`), including LVE CPU throttling behaviour,
  which the sandbox cannot simulate.
* **XLS parsing cost.** Benchmarking here starts from clean numeric data;
  reading a 2,000-row workbook with PhpSpreadsheet is PHP-side work that is
  measured separately during Phase 0 (see the proposal's budget table).
* **Concurrency.** Two simultaneous solves on the same account may hit
  `NPROC`/CPU limits. Needs a deliberate two-browser test on the real host.
