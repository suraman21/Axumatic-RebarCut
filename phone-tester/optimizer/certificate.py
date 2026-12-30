"""Exact, independently checkable bounds for the cutting-stock model.

The solver and validator use this module only for arithmetic.  A certificate is
not trusted because it says ``lower_bound_bars``: verification recomputes the
proof from its inputs.  Three proof families are supported:

* ``volume`` — exact integer counting bounds;
* ``dual`` — an integer-scaled LP dual vector, normalized with exact
  demand-bounded knapsack pricing;
* ``exact-demand-dp`` — exhaustive demand-bounded pattern enumeration and exact
  dynamic programming for small instances.

All proof inputs and values are JSON-serialisable integers.  The informational
``lp_bound`` field is a float and is checked with a small tolerance.
"""
from __future__ import annotations

from collections import deque
from fractions import Fraction
from functools import lru_cache
import math
import time
from typing import Any

CERTIFICATE_VERSION = 1
DEFAULT_DUAL_SCALE = 1_000_000

# Exact DP is deliberately optional.  Exceeding any cap falls back to column
# generation; it never turns an incomplete search into a proof.
EXACT_DP_MAX_TYPES = 8
EXACT_DP_MAX_PIECES = 60
EXACT_DP_MAX_STATES = 100_000
EXACT_DP_MAX_PATTERNS = 2_000
EXACT_DP_MAX_NODES = 50_000
EXACT_DP_MAX_TRANSITIONS = 2_000_000


class CertificateError(ValueError):
    """A certificate is malformed or its proof does not recompute."""


class ExactDPUnavailable(RuntimeError):
    """The exact small-instance proof exceeded its resource cap or deadline."""


def _is_int(value: Any) -> bool:
    return isinstance(value, int) and not isinstance(value, bool)


def _geometry(lengths: list[int], quantities: list[int], stock_len: int,
              kerf: int, trim: int) -> tuple[int, list[int]]:
    if not isinstance(lengths, list) or not isinstance(quantities, list):
        raise CertificateError("lengths and quantities must be lists")
    if not lengths or len(lengths) != len(quantities):
        raise CertificateError("lengths and quantities must be non-empty and equal in length")
    if not all(_is_int(value) for value in (stock_len, kerf, trim)):
        raise CertificateError("stock, kerf and trim must be integers")
    if stock_len <= 0 or kerf < 0 or trim < 0 or stock_len - trim <= 0:
        raise CertificateError("invalid stock, kerf or trim")
    effective: list[int] = []
    for length, quantity in zip(lengths, quantities):
        if not _is_int(length) or not _is_int(quantity) or length <= 0 or quantity <= 0:
            raise CertificateError("lengths and quantities must be positive integers")
        weight = length + kerf
        if weight > stock_len - trim:
            raise CertificateError("a piece does not fit the usable stock length")
        effective.append(weight)
    return stock_len - trim, effective


def _ceil_div(numerator: int, denominator: int) -> int:
    return (numerator + denominator - 1) // denominator


def volume_bound(lengths: list[int], quantities: list[int], stock_len: int,
                 kerf: int, trim: int) -> int:
    """Return a valid integer counting lower bound for the app's model.

    A bar with pieces of lengths ``L_i`` consumes
    ``sum(L_i + kerf) + trim <= stock_len``.  Thus total effective demand is at
    most ``bars * (stock_len - trim)``.  Per-type bounds are also valid and can
    be stronger when one length dominates the demand.
    """
    usable, effective = _geometry(lengths, quantities, stock_len, kerf, trim)
    required = sum(weight * quantity for weight, quantity in zip(effective, quantities))
    bounds = [_ceil_div(required, usable)]
    for weight, quantity in zip(effective, quantities):
        per_bar = usable // weight
        if per_bar < 1:
            raise CertificateError("a piece does not fit the usable stock length")
        bounds.append(_ceil_div(quantity, per_bar))
    return max(1, *bounds)


def volume_certificate(lengths: list[int], quantities: list[int], stock_len: int,
                       kerf: int, trim: int) -> dict:
    """Build the compact certificate for :func:`volume_bound`."""
    usable, effective = _geometry(lengths, quantities, stock_len, kerf, trim)
    required = sum(weight * quantity for weight, quantity in zip(effective, quantities))
    per_type = []
    for length, weight, quantity in zip(lengths, effective, quantities):
        per_bar = usable // weight
        per_type.append({
            "length_mm": length,
            "quantity": quantity,
            "max_pieces_per_bar": per_bar,
            "bound_bars": _ceil_div(quantity, per_bar),
        })
    bound = volume_bound(lengths, quantities, stock_len, kerf, trim)
    return {
        "version": CERTIFICATE_VERSION,
        "kind": "volume",
        "lengths": list(lengths),
        "quantities": list(quantities),
        "stock_len_mm": stock_len,
        "kerf_mm": kerf,
        "trim_mm": trim,
        "usable_mm": usable,
        "required_effective_mm": required,
        "per_type": per_type,
        "volume_bound_bars": bound,
        "lower_bound_bars": bound,
    }


def _bounded_knapsack_max(weights: list[int], values: list[int], capacity: int,
                          limits: list[int]) -> int:
    """Exact bounded-knapsack maximum, including the empty pattern.

    The monotone-queue recurrence uses integer arithmetic throughout.  Negative
    dual numerators are allowed; the empty pattern ensures the maximum is at
    least zero.
    """
    if not _is_int(capacity) or capacity < 0 or not (len(weights) == len(values) == len(limits)):
        raise CertificateError("invalid knapsack dimensions")
    dp = [0] * (capacity + 1)
    for weight, value, limit in zip(weights, values, limits):
        if not _is_int(weight) or not _is_int(value) or not _is_int(limit):
            raise CertificateError("knapsack inputs must be integers")
        if weight <= 0 or limit < 0:
            raise CertificateError("invalid knapsack weight or limit")
        limit = min(limit, capacity // weight)
        if limit == 0:
            continue
        new = [0] * (capacity + 1)
        for remainder in range(min(weight, capacity + 1)):
            queue: deque[tuple[int, int]] = deque()
            sequence = 0
            current = remainder
            while current <= capacity:
                adjusted = dp[current] - sequence * value
                while queue and queue[-1][1] <= adjusted:
                    queue.pop()
                queue.append((sequence, adjusted))
                lowest = sequence - limit
                while queue and queue[0][0] < lowest:
                    queue.popleft()
                first, _ = queue[0]
                new[current] = dp[remainder + first * weight] + (sequence - first) * value
                sequence += 1
                current += weight
        dp = new
    return dp[capacity]


def _dual_from_numerators(lengths: list[int], quantities: list[int], stock_len: int,
                          kerf: int, trim: int, numerators: list[int],
                          scale: int) -> dict:
    usable, effective = _geometry(lengths, quantities, stock_len, kerf, trim)
    if not _is_int(scale) or scale <= 0:
        raise CertificateError("certificate scale must be a positive integer")
    if len(numerators) != len(lengths) or any(not _is_int(v) for v in numerators):
        raise CertificateError("dual numerators must be integers aligned with lengths")
    pricing_max = _bounded_knapsack_max(effective, numerators, usable, quantities)
    # For every demand-bounded pattern p, sum(numerators[i]*p[i]) <= pricing_max.
    # Therefore y_i = numerators[i]/denominator satisfies sum(y_i*p_i) <= 1
    # for every pattern that can occur in an exact-demand solution.  Patterns
    # exceeding demand cannot occur because all master variables are nonnegative.
    denominator = max(scale, pricing_max)
    objective_numerator = sum(value * quantity for value, quantity in zip(numerators, quantities))
    objective = Fraction(objective_numerator, denominator)
    dual_bound = math.ceil(objective)
    counting_bound = volume_bound(lengths, quantities, stock_len, kerf, trim)
    return {
        "version": CERTIFICATE_VERSION,
        "kind": "dual",
        "scale": scale,
        "dual_numerators": list(numerators),
        "pricing_max": pricing_max,
        "denominator": denominator,
        "objective_numerator": objective_numerator,
        "objective_denominator": denominator,
        "lp_bound": float(objective),
        "dual_bound_bars": dual_bound,
        "volume_bound_bars": counting_bound,
        "lower_bound_bars": max(counting_bound, dual_bound),
        "lengths": list(lengths),
        "quantities": list(quantities),
        "stock_len_mm": stock_len,
        "kerf_mm": kerf,
        "trim_mm": trim,
        "usable_mm": usable,
    }


def dual_certificate(lengths: list[int], quantities: list[int], stock_len: int,
                     kerf: int, trim: int, duals: list[float],
                     scale: int = DEFAULT_DUAL_SCALE) -> dict:
    """Normalize floating-point LP duals into an exact rational certificate."""
    if not isinstance(duals, list) or len(duals) != len(lengths):
        raise CertificateError("dual values must align with lengths")
    if not _is_int(scale) or scale <= 0:
        raise CertificateError("certificate scale must be a positive integer")
    numerators: list[int] = []
    for value in duals:
        try:
            numeric = float(value)
        except (TypeError, ValueError) as exc:
            raise CertificateError("dual values must be numeric") from exc
        if not math.isfinite(numeric):
            raise CertificateError("dual values must be finite")
        numerators.append(int(round(numeric * scale)))
    return _dual_from_numerators(lengths, quantities, stock_len, kerf, trim,
                                 numerators, scale)


def exact_demand_dp(lengths: list[int], quantities: list[int], stock_len: int,
                    kerf: int = 0, trim: int = 0, *,
                    deadline: float | None = None) -> dict:
    """Solve a small demand instance exactly by pattern-state dynamic programming.

    For a non-empty state, an optimal solution can be rearranged so that a bar
    containing its first positive piece type is removed first.  Restricting the
    recurrence to patterns containing that type therefore preserves the exact
    optimum while avoiding many irrelevant transitions.
    """
    usable, effective = _geometry(lengths, quantities, stock_len, kerf, trim)
    m = len(lengths)
    if m > EXACT_DP_MAX_TYPES or sum(quantities) > EXACT_DP_MAX_PIECES:
        raise ExactDPUnavailable("instance is outside the exact-DP size limits")
    states = 1
    for quantity in quantities:
        states *= quantity + 1
        if states > EXACT_DP_MAX_STATES:
            raise ExactDPUnavailable("demand state space exceeds the exact-DP limit")

    patterns: list[tuple[int, ...]] = []
    counts = [0] * m
    nodes = 0

    def generate(index: int, remaining: int) -> None:
        nonlocal nodes
        nodes += 1
        if nodes > EXACT_DP_MAX_NODES or len(patterns) > EXACT_DP_MAX_PATTERNS:
            raise ExactDPUnavailable("pattern enumeration exceeds the exact-DP limit")
        if deadline is not None and time.time() > deadline:
            raise ExactDPUnavailable("exact-DP deadline exceeded")
        if index == m:
            if any(counts):
                patterns.append(tuple(counts))
            return
        weight = effective[index]
        maximum = min(quantities[index], remaining // weight)
        for amount in range(maximum + 1):
            counts[index] = amount
            generate(index + 1, remaining - amount * weight)
        counts[index] = 0

    generate(0, usable)
    patterns.sort(key=lambda pattern: (-sum(pattern), pattern))
    transitions = 0
    choices: dict[tuple[int, ...], tuple[int, ...]] = {}

    @lru_cache(maxsize=None)
    def solve(state: tuple[int, ...]) -> int:
        nonlocal transitions
        if not any(state):
            return 0
        first = next(i for i, quantity in enumerate(state) if quantity)
        best_count = 10 ** 9
        best_pattern: tuple[int, ...] | None = None
        for pattern in patterns:
            if pattern[first] == 0 or any(pattern[i] > state[i] for i in range(m)):
                continue
            next_state = tuple(state[i] - pattern[i] for i in range(m))
            transitions += 1
            if transitions > EXACT_DP_MAX_TRANSITIONS:
                raise ExactDPUnavailable("exact-DP transition limit exceeded")
            if deadline is not None and transitions % 256 == 0 and time.time() > deadline:
                raise ExactDPUnavailable("exact-DP deadline exceeded")
            candidate = 1 + solve(next_state)
            if candidate < best_count:
                best_count = candidate
                best_pattern = pattern
        if best_pattern is None:
            raise ExactDPUnavailable("no exact-DP transition for a reachable state")
        choices[state] = best_pattern
        return best_count

    optimal = solve(tuple(quantities))
    # Reconstruct one optimal plan from the memoized choices.  Only counts are
    # memoized, avoiding a large suffix tuple for every state.
    selected_counts: dict[tuple[int, ...], int] = {}
    state = tuple(quantities)
    while any(state):
        pattern = choices[state]
        selected_counts[pattern] = selected_counts.get(pattern, 0) + 1
        state = tuple(state[i] - pattern[i] for i in range(m))
    return {
        "optimal_bars": optimal,
        "selected_patterns": [
            {"counts": list(pattern), "bars": count}
            for pattern, count in sorted(selected_counts.items())
        ],
        "pattern_count": len(patterns),
        "pattern_nodes": nodes,
        "state_count": solve.cache_info().currsize,
        "transition_count": transitions,
        "complete": True,
    }


def exact_dp_certificate(lengths: list[int], quantities: list[int], stock_len: int,
                         kerf: int = 0, trim: int = 0, *,
                         deadline: float | None = None) -> dict:
    """Build a certificate for the exact small-instance dynamic program."""
    proof = exact_demand_dp(lengths, quantities, stock_len, kerf, trim,
                            deadline=deadline)
    return {
        "version": CERTIFICATE_VERSION,
        "kind": "exact-demand-dp",
        "lengths": list(lengths),
        "quantities": list(quantities),
        "stock_len_mm": stock_len,
        "kerf_mm": kerf,
        "trim_mm": trim,
        "optimal_bars": proof["optimal_bars"],
        "lower_bound_bars": proof["optimal_bars"],
        "pattern_count": proof["pattern_count"],
        "pattern_nodes": proof["pattern_nodes"],
        "state_count": proof["state_count"],
        "transition_count": proof["transition_count"],
        "selected_patterns": proof["selected_patterns"],
        "complete": proof["complete"],
    }


def combine_certificates(certificates: list[dict]) -> dict:
    """Package independent proofs; verification takes the strongest bound."""
    if not certificates:
        raise CertificateError("at least one certificate is required")
    return {
        "version": CERTIFICATE_VERSION,
        "kind": "combined",
        "certificates": list(certificates),
    }


def _require_fields(certificate: dict, fields: tuple[str, ...]) -> None:
    if not isinstance(certificate, dict):
        raise CertificateError("certificate must be an object")
    if certificate.get("version") != CERTIFICATE_VERSION:
        raise CertificateError("unsupported certificate version")
    missing = [field for field in fields if field not in certificate]
    if missing:
        raise CertificateError("incomplete certificate: " + ", ".join(missing))


def _same_fields(actual: dict, expected: dict, fields: tuple[str, ...]) -> None:
    for field in fields:
        if field not in actual or actual[field] != expected[field]:
            raise CertificateError(f"certificate mismatch on {field}")


def _check_selected_patterns(certificate: dict, lengths: list[int],
                             quantities: list[int], stock: int, kerf: int,
                             trim: int) -> None:
    selected = certificate["selected_patterns"]
    if not isinstance(selected, list) or not selected:
        raise CertificateError("selected_patterns must be a non-empty list")
    produced = [0] * len(lengths)
    bars = 0
    for item in selected:
        if not isinstance(item, dict) or not isinstance(item.get("counts"), list) \
                or not _is_int(item.get("bars")) or item["bars"] <= 0:
            raise CertificateError("invalid selected pattern")
        pattern = item["counts"]
        if len(pattern) != len(lengths) or any(not _is_int(x) or x < 0 for x in pattern):
            raise CertificateError("invalid selected pattern counts")
        if any(pattern[i] > quantities[i] for i in range(len(lengths))):
            raise CertificateError("selected pattern exceeds demand")
        if sum(pattern[i] * (lengths[i] + kerf) for i in range(len(lengths))) > stock - trim:
            raise CertificateError("selected pattern exceeds stock capacity")
        if not any(pattern):
            raise CertificateError("selected pattern is empty")
        for i in range(len(lengths)):
            produced[i] += pattern[i] * item["bars"]
        bars += item["bars"]
    if produced != quantities or bars != certificate["optimal_bars"]:
        raise CertificateError("selected patterns do not prove the stated plan")


def verify_certificate(certificate: dict) -> dict:
    """Recompute a certificate and return only its verified proof values.

    Any malformed field, mismatched proof value, or incomplete exact search
    raises :class:`CertificateError` (or :class:`ExactDPUnavailable` for an
    exact-DP resource cap).  Callers must use the returned bound, not the
    solver-supplied number.
    """
    if not isinstance(certificate, dict):
        raise CertificateError("certificate must be an object")
    kind = certificate.get("kind")
    if kind == "combined":
        _require_fields(certificate, ("certificates",))
        certificates = certificate["certificates"]
        if not isinstance(certificates, list) or not certificates:
            raise CertificateError("combined certificate has no proofs")
        verified = [verify_certificate(item) for item in certificates]
        bound = max(item["lower_bound_bars"] for item in verified)
        if "lower_bound_bars" in certificate:
            _same_fields(certificate, {"lower_bound_bars": bound}, ("lower_bound_bars",))
        return {
            "version": CERTIFICATE_VERSION,
            "kind": "combined",
            "lower_bound_bars": bound,
            "certificates": verified,
        }

    _require_fields(certificate, (
        "lengths", "quantities", "stock_len_mm", "kerf_mm", "trim_mm",
    ))
    lengths = certificate["lengths"]
    quantities = certificate["quantities"]
    stock = certificate["stock_len_mm"]
    kerf = certificate["kerf_mm"]
    trim = certificate["trim_mm"]

    if kind == "volume":
        _require_fields(certificate, ("usable_mm", "required_effective_mm",
                                      "per_type", "volume_bound_bars",
                                      "lower_bound_bars"))
        rebuilt = volume_certificate(lengths, quantities, stock, kerf, trim)
        _same_fields(certificate, rebuilt, (
            "usable_mm", "required_effective_mm", "per_type",
            "volume_bound_bars", "lower_bound_bars",
        ))
        return rebuilt

    if kind == "dual":
        _require_fields(certificate, ("scale", "dual_numerators", "pricing_max",
                                      "denominator", "objective_numerator",
                                      "objective_denominator", "dual_bound_bars",
                                      "volume_bound_bars", "lower_bound_bars",
                                      "usable_mm"))
        scale = certificate["scale"]
        numerators = certificate["dual_numerators"]
        if not isinstance(numerators, list):
            raise CertificateError("dual_numerators must be a list")
        rebuilt = _dual_from_numerators(lengths, quantities, stock, kerf, trim,
                                        numerators, scale)
        _same_fields(certificate, rebuilt, (
            "scale", "dual_numerators", "pricing_max", "denominator",
            "objective_numerator", "objective_denominator", "dual_bound_bars",
            "volume_bound_bars", "lower_bound_bars", "usable_mm",
        ))
        if "lp_bound" in certificate:
            expected = rebuilt["lp_bound"]
            try:
                actual = float(certificate["lp_bound"])
            except (TypeError, ValueError) as exc:
                raise CertificateError("invalid lp_bound") from exc
            if not math.isfinite(actual) or abs(actual - expected) > 1e-9 * max(1.0, abs(expected)):
                raise CertificateError("certificate mismatch on lp_bound")
        return rebuilt

    if kind == "exact-demand-dp":
        _require_fields(certificate, ("optimal_bars", "lower_bound_bars",
                                      "pattern_count", "pattern_nodes",
                                      "state_count", "transition_count",
                                      "selected_patterns", "complete"))
        if certificate["complete"] is not True:
            raise CertificateError("exact-DP certificate is incomplete")
        try:
            proof = exact_demand_dp(lengths, quantities, stock, kerf, trim)
        except ExactDPUnavailable as exc:
            raise CertificateError(f"exact-DP proof cannot be recomputed: {exc}") from exc
        rebuilt = {
            "optimal_bars": proof["optimal_bars"],
            "lower_bound_bars": proof["optimal_bars"],
            "pattern_count": proof["pattern_count"],
            "pattern_nodes": proof["pattern_nodes"],
            "state_count": proof["state_count"],
            "transition_count": proof["transition_count"],
            "complete": True,
        }
        _same_fields(certificate, rebuilt, (
            "optimal_bars", "lower_bound_bars", "pattern_count", "pattern_nodes",
            "state_count", "transition_count", "complete",
        ))
        _check_selected_patterns(certificate, lengths, quantities, stock, kerf, trim)
        return rebuilt

    raise CertificateError(f"unknown certificate kind: {kind!r}")


def certified_lower_bound(certificate: dict) -> int:
    """Verify and return only the independently recomputed lower bound."""
    return int(verify_certificate(certificate)["lower_bound_bars"])
