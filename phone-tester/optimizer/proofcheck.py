"""Independent, fail-closed verification of solver proof documents.

The solver builds proofs in ``certificate.py``.  This module intentionally does
not call that module's verifier or its knapsack/DP routines.  Export validation
uses these routines so a shared arithmetic bug cannot make a bad result look
checked.  Resource caps are deliberate: an un verifiable proof is rejected,
never treated as an optimality proof.
"""
from __future__ import annotations

from fractions import Fraction
from functools import lru_cache
import math
import time
from typing import Any


class ProofError(ValueError):
    """A proof is malformed, inconsistent, or cannot be independently checked."""


def _int(value: Any) -> bool:
    return isinstance(value, int) and not isinstance(value, bool)


def _geometry(lengths: list[int], quantities: list[int], stock: int,
              kerf: int, trim: int) -> tuple[int, list[int]]:
    if not isinstance(lengths, list) or not isinstance(quantities, list) \
            or not lengths or len(lengths) != len(quantities):
        raise ProofError("proof demand must be non-empty aligned lists")
    if not all(_int(value) for value in (stock, kerf, trim)):
        raise ProofError("proof geometry must use integers")
    if stock <= 0 or kerf < 0 or trim < 0 or stock - trim <= 0:
        raise ProofError("invalid proof geometry")
    weights = []
    for length, quantity in zip(lengths, quantities):
        if not _int(length) or not _int(quantity) or length <= 0 or quantity <= 0:
            raise ProofError("proof lengths and quantities must be positive integers")
        weight = length + kerf
        if weight > stock - trim:
            raise ProofError("a proof piece does not fit")
        weights.append(weight)
    return stock - trim, weights


def _ceil_div(numerator: int, denominator: int) -> int:
    return (numerator + denominator - 1) // denominator


def independent_volume_bound(lengths: list[int], quantities: list[int],
                             stock: int, kerf: int, trim: int) -> int:
    """Recompute counting bounds directly from the job, without certificate code."""
    usable, weights = _geometry(lengths, quantities, stock, kerf, trim)
    required = sum(weight * quantity for weight, quantity in zip(weights, quantities))
    bounds = [_ceil_div(required, usable)]
    for weight, quantity in zip(weights, quantities):
        per_bar = usable // weight
        if per_bar < 1:
            raise ProofError("a proof piece does not fit")
        bounds.append(_ceil_div(quantity, per_bar))
    return max(1, *bounds)


def independent_dual_pricing_max(weights: list[int], numerators: list[int],
                                 limits: list[int], capacity: int) -> int:
    """Exact bounded knapsack using binary-split 0/1 items.

    This is deliberately a different algorithm from the monotone-queue DP in
    ``certificate.py``.  Binary splitting represents every count from zero
    through ``limit``; negative values are safe because the empty pattern is
    always allowed.  The caps come from capacity, not from trusting a quantity
    supplied by the solver.
    """
    if not _int(capacity) or capacity < 0 \
            or not (len(weights) == len(numerators) == len(limits)):
        raise ProofError("invalid independent pricing dimensions")
    dp = [0] * (capacity + 1)
    for weight, value, limit in zip(weights, numerators, limits):
        if not _int(weight) or not _int(value) or not _int(limit) \
                or weight <= 0 or limit < 0:
            raise ProofError("invalid independent pricing input")
        remaining = min(limit, capacity // weight)
        chunk = 1
        while remaining:
            amount = min(chunk, remaining)
            item_weight = weight * amount
            item_value = value * amount
            if item_weight <= capacity:
                # 0/1 knapsack, descending capacity.  dp starts at zero for the
                # empty pattern, so negative item values cannot create a false
                # positive requirement.
                for space in range(capacity, item_weight - 1, -1):
                    candidate = dp[space - item_weight] + item_value
                    if candidate > dp[space]:
                        dp[space] = candidate
            remaining -= amount
            chunk <<= 1
    return dp[capacity]


def _check_common(certificate: dict, lengths: list[int], quantities: list[int],
                  stock: int, kerf: int, trim: int) -> None:
    expected = {
        "lengths": lengths,
        "quantities": quantities,
        "stock_len_mm": stock,
        "kerf_mm": kerf,
        "trim_mm": trim,
    }
    for field, value in expected.items():
        if certificate.get(field) != value:
            raise ProofError(f"proof does not belong to this job on {field}")


def _independent_volume_fields(certificate: dict, lengths: list[int],
                               quantities: list[int], stock: int, kerf: int,
                               trim: int) -> int:
    _check_common(certificate, lengths, quantities, stock, kerf, trim)
    usable, weights = _geometry(lengths, quantities, stock, kerf, trim)
    required = sum(weight * quantity for weight, quantity in zip(weights, quantities))
    per_type = []
    for length, weight, quantity in zip(lengths, weights, quantities):
        per_bar = usable // weight
        per_type.append({
            "length_mm": length,
            "quantity": quantity,
            "max_pieces_per_bar": per_bar,
            "bound_bars": _ceil_div(quantity, per_bar),
        })
    bound = independent_volume_bound(lengths, quantities, stock, kerf, trim)
    expected = {
        "usable_mm": usable,
        "required_effective_mm": required,
        "per_type": per_type,
        "volume_bound_bars": bound,
        "lower_bound_bars": bound,
    }
    for field, value in expected.items():
        if certificate.get(field) != value:
            raise ProofError(f"volume proof mismatch on {field}")
    return bound


def _independent_dual_fields(certificate: dict, lengths: list[int],
                             quantities: list[int], stock: int, kerf: int,
                             trim: int) -> int:
    _check_common(certificate, lengths, quantities, stock, kerf, trim)
    usable, weights = _geometry(lengths, quantities, stock, kerf, trim)
    scale = certificate.get("scale")
    numerators = certificate.get("dual_numerators")
    if not _int(scale) or scale <= 0 or not isinstance(numerators, list) \
            or len(numerators) != len(lengths) \
            or any(not _int(value) for value in numerators):
        raise ProofError("invalid dual proof inputs")
    pricing_max = independent_dual_pricing_max(weights, numerators, quantities, usable)
    denominator = max(scale, pricing_max)
    objective_numerator = sum(value * quantity for value, quantity in zip(numerators, quantities))
    objective = Fraction(objective_numerator, denominator)
    dual_bound = _ceil_div(objective_numerator, denominator)
    volume_bound = independent_volume_bound(lengths, quantities, stock, kerf, trim)
    bound = max(volume_bound, dual_bound)
    expected = {
        "pricing_max": pricing_max,
        "denominator": denominator,
        "objective_numerator": objective_numerator,
        "objective_denominator": denominator,
        "dual_bound_bars": dual_bound,
        "volume_bound_bars": volume_bound,
        "lower_bound_bars": bound,
        "usable_mm": usable,
    }
    for field, value in expected.items():
        if certificate.get(field) != value:
            raise ProofError(f"dual proof mismatch on {field}")
    if "lp_bound" in certificate:
        actual = certificate["lp_bound"]
        if isinstance(actual, bool) or not isinstance(actual, (int, float)) \
                or not math.isfinite(float(actual)) \
                or abs(float(actual) - float(objective)) > 1e-9 * max(1.0, abs(float(objective))):
            raise ProofError("dual proof lp_bound mismatch")
    return bound


def _independent_exact_optimum(lengths: list[int], quantities: list[int],
                               stock: int, kerf: int, trim: int,
                               deadline: float) -> int:
    """Full pattern-state DP, without the solver's first-type optimisation."""
    usable, weights = _geometry(lengths, quantities, stock, kerf, trim)
    m = len(lengths)
    if m > 8 or sum(quantities) > 60:
        raise ProofError("exact proof is outside the independent verification cap")
    states = 1
    for quantity in quantities:
        states *= quantity + 1
        if states > 100_000:
            raise ProofError("exact proof state space is too large to verify")

    patterns: list[tuple[int, ...]] = []
    counts = [0] * m
    nodes = 0

    def generate(index: int, remaining: int) -> None:
        nonlocal nodes
        nodes += 1
        if nodes > 50_000 or len(patterns) > 2_000:
            raise ProofError("exact proof pattern cap exceeded")
        if time.time() > deadline:
            raise ProofError("exact proof verification deadline exceeded")
        if index == m:
            if any(counts):
                patterns.append(tuple(counts))
            return
        maximum = min(quantities[index], remaining // weights[index])
        for amount in range(maximum + 1):
            counts[index] = amount
            generate(index + 1, remaining - amount * weights[index])
        counts[index] = 0

    generate(0, usable)
    transitions = 0

    @lru_cache(maxsize=None)
    def solve(state: tuple[int, ...]) -> int:
        nonlocal transitions
        if not any(state):
            return 0
        best = 10 ** 9
        for pattern in patterns:
            if any(pattern[i] > state[i] for i in range(m)):
                continue
            transitions += 1
            if transitions > 2_000_000:
                raise ProofError("exact proof transition cap exceeded")
            if transitions % 256 == 0 and time.time() > deadline:
                raise ProofError("exact proof verification deadline exceeded")
            next_state = tuple(state[i] - pattern[i] for i in range(m))
            best = min(best, 1 + solve(next_state))
        if best == 10 ** 9:
            raise ProofError("exact proof has no feasible transition")
        return best

    return solve(tuple(quantities))


def _check_selected_patterns(certificate: dict, lengths: list[int],
                             quantities: list[int], stock: int, kerf: int,
                             trim: int, optimal: int) -> None:
    selected = certificate.get("selected_patterns")
    if not isinstance(selected, list) or not selected:
        raise ProofError("exact proof has no selected plan")
    produced = [0] * len(lengths)
    bars = 0
    for item in selected:
        if not isinstance(item, dict) or not isinstance(item.get("counts"), list) \
                or not _int(item.get("bars")) or item["bars"] <= 0:
            raise ProofError("invalid exact-proof pattern")
        pattern = item["counts"]
        if len(pattern) != len(lengths) or any(not _int(value) or value < 0 for value in pattern):
            raise ProofError("invalid exact-proof counts")
        if any(pattern[i] > quantities[i] for i in range(len(lengths))):
            raise ProofError("exact-proof pattern exceeds demand")
        if sum(pattern[i] * (lengths[i] + kerf) for i in range(len(lengths))) > stock - trim:
            raise ProofError("exact-proof pattern exceeds stock")
        if not any(pattern):
            raise ProofError("exact-proof pattern is empty")
        for i in range(len(lengths)):
            produced[i] += pattern[i] * item["bars"]
        bars += item["bars"]
    if produced != quantities or bars != optimal:
        raise ProofError("exact-proof selected plan does not reconcile")


def _independent_exact_fields(certificate: dict, lengths: list[int],
                              quantities: list[int], stock: int, kerf: int,
                              trim: int) -> int:
    _check_common(certificate, lengths, quantities, stock, kerf, trim)
    if certificate.get("complete") is not True:
        raise ProofError("exact proof is incomplete")
    for field in ("optimal_bars", "lower_bound_bars", "pattern_count",
                  "pattern_nodes", "state_count", "transition_count"):
        if not _int(certificate.get(field)) or certificate[field] < 0:
            raise ProofError(f"invalid exact-proof field {field}")
    if certificate["optimal_bars"] <= 0 or certificate["lower_bound_bars"] != certificate["optimal_bars"]:
        raise ProofError("exact proof has inconsistent optimum fields")
    # A finite deadline makes malformed/hostile certificates fail closed rather
    # than allowing an export request to consume unbounded CPU.
    optimum = _independent_exact_optimum(
        lengths, quantities, stock, kerf, trim, time.time() + 5.0
    )
    if optimum != certificate["optimal_bars"]:
        raise ProofError("exact proof optimum does not recompute")
    _check_selected_patterns(certificate, lengths, quantities, stock, kerf, trim, optimum)
    return optimum


def verify_proof(certificate: dict, lengths: list[int], quantities: list[int],
                 stock: int, kerf: int, trim: int) -> int:
    """Independently verify one proof or a combined proof and return its bound."""
    if not isinstance(certificate, dict) or certificate.get("version") != 1:
        raise ProofError("unsupported proof version")
    kind = certificate.get("kind")
    if kind == "combined":
        children = certificate.get("certificates")
        if not isinstance(children, list) or not children:
            raise ProofError("combined proof has no children")
        bounds = [verify_proof(child, lengths, quantities, stock, kerf, trim)
                  for child in children]
        bound = max(bounds)
        if "lower_bound_bars" in certificate and certificate["lower_bound_bars"] != bound:
            raise ProofError("combined proof bound mismatch")
        return bound
    if kind == "volume":
        return _independent_volume_fields(certificate, lengths, quantities, stock, kerf, trim)
    if kind == "dual":
        return _independent_dual_fields(certificate, lengths, quantities, stock, kerf, trim)
    if kind == "exact-demand-dp":
        return _independent_exact_fields(certificate, lengths, quantities, stock, kerf, trim)
    raise ProofError(f"unknown proof kind: {kind!r}")
