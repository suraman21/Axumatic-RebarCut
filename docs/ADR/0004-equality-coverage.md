# ADR-0004: Equality coverage — never over-produce a length

**Status:** accepted
**Date:** 2026-12-28
**Affects:** master LP, integer master, result validation

## Context

The classic cutting stock formulation uses `Σ_p a_ip x_p ≥ d_i`. With `≥`, a
solver minimising bar count is free to over-satisfy demand when it is
cost-neutral: it can "finish" a bar with extra copies of a piece nobody asked
for. During cross-validation this happened in production-shaped cases — a bar
was filled with three 2,450 mm pieces when the schedule required one — and the
resulting plan still reported a valid-looking bar count while its useful length
exceeded demand.

## Decision

Coverage is an equality in both the master LP and the integer master:
`Σ_p a_ip x_p = d_i`. Single-piece patterns are seeded so the equality system is
always feasible. PHP re-checks coverage on the result before storage.

## Consequences

**Positive:** no fabricated pieces; useful length equals demand exactly;
utilisation and waste figures become meaningful; the LP bound is not weakened by
artificial slack.

**Negative / accepted costs:** the pattern pool must contain enough variety to
hit demands exactly, which is why single-piece seeds exist and why near-optimal
column enumeration (ADR-0005) is required for the integer step.

**Neutral:** the plan may contain more bars than an over-producing solution in
pathological cases — that is the correct trade: a plan that asks for steel the
schedule does not include is not a plan.

## Alternatives considered

| Alternative | Why rejected |
|---|---|
| `≥` with post-hoc trimming | Trimming changes the pattern set and can leave bars invalid; also loses the exact-bound guarantee |
| `≥` plus a penalty on over-production | Objective distortion, no proof, same defect under ties |

## Evidence

Bug reproduced during `tools/validate.py` runs (see `docs/BENCHMARKS.md` §6);
`tests/test_solver.py::test_demand_exactly_satisfied` guards it; API validator
section in `docs/API.md` §2.3.
