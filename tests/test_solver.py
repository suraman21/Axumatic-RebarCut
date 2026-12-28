"""Correctness tests for the pattern-based solver.

Run:  python3 -m unittest discover -s tests -v
Key property: on small instances where an exact item-to-bin MIP is tractable,
the column-generation solver must return the same objective value. This is
what licenses the "PROVEN_OPTIMAL" label.
"""

from __future__ import annotations

import os
import sys
import unittest

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from optimizer.solver import (  # noqa: E402
    heuristic_solve,
    column_generation_solve,
)

try:
    from ortools.linear_solver import pywraplp
    HAVE_ORTOOLS = True
except Exception:  # pragma: no cover
    HAVE_ORTOOLS = False


def exact_bin_packing(lengths, demands, stock_len, kerf, trim):
    """Item-to-bin MIP for tiny instances only. Returns optimal bar count."""
    usable = stock_len - trim
    pieces = []
    for L, q in zip(lengths, demands):
        pieces.extend([L + kerf] * q)
    n = len(pieces)
    # x[i][j] = 1 if piece i is cut from bin j; y[j] = 1 if bin j is used.
    solver2 = pywraplp.Solver.CreateSolver("SCIP") or pywraplp.Solver.CreateSolver("CBC")
    solver2.SetTimeLimit(20000)
    xx = [[solver2.IntVar(0, 1, f"x{i}_{j}") for j in range(n)] for i in range(n)]
    yy = [solver2.IntVar(0, 1, f"y{j}") for j in range(n)]
    for i in range(n):
        solver2.Add(sum(xx[i][j] for j in range(n)) == 1)
    for j in range(n):
        solver2.Add(sum(pieces[i] * xx[i][j] for i in range(n)) <= usable * yy[j])
    for j in range(n - 1):
        solver2.Add(yy[j] >= yy[j + 1])
    solver2.Minimize(sum(yy))
    status = solver2.Solve()
    if status not in (pywraplp.Solver.OPTIMAL, pywraplp.Solver.FEASIBLE):
        raise RuntimeError(f"exact MIP failed: {status}")
    return int(round(sum(v.solution_value() for v in yy)))


@unittest.skipUnless(HAVE_ORTOOLS, "OR-Tools not installed")
class TestColumnGeneration(unittest.TestCase):

    def test_matches_exact_optimum_small(self):
        cases = [
            ([1000, 2000, 3000], [2, 2, 2], 6000, 0, 0),
            ([1200, 2400, 3600, 4800], [3, 3, 2, 1], 12000, 5, 20),
            ([900, 1500, 2700], [4, 3, 2], 6000, 4, 10),
            ([2000, 2500, 4000], [2, 3, 2], 9000, 0, 0),
        ]
        for lengths, demands, stock, kerf, trim in cases:
            with self.subTest(lengths=lengths):
                exact = exact_bin_packing(lengths, demands, stock, kerf, trim)
                res = column_generation_solve(lengths, demands, stock, kerf, trim)
                self.assertEqual(res.bars_used, exact,
                                 f"CG {res.bars_used} != exact {exact}")
                self.assertEqual(res.optimality, "PROVEN_OPTIMAL")

    def test_lower_bound_never_above_feasible(self):
        res = column_generation_solve([1500, 2400, 3300], [10, 8, 5], 12000, 5, 20)
        self.assertLessEqual(res.lower_bound_bars, res.bars_used)


class TestAccounting(unittest.TestCase):

    def _check_invariant(self, res, stock, kerf, trim):
        pieces = sum(len(b.pieces) for b in res.bars)
        self.assertEqual(res.useful_mm + res.kerf_loss_mm + res.trim_loss_mm
                         + res.reusable_offcut_mm + res.scrap_mm,
                         res.total_consumption_mm)
        self.assertEqual(res.kerf_loss_mm, kerf * pieces)
        self.assertEqual(res.trim_loss_mm, trim * res.bars_used)
        self.assertEqual(res.total_consumption_mm, stock * res.bars_used)

    def test_heuristic_accounting(self):
        res = heuristic_solve([1200, 2400, 4500], [20, 15, 10], 12000,
                              kerf=5, trim=20, min_reusable=1000)
        self._check_invariant(res, 12000, 5, 20)

    @unittest.skipUnless(HAVE_ORTOOLS, "OR-Tools not installed")
    def test_cg_accounting(self):
        res = column_generation_solve([1200, 2400, 4500], [20, 15, 10], 12000,
                                      kerf=5, trim=20, min_reusable=1000)
        self._check_invariant(res, 12000, 5, 20)

    def test_demand_exactly_satisfied(self):
        lengths, demands = [1200, 2400, 4500], [20, 15, 10]
        res = heuristic_solve(lengths, demands, 12000, 5, 20, 1000)
        for L, q in zip(lengths, demands):
            got = sum(b.pieces.count(L) for b in res.bars)
            self.assertEqual(got, q, f"demand for {L}mm not met")


class TestValidation(unittest.TestCase):

    def test_piece_longer_than_stock_rejected(self):
        with self.assertRaises(ValueError):
            heuristic_solve([13000], [1], 12000)

    def test_zero_quantity_rejected(self):
        with self.assertRaises(ValueError):
            heuristic_solve([1000], [0], 12000)

    def test_empty_demand_rejected(self):
        with self.assertRaises(ValueError):
            heuristic_solve([], [], 12000)


if __name__ == "__main__":
    unittest.main()
