"""Baseline comparison: piece-to-bin MIP vs FFD heuristic vs pattern solver.

This reproduces, reproducibly, the reason the pattern-based method is the
primary optimiser: the naive assignment model stops proving anything at a few
hundred pieces, while the pattern model certifies optimality in well under a
second.

    python3 tools/benchmark_baseline.py --out docs/baseline-results.json
"""

from __future__ import annotations

import argparse
import json
import os
import sys
import time

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from optimizer.solver import heuristic_solve, solve_group  # noqa: E402
from tools.benchmark import make_job  # noqa: E402
from ortools.linear_solver import pywraplp  # noqa: E402


def piece_to_bin_mip(lengths, demands, stock_len, kerf, trim, time_limit_s=10.0):
    """Assignment model: one binary per (piece, bin). Time-limited."""
    usable = stock_len - trim
    pieces = []
    for L, q in zip(lengths, demands):
        pieces.extend([L + kerf] * q)
    n = len(pieces)
    if n > 1200:
        return {"status": "SKIPPED", "reason": f"{n} pieces would need {n * n} binaries"}
    solver = pywraplp.Solver.CreateSolver("SCIP") or pywraplp.Solver.CreateSolver("CBC")
    solver.SetTimeLimit(int(time_limit_s * 1000))
    x = [[solver.IntVar(0, 1, f"x{i}_{j}") for j in range(n)] for i in range(n)]
    y = [solver.IntVar(0, 1, f"y{j}") for j in range(n)]
    for i in range(n):
        solver.Add(sum(x[i][j] for j in range(n)) == 1)
    for j in range(n):
        solver.Add(sum(pieces[i] * x[i][j] for i in range(n)) <= usable * y[j])
    for j in range(n - 1):
        solver.Add(y[j] >= y[j + 1])
    solver.Minimize(sum(y))
    t0 = time.time()
    status = solver.Solve()
    elapsed = round(time.time() - t0, 3)
    names = {pywraplp.Solver.OPTIMAL: "OPTIMAL", pywraplp.Solver.FEASIBLE: "FEASIBLE",
             pywraplp.Solver.INFEASIBLE: "INFEASIBLE"}
    return {
        "status": names.get(status, f"UNPROVEN({status})"),
        "seconds": elapsed,
        "binaries": n * n + n,
        "bars": int(round(sum(v.solution_value() for v in y))) if status in (0, 1) else None,
    }


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("--sizes", default="XS,S,M")
    ap.add_argument("--time-limit", type=float, default=10.0)
    ap.add_argument("--out", default="docs/baseline-results.json")
    args = ap.parse_args()

    from tools.benchmark import SIZES
    rows = []
    for label in [s.strip() for s in args.sizes.split(",") if s.strip()]:
        job = make_job(SIZES[label], 20261228 + SIZES[label], groups=1,
                       lengths_per_group=8)
        g = job["groups"][0]
        pieces = sum(g["quantities"])
        print(f"[{label}] {pieces} pieces, {len(g['lengths'])} lengths",
              file=sys.stderr, flush=True)

        mip = piece_to_bin_mip(g["lengths"], g["quantities"], job["stock_len_mm"],
                               job["kerf_mm"], job["trim_mm"], args.time_limit)
        t0 = time.time()
        ffd = heuristic_solve(g["lengths"], g["quantities"], job["stock_len_mm"],
                              job["kerf_mm"], job["trim_mm"],
                              job["min_reusable_offcut_mm"], 60.0)
        ffd_s = round(time.time() - t0, 3)
        t0 = time.time()
        cg = solve_group(g["lengths"], g["quantities"], job["stock_len_mm"],
                         job["kerf_mm"], job["trim_mm"],
                         job["min_reusable_offcut_mm"], 120.0)
        cg_s = round(time.time() - t0, 3)

        rows.append({
            "instance": label,
            "pieces": pieces,
            "distinct_lengths": len(g["lengths"]),
            "piece_to_bin_mip": mip,
            "ffd_heuristic": {"seconds": ffd_s, "bars": ffd.bars_used,
                              "optimality": ffd.optimality},
            "pattern_solver": {"seconds": cg_s, "bars": cg.bars_used,
                               "lp_bound": cg.lp_bound,
                               "lower_bound_bars": cg.lower_bound_bars,
                               "optimality": cg.optimality},
        })
        print(f"  MIP={mip['status']} {mip.get('seconds')}s  "
              f"FFD={ffd.bars_used} in {ffd_s}s  "
              f"pattern={cg.bars_used} in {cg_s}s ({cg.optimality})",
              file=sys.stderr, flush=True)

    path = args.out if os.path.isabs(args.out) else os.path.join(
        os.path.dirname(os.path.dirname(os.path.abspath(__file__))), args.out)
    os.makedirs(os.path.dirname(path), exist_ok=True)
    with open(path, "w", encoding="utf-8") as fh:
        json.dump({"time_limit_s": args.time_limit, "rows": rows}, fh, indent=2)
    print(f"wrote {path}", file=sys.stderr)
    return 0


if __name__ == "__main__":
    sys.exit(main())
