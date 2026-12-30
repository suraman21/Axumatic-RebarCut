# ADR-0003: Integer millimetres everywhere

**Status:** accepted
**Date:** 2026-12-28
**Affects:** solver, job/result JSON, DB columns, exports

## Context

Cutting lengths come from spreadsheets as metres or millimetres, sometimes with
decimals. Floating-point capacity comparisons in a knapsack DP accumulate error:
`0.1 + 0.2 ≠ 0.3` becomes "the pattern fits" when it does not, producing plans
that are physically impossible. Kerf values are 2–5 mm, so sub-millimetre
precision carries no information.

## Decision

All lengths, kerf, trim and offcut thresholds are integers in millimetres at
every layer: import (after an explicit unit conversion), job JSON, solver, DB
(`INT UNSIGNED`), API payloads, exports. No floats are accepted in the job
contract; a float is a validation error, not something to coerce.

## Consequences

**Positive:** exact capacity tests in the pricing DP, no epsilon fudging, exact
accounting identity, trivially reproducible results, no rounding disputes
between UI and export.

**Negative / accepted costs:** imperial or fractional-millimetre inputs round at
import, and the rounding must be visible in the validation report; very small
kerf values (< 1 mm) cannot be represented (irrelevant for rebar saws).

**Neutral:** percentages remain decimals; only lengths are integers.

## Alternatives considered

| Alternative | Why rejected |
|---|---|
| Floats in metres | Accumulated error in capacity tests; unacceptable for a cutting list |
| Decimals in DB | Slower, no benefit, still needs a rounding rule at the solver boundary |
| Mixed per-column units | Ambiguity in the solver; convert once at import instead |

## Evidence

`optimizer/solver.py` (`_validate`, DP over `capacity + 1`), `docs/DATA-MODEL.md`,
`docs/API.md` §4.2.
