"""Randomised cross-validation of the pattern solver against an exact MIP.

On small instances an item-to-bin MIP is tractable, so we can compare the
column-generation answer (and its optimality label) with ground truth.

    python3 tools/validate.py --trials 300 --seed 7

Checks, per trial:
  * every demand is satisfied exactly;
  * waste accounting invariant holds;
  * if the solver says PROVEN_OPTIMAL, its bar count equals the exact optimum;
  * if the solver's bar count differs from the exact optimum, it must NOT
    claim PROVEN_OPTIMAL.
Exit code 1 if any check fails.
"""

from __future__ import annotations

import argparse
import os
import random
import sys

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from optimizer.solver import column_generation_solve  # noqa: E402
from ortools.linear_solver import pywraplp  # noqa: E402


def exact_optimum(lengths, demands, stock_len, kerf, trim, time_limit_s=10.0):
    usable = stock_len - trim
    pieces = []
    for L, q in zip(lengths, demands):
        pieces.extend([L + kerf] * q)
    n = len(pieces)
    solver = pywraplp.Solver.CreateSolver("SCIP") or pywraplp.Solver.CreateSolver("CBC")
    solver.SetTimeLimit(int(time_limit_s * 1000))
    x = [[solver.IntVar(0, 1, f"x{i}_{j}") for j in range(n)] for i in range(n)]
    y = [solver.IntVar(0, 1, f"y{j}") for j in range(n)]
    for i in range(n):
        solver.Add(sum(x[i][j] for j in range(n)) == 1)
    for j in range(n):
        solver.Add(sum(pieces[i] * x[i][j] for i in range(n)) <= usable * y[j])
    for j in range(n - 1):  # symmetry breaking
        solver.Add(y[j] >= y[j + 1])
    solver.Minimize(sum(y))
    status = solver.Solve()
    if status != pywraplp.Solver.OPTIMAL:
        return None
    return int(round(sum(v.solution_value() for v in y)))


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("--trials", type=int, default=300)
    ap.add_argument("--seed", type=int, default=7)
    args = ap.parse_args()

    rng = random.Random(args.seed)
    failures = 0
    exact_solved = 0
    proven = 0
    gaps = 0

    for t in range(args.trials):
        stock = rng.choice([6000, 9000, 12000])
        kerf = rng.choice([0, 5])
        trim = rng.choice([0, 20])
        n_types = rng.randint(2, 4)
        usable = stock - trim
        lengths, demands = [], []
        seen = set()
        for _ in range(n_types):
            # Keep pieces small enough that 6-12 fit per bar: tiny MIPs only.
            L = rng.randrange(usable // 7, usable // 2, 50)
            L = max(50, (L // 50) * 50)
            if L in seen:
                continue
            seen.add(L)
            lengths.append(L)
            demands.append(rng.randint(1, 4))
        if len(lengths) < 2:
            continue

        exact = exact_optimum(lengths, demands, stock, kerf, trim)
        if exact is None:
            continue
        exact_solved += 1
        res = column_generation_solve(lengths, demands, stock, kerf, trim, 20.0)

        # 1. demand met exactly
        for L, q in zip(lengths, demands):
            got = sum(b.pieces.count(L) for b in res.bars)
            if got != q:
                print(f"[FAIL] trial {t}: demand {L}x{q} got {got}")
                failures += 1

        # 2. accounting invariant
        total = (res.useful_mm + res.kerf_loss_mm + res.trim_loss_mm
                 + res.reusable_offcut_mm + res.scrap_mm)
        if total != res.total_consumption_mm:
            print(f"[FAIL] trial {t}: accounting {total} != {res.total_consumption_mm}")
            failures += 1

        # 3. no false optimality claim
        if res.optimality == "PROVEN_OPTIMAL":
            proven += 1
            if res.bars_used != exact:
                print(f"[FAIL] trial {t}: claimed proven at {res.bars_used}, "
                      f"exact {exact}; lengths={lengths} q={demands} stock={stock}")
                failures += 1
        elif res.bars_used > exact:
            gaps += 1
            print(f"[gap ] trial {t}: {res.bars_used} bars vs exact {exact} "
                  f"({res.optimality}, lb={res.lower_bound_bars}) "
                  f"lengths={lengths} q={demands} stock={stock} kerf={kerf}")

    print(f"\ntrials with exact ground truth: {exact_solved}")
    print(f"claims of proven optimality:   {proven}")
    print(f"non-optimal outcomes:          {gaps}")
    print(f"failures:                      {failures}")
    return 1 if failures else 0


if __name__ == "__main__":
    sys.exit(main())
