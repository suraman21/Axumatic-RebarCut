"""Axumatic RebarCut optimisation engine.

Pattern-based 1D cutting-stock solver (Gilmore-Gomory column generation)
with a pure-Python heuristic fallback. See docs/TECHNICAL-PROPOSAL.md.
"""

from .solver import (
    SolveResult,
    solve_group,
    solve_job,
    heuristic_solve,
    column_generation_solve,
)

__all__ = [
    "SolveResult",
    "solve_group",
    "solve_job",
    "heuristic_solve",
    "column_generation_solve",
]
