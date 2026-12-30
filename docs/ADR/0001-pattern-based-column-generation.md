# ADR-0001: Pattern-based column generation as the primary optimiser

**Status:** accepted (supersedes the piece-to-bin approach explored in RESEARCH.md)
**Date:** 2026-12-28
**Affects:** `optimizer/solver.py`, `docs/BENCHMARKS.md`

## Context

A Bar Bending Schedule reduces to a 1D cutting stock problem: satisfy grouped
demands `d_i` of lengths `ℓ_i` from stock bars of one length, minimising bar
count. Two families of method exist: assign pieces to bins (a MIP with one
binary per piece × bin), or generate cutting patterns (Gilmore–Gomory).

The obvious formulation is assignment. It does not survive real schedules.

## Decision

We will solve the cutting stock problem with Gilmore–Gomory column generation:
restricted master LP over patterns (OR-Tools GLOP), exact knapsack pricing by DP
over millimetre capacity, and an integer restricted master (SCIP) over the
generated pool, followed by a bar-elimination repair pass. Piece-to-bin
assignment is used only as a test oracle on tiny instances.

## Consequences

**Positive:** proven optimality on realistic schedules in under a second;
memory stays under ~112 MB at 10,000 pieces; the LP bound doubles as the
certificate; scales to the largest schedules the product expects.

**Negative / accepted costs:** more sophisticated code than an assignment model;
requires column enumeration to survive degenerate LP optima (see ADR-0005);
OR-Tools must be present (mitigated by a heuristic fallback that still produces
a usable plan).

**Neutral:** grouping by `(diameter, grade)` keeps each subproblem small, which
is why the pattern method is comfortably fast in practice.

## Alternatives considered

| Alternative | Why rejected |
|---|---|
| Piece-to-bin MIP (assignment) | 148 pieces: still unproven after 10 s and a plan 17% worse than the pattern solver; 401 pieces: no solution in 10 s |
| CP-SAT bin packing | Same variable blow-up; no LP bound, so no cheap certificate |
| FFD / NFDD heuristics alone | Fast but no optimality statement, and measurably worse plans |
| Column generation without integer master | LP optimum is fractional; not a cutting plan |

## Evidence

`docs/benchmarks/baseline-vs-mip.json`, `docs/BENCHMARKS.md` §5 and §6,
`tools/validate.py` (616 trials against exact MIPs, 0 failures).
