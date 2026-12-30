"""Independent feasibility, accounting and optimality validation for results.

This module deliberately does not trust solver summary fields.  It rebuilds the
cut list, waste ledger, offcut classifications and certificates from the job and
bar list.  A caller must not export a payload unless validation returns normally.
"""
from __future__ import annotations

from collections import Counter
from decimal import Decimal, ROUND_HALF_UP
import math
from typing import Any

try:
    from .proofcheck import (
        ProofError,
        independent_volume_bound,
        verify_proof,
    )
except ImportError:
    from proofcheck import ProofError, independent_volume_bound, verify_proof


class ResultValidationError(ValueError):
    """The result failed independent validation and must not be exported."""

    def __init__(self, message: str, errors: list[str] | None = None):
        super().__init__(message)
        self.errors = errors or [message]
        self.status = "INVALID_RESULT"


def _int(value: Any) -> bool:
    return isinstance(value, int) and not isinstance(value, bool)


def _close(actual: Any, expected: float, tolerance: float = 0.0051) -> bool:
    """Compare a finite number with a value serialized to two decimals.

    The solver rounds percentage fields to two decimals.  Allow only that
    rounding (plus a tiny floating-point margin), rather than the PC's much
    wider display tolerance, so a tampered total cannot pass as checked.
    """
    if isinstance(actual, bool) or not isinstance(actual, (int, float)):
        return False
    try:
        actual_value = float(actual)
        expected_value = float(expected)
    except (TypeError, ValueError, OverflowError):
        return False
    return (
        math.isfinite(actual_value)
        and math.isfinite(expected_value)
        and abs(actual_value - expected_value) <= tolerance
    )


def _settings(job: dict) -> tuple[int, int, int, int]:
    settings = job.get("settings") if isinstance(job.get("settings"), dict) else job
    stock = settings.get("stock_len_mm")
    kerf = settings.get("kerf_mm", 0)
    trim = settings.get("trim_mm", 0)
    reusable = settings.get("min_reusable_offcut_mm", 0)
    if not all(_int(value) for value in (stock, kerf, trim, reusable)):
        raise ResultValidationError("job settings must be integers")
    if stock <= 0 or kerf < 0 or trim < 0 or reusable < 0 or stock - trim <= 0:
        raise ResultValidationError("invalid stock/kerf/trim/reusable settings")
    # Request-range policy belongs to the API layer.  The result validator
    # accepts every geometrically feasible custom setting, including a large
    # total trim or a reusable threshold above half a stock bar.
    return stock, kerf, trim, reusable


def _demand(group: dict) -> tuple[list[int], list[int], Counter]:
    lengths = group.get("lengths")
    quantities = group.get("quantities")
    if not isinstance(lengths, list) or not isinstance(quantities, list) \
            or not lengths or len(lengths) != len(quantities):
        raise ResultValidationError("job group lengths/quantities are invalid")
    demand: Counter = Counter()
    for length, quantity in zip(lengths, quantities):
        if not _int(length) or not _int(quantity) or length <= 0 or quantity <= 0:
            raise ResultValidationError("job lengths and quantities must be positive integers")
        demand[length] += quantity
    return lengths, quantities, demand


def _key(group: dict) -> tuple[int, str]:
    diameter = group.get("diameter")
    if not _int(diameter) or diameter <= 0:
        raise ResultValidationError("group diameter must be a positive integer")
    return diameter, str(group.get("grade") or "")


def _round_1(value: Any) -> float:
    """Round a positive mass like PHP's ``round(..., 1)`` (half up)."""
    decimal = value if isinstance(value, Decimal) else Decimal(str(value))
    return float(decimal.quantize(Decimal("0.1"), rounding=ROUND_HALF_UP))


def _nominal_mass(diameter: int, length_mm: int) -> float:
    """PC summary convention: nominal d²/162 kg per metre, rounded to 0.1 kg."""
    # Do the rational arithmetic exactly.  Python's built-in round uses
    # bankers' rounding at an exact half (for example, Ø25 × 324 mm is 1.25 kg
    # and must be reported as 1.3 kg, as in the PC summary).
    exact = Decimal(diameter * diameter) * Decimal(length_mm) / Decimal(162000)
    return _round_1(exact)


def _verify_certificate_for_job(certificate: dict, lengths: list[int],
                                quantities: list[int], stock: int, kerf: int,
                                trim: int) -> int:
    """Verify with the separate proof checker, bound to this exact job group."""
    if not isinstance(certificate, dict):
        raise ResultValidationError("certificate is not an object")
    try:
        return verify_proof(certificate, lengths, quantities, stock, kerf, trim)
    except (ProofError, ValueError, ArithmeticError, RecursionError) as exc:
        raise ResultValidationError(f"certificate failed independent verification: {exc}") from exc
    except Exception as exc:
        # A malformed untrusted proof must not turn into an export merely
        # because its verifier raised an unexpected exception.
        raise ResultValidationError(
            f"certificate verification failed ({type(exc).__name__})"
        ) from exc


def _check_group(job_group: dict, engine_group: dict, stock: int, kerf: int,
                 trim: int, min_reusable: int) -> dict:
    lengths, quantities, demand = _demand(job_group)
    for length in lengths:
        if length + kerf > stock - trim:
            raise ResultValidationError(f"piece {length} mm does not fit the chosen stock")
    if engine_group.get("error") is not None:
        raise ResultValidationError(f"engine group error: {engine_group.get('error')}")
    bars = engine_group.get("bars")
    if not isinstance(bars, list) or not bars:
        raise ResultValidationError("a result group has no bars")
    if not _int(engine_group.get("bars_used")) or engine_group["bars_used"] != len(bars):
        raise ResultValidationError("bars_used does not match the bar list")

    cut: Counter = Counter()
    useful = kerf_loss = trim_loss = reusable = scrap = pieces = 0
    reusable_offcuts = 0
    for index, bar in enumerate(bars, start=1):
        if not isinstance(bar, dict) or not isinstance(bar.get("pieces_mm"), list) \
                or not bar["pieces_mm"]:
            raise ResultValidationError(f"bar {index} has no piece list")
        bar_pieces = bar["pieces_mm"]
        if any(not _int(piece) or piece <= 0 for piece in bar_pieces):
            raise ResultValidationError(f"bar {index} has an invalid piece length")
        bar_useful = sum(bar_pieces)
        remainder = stock - trim - bar_useful - kerf * len(bar_pieces)
        if remainder < 0:
            raise ResultValidationError(f"bar {index} over-fills its stock bar")
        if not _int(bar.get("remainder_mm")) or bar["remainder_mm"] != remainder:
            raise ResultValidationError(f"bar {index} remainder does not reconcile")
        expected_reusable = remainder > 0 and remainder >= min_reusable
        if bar.get("reusable") is not expected_reusable:
            raise ResultValidationError(f"bar {index} offcut classification is wrong")
        if not _close(bar.get("utilisation_pct"), bar_useful / stock * 100.0):
            raise ResultValidationError(f"bar {index} utilisation does not reconcile")
        cut.update(bar_pieces)
        pieces += len(bar_pieces)
        useful += bar_useful
        kerf_loss += kerf * len(bar_pieces)
        trim_loss += trim
        if expected_reusable:
            reusable += remainder
            reusable_offcuts += 1
        else:
            scrap += remainder

    bars_used = len(bars)
    consumption = bars_used * stock
    if cut != demand:
        raise ResultValidationError(
            f"cut demand mismatch: expected {dict(demand)}, got {dict(cut)}"
        )
    expected = {
        "bars_used": bars_used,
        "total_pieces": pieces,
        "useful_mm": useful,
        "kerf_loss_mm": kerf_loss,
        "trim_loss_mm": trim_loss,
        "reusable_offcut_mm": reusable,
        "scrap_mm": scrap,
        "total_consumption_mm": consumption,
    }
    for field, value in expected.items():
        if not _int(engine_group.get(field)) or engine_group[field] != value:
            raise ResultValidationError(f"group {field} does not reconcile")
    if useful + kerf_loss + trim_loss + reusable + scrap != consumption:
        raise ResultValidationError("waste accounting does not balance")
    if not _close(engine_group.get("utilisation_pct"), useful / consumption * 100.0):
        raise ResultValidationError("group utilisation does not reconcile")
    expected_waste = (scrap + kerf_loss + trim_loss) / consumption * 100.0
    if not _close(engine_group.get("waste_pct"), expected_waste):
        raise ResultValidationError("group waste does not reconcile")

    # Always recompute the counting bound without the solver's arithmetic.
    # A supplied proof is optional, but if present it must pass the separate
    # proof checker.  An LP number by itself is never a certificate.
    verified_bounds = [independent_volume_bound(lengths, quantities, stock, kerf, trim)]
    supplied = engine_group.get("certificate")
    certificate_verified = False
    if supplied is not None:
        verified_bounds.append(
            _verify_certificate_for_job(supplied, lengths, quantities, stock, kerf, trim)
        )
        certificate_verified = True
    lower_bound = max(verified_bounds)
    if not _int(engine_group.get("lower_bound_bars")) or engine_group["lower_bound_bars"] != lower_bound:
        raise ResultValidationError(
            f"lower bound is not independently verified: claimed "
            f"{engine_group.get('lower_bound_bars')}, recomputed {lower_bound}"
        )
    if bars_used < lower_bound:
        raise ResultValidationError("bars_used is below the verified lower bound")
    if not _close(
        engine_group.get("gap_pct"),
        (bars_used - lower_bound) / bars_used * 100.0,
    ):
        raise ResultValidationError("group optimality gap does not reconcile")

    optimality = engine_group.get("optimality")
    if not isinstance(optimality, str) or optimality not in {
        "PROVEN_OPTIMAL", "BEST_FOUND", "FEASIBLE"
    }:
        raise ResultValidationError(f"unknown optimality label: {optimality!r}")
    if optimality == "PROVEN_OPTIMAL" and bars_used != lower_bound:
        raise ResultValidationError("PROVEN_OPTIMAL does not equal the verified bound")
    if bars_used == lower_bound and optimality != "PROVEN_OPTIMAL":
        raise ResultValidationError("a feasible plan equal to the verified bound must be PROVEN_OPTIMAL")
    if optimality == "BEST_FOUND" and engine_group.get("converged") is not True:
        raise ResultValidationError("BEST_FOUND requires a converged column-generation master")
    # BEST_FOUND and FEASIBLE are allowed with a real gap.  They never assert
    # that the plan is optimal, and their labels travel with the export.

    return {
        "diameter": job_group.get("diameter"),
        "grade": job_group.get("grade") or "",
        "bars_needed": bars_used,
        "pieces": pieces,
        "useful_mm": useful,
        "kerf_loss_mm": kerf_loss,
        "trim_loss_mm": trim_loss,
        "reusable_offcut_mm": reusable,
        "reusable_offcuts": reusable_offcuts,
        "scrap_mm": scrap,
        "total_consumption_mm": consumption,
        "weight_kg": _nominal_mass(int(job_group["diameter"]), useful),
        "stock_weight_kg": _nominal_mass(int(job_group["diameter"]), consumption),
        "lower_bound_bars": lower_bound,
        "optimality": optimality,
        "certificate_verified": certificate_verified,
    }


def validate_result(job: dict, payload: dict) -> dict:
    """Return a checked summary or raise ``ResultValidationError``.

    ``payload`` may be the solver's inner result or a CLI envelope containing
    ``{"ok": true, "result": ...}``.  Existing ``validation`` fields are
    ignored and recomputed, so a tampered exportable flag has no effect.
    """
    if not isinstance(job, dict) or not isinstance(payload, dict):
        raise ResultValidationError("job and result must be objects")
    # Inner solver results have no ``ok`` field.  If an envelope is used, its
    # acknowledgement must be the literal boolean true; false-like values such
    # as 0, "false", or null must never bypass the refusal path.
    is_envelope = "result" in payload and "groups" not in payload
    if "ok" in payload and payload["ok"] is not True:
        raise ResultValidationError(f"engine refused the job: {payload.get('error', 'unknown error')}")
    if is_envelope and payload.get("ok") is not True:
        raise ResultValidationError("engine result envelope is not acknowledged")
    result = payload.get("result") if is_envelope else payload
    if not isinstance(result, dict):
        raise ResultValidationError("engine returned no result object")
    stock, kerf, trim, min_reusable = _settings(job)
    job_groups = job.get("groups")
    engine_groups = result.get("groups")
    if not isinstance(job_groups, list) or not job_groups or not isinstance(engine_groups, list):
        raise ResultValidationError("job/result groups must be non-empty lists")
    if len(job_groups) != len(engine_groups):
        raise ResultValidationError("job and result group counts differ")

    by_key: dict[tuple[int, str], dict] = {}
    for group in engine_groups:
        if not isinstance(group, dict):
            raise ResultValidationError("result group is not an object")
        key = _key(group)
        if key in by_key:
            raise ResultValidationError("duplicate result group")
        by_key[key] = group

    summaries = []
    totals = {
        "bars_used": 0,
        "total_pieces": 0,
        "useful_mm": 0,
        "kerf_loss_mm": 0,
        "trim_loss_mm": 0,
        "reusable_offcut_mm": 0,
        "reusable_offcuts": 0,
        "scrap_mm": 0,
        "total_consumption_mm": 0,
        "weight_kg": 0.0,
        "stock_weight_kg": 0.0,
    }
    for job_group in job_groups:
        if not isinstance(job_group, dict):
            raise ResultValidationError("job group is not an object")
        key = _key(job_group)
        if key not in by_key:
            raise ResultValidationError(f"missing result group for {key}")
        summary = _check_group(job_group, by_key[key], stock, kerf, trim, min_reusable)
        summaries.append(summary)
        for field in totals:
            totals[field] += summary[{
                "bars_used": "bars_needed",
                "total_pieces": "pieces",
            }.get(field, field)]
    if len(summaries) != len(by_key):
        raise ResultValidationError("result contains an unexpected extra group")

    totals["utilisation_pct"] = round(
        totals["useful_mm"] / totals["total_consumption_mm"] * 100.0, 2
    ) if totals["total_consumption_mm"] else 0.0
    totals["waste_pct"] = round(
        (totals["scrap_mm"] + totals["kerf_loss_mm"] + totals["trim_loss_mm"])
        / totals["total_consumption_mm"] * 100.0, 2
    ) if totals["total_consumption_mm"] else 0.0
    engine_totals = result.get("totals")
    if not isinstance(engine_totals, dict):
        raise ResultValidationError("result has no totals object")
    totals["weight_kg"] = _round_1(totals["weight_kg"])
    totals["stock_weight_kg"] = _round_1(totals["stock_weight_kg"])
    derived_only = {"reusable_offcuts", "weight_kg", "stock_weight_kg"}
    mass_fields = {"weight_kg", "stock_weight_kg"}
    integer_fields = {
        "bars_used", "total_pieces", "useful_mm", "kerf_loss_mm",
        "trim_loss_mm", "reusable_offcut_mm", "reusable_offcuts",
        "scrap_mm", "total_consumption_mm",
    }
    for field, value in totals.items():
        # These values are derived by this validator, not trusted from the
        # engine.  If an engine supplies them, check them when present;
        # absence remains compatible with the phone schema.
        if field in derived_only and field not in engine_totals:
            continue
        if field in {"utilisation_pct", "waste_pct"}:
            if not _close(engine_totals.get(field), value):
                raise ResultValidationError(f"result totals disagree on {field}")
        elif field == "total_pieces" and field not in engine_totals:
            # Older phone JSON did not carry this aggregate.  It is derivable
            # from the already checked groups, so retain read compatibility.
            continue
        elif field in mass_fields:
            if not _close(engine_totals.get(field), value, tolerance=1e-9):
                raise ResultValidationError(f"result totals disagree on {field}")
        elif field in integer_fields:
            # bool is an int subclass in Python; do not let True masquerade as
            # a one-bar (or otherwise valid) engine total.
            if not _int(engine_totals.get(field)) or engine_totals[field] != value:
                raise ResultValidationError(f"result totals disagree on {field}")
        else:
            raise ResultValidationError(f"unsupported result total field {field}")

    if all(group["optimality"] == "PROVEN_OPTIMAL" for group in summaries):
        optimisation = "proven"
    elif any(group["optimality"] == "FEASIBLE" for group in summaries):
        optimisation = "feasible"
    else:
        optimisation = "best_found"
    return {
        "status": "checked",
        # Exportability here means that the arithmetic and any supplied proof
        # were checked.  It is deliberately not an engineering approval: the
        # optimisation state remains visible and feasible gaps are not hidden.
        "exportable": True,
        "groups": summaries,
        "totals": totals,
        "certificates_verified": sum(1 for group in summaries if group["certificate_verified"]),
        "optimisation": optimisation,
        "calculation": "checked",
        "engineering_input": "not_checked",
        "mass_formula": "nominal d²/162 kg/m; not a weighbridge certificate",
    }
