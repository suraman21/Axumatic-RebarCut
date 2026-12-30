# ADR-0005: Optimality is certified, and labelled in three states

**Status:** accepted
**Date:** 2026-12-28
**Affects:** solver output, UI copy, exports, tests

## Context

The LP relaxation of a cutting stock problem is fractional. Claiming "optimal"
from an LP bound, or from "the MIP solver returned a solution", is how
optimisation software loses trust: the user cannot tell a proven plan from a
lucky one. The product owner's rule is explicit — do not claim optimality
without mathematical verification.

An early unit test proved the point: column generation returned 3 bars where 2
was optimal, because price-and-branch had converged on a degenerate LP and never
generated the perfectly filling pattern.

## Decision

The solver reports exactly one of:

* `PROVEN_OPTIMAL` — feasible bar count equals `ceil(LP lower bound)` (or another
  valid counting bound). The certificate is the equality itself.
* `BEST_FOUND` — converged LP, feasible plan, bars above the bound; the gap
  `(bars − ceil(LP)) / bars` is reported.
* `FEASIBLE` — time budget hit before convergence; no optimality statement.

To make `PROVEN_OPTIMAL` reachable in practice, after CG convergence we
enumerate all columns with dual value `≥ 1 − 1e-6` before solving the integer
master, and we add a bar-elimination repair pass.

## Consequences

**Positive:** every "optimal" label is checkable and was checked in 616 trials
against exact MIPs; gaps are visible instead of hidden; the three labels drive
explicit UI wording.

**Negative / accepted costs:** some genuinely optimal plans are labelled
`BEST_FOUND` because the integer optimum exceeds `ceil(LP)` (the gap is real, not
an artefact); closing those would need branch-and-price (deferred, V1-04).

**Neutral:** the label travels with every export, so a printed plan states its
own status.

## Alternatives considered

| Alternative | Why rejected |
|---|---|
| Always say "optimised" | Unverifiable claim; unacceptable to the product owner |
| Only claim when an exact MIP proves it | Assignment MIP is intractable past ~150 pieces (ADR-0001) |
| Hide the gap from users | Users make purchasing decisions on this number |

## Evidence

`docs/BENCHMARKS.md` §6; `tools/validate.py`; `tests/test_solver.py`;
`docs/SYSTEM-DESIGN.md` I4/I5.
