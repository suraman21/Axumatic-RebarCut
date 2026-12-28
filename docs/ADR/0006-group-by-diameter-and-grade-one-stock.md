# ADR-0006: Group by (diameter, steel grade); one stock length per optimisation

**Status:** accepted
**Date:** 2026-12-28
**Affects:** grouping, solver calls, DB schema, UI

## Context

A BBS mixes diameters and grades. Steel of different diameter or grade cannot be
interchanged in a bar, so treating the schedule as one problem would either be
wrong (mixing grades) or wasteful (forcing a common stock). The product owner
also confirmed a single stock length per optimisation.

## Decision

The unit of optimisation is a group keyed by `(diameter, steel_grade)`, solved
independently with the one stock length the user selects. Groups are derived
automatically on import and visible to the user before solving. Comparing stock
lengths is two separate optimisation requests, presented side by side.

## Consequences

**Positive:** physically correct plans; each subproblem is small (measured: 2–4
groups typical, so per-group problems are hundreds to a few thousand pieces);
results map back to how steel is ordered and cut on site.

**Negative / accepted costs:** no global trade-off between stock lengths inside
one solve; a user comparing 6 m and 12 m pays for two solves (0.2–2 s each,
acceptable).

**Neutral:** the schema stores the group key on every result row, so reporting
by diameter or grade is a query, not a re-computation.

## Alternatives considered

| Alternative | Why rejected |
|---|---|
| One problem over all diameters | Physically invalid; a 12 mm bar cannot satisfy a 16 mm cut |
| Multi-stock-length model | Out of MVP scope; more complex formulation and UI for a comparison the user can run twice |
| Let the user choose stock per group | Contradicts the confirmed one-stock-length rule; ambiguous procurement |

## Evidence

`docs/API.md` job/result contract (groups array); `optimizer/solver.py::solve_job`;
benchmark shape in `docs/BENCHMARKS.md` §1 vs §2.
