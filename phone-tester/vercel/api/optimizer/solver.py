"""Pattern-based 1D cutting-stock solver for rebar.

The primary engine is Gilmore-Gomory column generation with an integer
restricted master.  Small instances can instead be solved exactly by a capped
 demand-bounded dynamic program.  Every optimality label is backed by a
recomputable certificate; a heuristic plan is never promoted to an optimality
claim merely because it happens to match an unchecked LP value.

Grouped representation: demands are ``(length_mm -> quantity)`` pairs.  The
app's accounting model charges ``length + kerf`` for every piece and charges
``trim`` once per stock bar.  All lengths are integer millimetres.

Optimality labels:
  - PROVEN_OPTIMAL: feasible bars equal a verified lower bound.
  - BEST_FOUND: converged column generation with a gap to the verified bound.
  - FEASIBLE: heuristic or non-converged search with a gap to the bound.
"""
from __future__ import annotations

import math
import time
from collections import deque
from dataclasses import dataclass, field

try:
    from .certificate import (
        CertificateError,
        ExactDPUnavailable,
        certified_lower_bound,
        combine_certificates,
        dual_certificate,
        exact_dp_certificate,
        volume_bound as exact_volume_bound,
        volume_certificate,
        verify_certificate,
    )
except ImportError:  # direct script execution
    from certificate import (
        CertificateError,
        ExactDPUnavailable,
        certified_lower_bound,
        combine_certificates,
        dual_certificate,
        exact_dp_certificate,
        volume_bound as exact_volume_bound,
        volume_certificate,
        verify_certificate,
    )

EPS = 1e-6


@dataclass
class BarPlan:
    """One stock bar: piece lengths in cut order and accounting."""

    pieces: list[int]
    remainder_mm: int
    reusable: bool
    utilisation_pct: float


@dataclass
class SolveResult:
    bars: list[BarPlan]
    bars_used: int
    total_pieces: int
    useful_mm: int
    kerf_loss_mm: int
    trim_loss_mm: int
    reusable_offcut_mm: int
    scrap_mm: int
    total_consumption_mm: int
    utilisation_pct: float
    waste_pct: float
    lower_bound_bars: int
    lp_bound: float | None
    optimality: str
    gap_pct: float | None
    solver: str
    runtime_s: float
    patterns_generated: int = 0
    cg_iterations: int = 0
    converged: bool = False
    error: str | None = None
    certificate: dict | None = None
    warnings: list[str] = field(default_factory=list)

    def to_dict(self) -> dict:
        return {
            "bars_used": self.bars_used,
            "total_pieces": self.total_pieces,
            "useful_mm": self.useful_mm,
            "kerf_loss_mm": self.kerf_loss_mm,
            "trim_loss_mm": self.trim_loss_mm,
            "reusable_offcut_mm": self.reusable_offcut_mm,
            "scrap_mm": self.scrap_mm,
            "total_consumption_mm": self.total_consumption_mm,
            "utilisation_pct": round(self.utilisation_pct, 2),
            "waste_pct": round(self.waste_pct, 2),
            "lower_bound_bars": self.lower_bound_bars,
            "lp_bound": round(self.lp_bound, 4) if self.lp_bound is not None else None,
            "optimality": self.optimality,
            "gap_pct": round(self.gap_pct, 2) if self.gap_pct is not None else None,
            "solver": self.solver,
            "runtime_s": round(self.runtime_s, 3),
            "patterns_generated": self.patterns_generated,
            "cg_iterations": self.cg_iterations,
            "converged": self.converged,
            "error": self.error,
            "certificate": self.certificate,
            "warnings": list(self.warnings),
            "bars": [
                {
                    "pieces_mm": b.pieces,
                    "remainder_mm": b.remainder_mm,
                    "reusable": b.reusable,
                    "utilisation_pct": round(b.utilisation_pct, 2),
                }
                for b in self.bars
            ],
        }


def _validate(lengths: list[int], demands: list[int], stock_len: int,
              kerf: int, trim: int, min_reusable: int) -> None:
    if not isinstance(stock_len, int) or isinstance(stock_len, bool) or stock_len <= 0:
        raise ValueError("stock_len must be a positive integer")
    if not all(isinstance(value, int) and not isinstance(value, bool)
               for value in (kerf, trim, min_reusable)):
        raise ValueError("kerf, trim and min_reusable must be integers")
    if kerf < 0 or trim < 0 or min_reusable < 0:
        raise ValueError("kerf, trim and min_reusable must be >= 0")
    if len(lengths) != len(demands):
        raise ValueError("lengths and demands must have equal length")
    if not lengths:
        raise ValueError("no demand lengths provided")
    for length, quantity in zip(lengths, demands):
        if not isinstance(length, int) or isinstance(length, bool) or length <= 0:
            raise ValueError(f"length must be a positive integer, got {length}")
        if not isinstance(quantity, int) or isinstance(quantity, bool) or quantity <= 0:
            raise ValueError(f"quantity must be a positive integer, got {quantity}")
        if length + kerf > stock_len - trim:
            raise ValueError(
                f"piece {length}mm + kerf {kerf}mm exceeds usable stock "
                f"{stock_len - trim}mm; choose a longer stock bar"
            )


def _is_reusable(remainder: int, min_reusable: int) -> bool:
    # Zero is not a physical offcut, even when the configured threshold is zero.
    return remainder > 0 and remainder >= min_reusable


def _build_bars(patterns: list[list[int]], counts: list[int],
                lengths: list[int], stock_len: int, kerf: int, trim: int,
                min_reusable: int) -> list[BarPlan]:
    bars: list[BarPlan] = []
    for pattern, count in zip(patterns, counts):
        for _ in range(count):
            pieces: list[int] = []
            for i, amount in enumerate(pattern):
                pieces.extend([lengths[i]] * amount)
            used = sum(piece + kerf for piece in pieces) + trim
            remainder = stock_len - used
            bars.append(BarPlan(
                pieces=pieces,
                remainder_mm=remainder,
                reusable=_is_reusable(remainder, min_reusable),
                utilisation_pct=(sum(pieces) / stock_len * 100.0) if stock_len else 0.0,
            ))
    return bars


def _summarise(bars: list[BarPlan], stock_len: int, kerf: int, trim: int,
               lower_bound: int, lp_bound: float | None, optimality: str,
               solver: str, runtime_s: float, patterns: int = 0,
               iters: int = 0, converged: bool = False,
               certificate: dict | None = None,
               warnings: list[str] | None = None) -> SolveResult:
    total_pieces = sum(len(bar.pieces) for bar in bars)
    useful = sum(sum(bar.pieces) for bar in bars)
    kerf_loss = kerf * total_pieces
    trim_loss = trim * len(bars)
    reusable = sum(bar.remainder_mm for bar in bars if bar.reusable)
    scrap = sum(bar.remainder_mm for bar in bars if not bar.reusable)
    consumption = len(bars) * stock_len
    if useful + kerf_loss + trim_loss + reusable + scrap != consumption:
        raise RuntimeError("waste accounting invariant violated")
    gap = (len(bars) - lower_bound) / len(bars) * 100.0 if bars else 0.0
    return SolveResult(
        bars=bars,
        bars_used=len(bars),
        total_pieces=total_pieces,
        useful_mm=useful,
        kerf_loss_mm=kerf_loss,
        trim_loss_mm=trim_loss,
        reusable_offcut_mm=reusable,
        scrap_mm=scrap,
        total_consumption_mm=consumption,
        utilisation_pct=useful / consumption * 100.0 if consumption else 0.0,
        waste_pct=(scrap + kerf_loss + trim_loss) / consumption * 100.0 if consumption else 0.0,
        lower_bound_bars=lower_bound,
        lp_bound=lp_bound,
        optimality=optimality,
        gap_pct=gap,
        solver=solver,
        runtime_s=runtime_s,
        patterns_generated=patterns,
        cg_iterations=iters,
        converged=converged,
        certificate=certificate,
        warnings=list(warnings or []),
    )


def _volume_bound(lengths: list[int], demands: list[int], stock_len: int,
                  kerf: int, trim: int) -> int:
    return exact_volume_bound(lengths, demands, stock_len, kerf, trim)


def _used(pieces: list[int], kerf: int) -> int:
    return sum(pieces) + kerf * len(pieces)


def _repack(bars: list[list[int]], usable: int, kerf: int,
            max_rounds: int = 200) -> list[list[int]]:
    """Bar-elimination local search without changing the demanded pieces."""
    bars = [list(bar) for bar in bars]
    for _ in range(max_rounds):
        if len(bars) <= 1:
            break
        order = sorted(range(len(bars)), key=lambda i: -_used(bars[i], kerf))
        improved = False
        for index in reversed(order):
            source = bars[index]
            others = [bar for j, bar in enumerate(bars) if j != index]
            spare = [usable - _used(bar, kerf) for bar in others]
            moved = True
            placement = []
            for piece in sorted(source, reverse=True):
                need = piece + kerf
                best_j, best_left = -1, None
                for j, remaining in enumerate(spare):
                    if remaining >= need and (best_left is None or remaining - need < best_left):
                        best_j, best_left = j, remaining - need
                if best_j < 0:
                    moved = False
                    break
                placement.append((best_j, piece))
                spare[best_j] -= need
            if moved:
                for j, piece in placement:
                    others[j].append(piece)
                bars = others
                improved = True
                break
        if not improved:
            break
    return bars


def heuristic_solve(lengths: list[int], demands: list[int], stock_len: int,
                    kerf: int = 0, trim: int = 0, min_reusable: int = 0,
                    time_budget_s: float = 30.0) -> SolveResult:
    """Best-Fit Decreasing over individual pieces, with an honest label."""
    started = time.time()
    _validate(lengths, demands, stock_len, kerf, trim, min_reusable)
    usable = stock_len - trim
    pieces: list[int] = []
    for length, quantity in zip(lengths, demands):
        pieces.extend([length] * quantity)
    pieces.sort(reverse=True)
    bins: list[list[int]] = []
    remaining: list[int] = []
    for piece in pieces:
        need = piece + kerf
        best_index, best_remaining = -1, None
        for index, space in enumerate(remaining):
            if space >= need and (best_remaining is None or space < best_remaining):
                best_index, best_remaining = index, space
        if best_index >= 0:
            bins[best_index].append(piece)
            remaining[best_index] -= need
        else:
            bins.append([piece])
            remaining.append(usable - need)
    bins = _repack(bins, usable, kerf)
    bars = []
    for bar in bins:
        remainder = usable - sum(piece + kerf for piece in bar)
        bars.append(BarPlan(
            pieces=list(bar),
            remainder_mm=remainder,
            reusable=_is_reusable(remainder, min_reusable),
            utilisation_pct=sum(bar) / stock_len * 100.0,
        ))
    certificate = volume_certificate(lengths, demands, stock_len, kerf, trim)
    lower_bound = certified_lower_bound(certificate)
    if len(bars) < lower_bound:
        raise RuntimeError("heuristic plan is below its verified lower bound")
    optimality = "PROVEN_OPTIMAL" if len(bars) == lower_bound else "FEASIBLE"
    return _summarise(
        bars, stock_len, kerf, trim, lower_bound, None, optimality,
        "heuristic-bfd (pure python)", time.time() - started,
        certificate=certificate,
    )


def _bounded_price(eff: list[int], duals: list[float], capacity: int,
                   demands: list[int]) -> tuple[float, list[int]]:
    """Exact demand-bounded pricing, used only when the fast column is unusable.

    The monotone-queue recurrence is O(types * capacity), but its choice tables
    and Python deque operations make it more expensive than ordinary pricing.
    Keeping it as a fallback is important for large BBS groups, where nearly
    all demands are already larger than a single bar can consume.
    """
    dp = [0.0] * (capacity + 1)
    choices: list[list[int]] = []
    for i, (weight, value) in enumerate(zip(eff, duals)):
        limit = min(demands[i], capacity // weight)
        new = [0.0] * (capacity + 1)
        choice = [0] * (capacity + 1)
        for remainder in range(min(weight, capacity + 1)):
            queue: deque[tuple[int, float]] = deque()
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
                choice[current] = sequence - first
                sequence += 1
                current += weight
        choices.append(choice)
        dp = new

    pattern = [0] * len(eff)
    current = capacity
    for i in range(len(eff) - 1, -1, -1):
        amount = choices[i][current]
        pattern[i] = amount
        current -= amount * eff[i]
    if current < 0 or any(pattern[i] > demands[i] for i in range(len(eff))):
        raise RuntimeError("bounded pricing reconstruction failed")
    value = sum(pattern[i] * duals[i] for i in range(len(eff)))
    if abs(value - dp[capacity]) > 1e-5 * max(1.0, abs(dp[capacity])):
        raise RuntimeError("bounded pricing value reconstruction failed")
    return dp[capacity], pattern


def _enumerate_near_optimal(eff: list[int], duals: list[float], capacity: int,
                            threshold: float, limit: int = 4000,
                            deadline: float | None = None,
                            demands_i: list[int] | None = None
                            ) -> tuple[list[list[int]], bool]:
    """Enumerate demand-bounded columns near the current dual optimum."""
    m = len(eff)
    if demands_i is None:
        demands_i = [capacity // weight for weight in eff]
    # This suffix DP is an upper bound (it may allow more pieces than demand),
    # so it is safe for pruning; the DFS itself enforces the actual limits.
    suffix: list[list[float]] = [[0.0] * (capacity + 1) for _ in range(m + 1)]
    for i in range(m - 1, -1, -1):
        previous, current, weight, dual = suffix[i + 1], suffix[i], eff[i], duals[i]
        for space in range(capacity + 1):
            best = previous[space]
            if space >= weight:
                best = max(best, current[space - weight] + dual)
            current[space] = best

    output: list[list[int]] = []
    complete = [True]
    counts = [0] * m
    tolerance = 1e-7

    def dfs(i: int, space: int, value: float) -> None:
        if len(output) >= limit or (deadline is not None and time.time() > deadline):
            complete[0] = False
            return
        if value + suffix[i][space] < threshold - tolerance:
            return
        if i == m:
            if any(counts):
                output.append(list(counts))
            return
        weight = eff[i]
        maximum = min(space // weight, demands_i[i])
        for amount in range(maximum + 1):
            counts[i] = amount
            dfs(i + 1, space - amount * weight, value + amount * duals[i])
            if len(output) >= limit or (deadline is not None and time.time() > deadline):
                complete[0] = False
                break
        counts[i] = 0

    dfs(0, capacity, 0.0)
    return output, complete[0]


def _exact_small_solve(lengths: list[int], demands: list[int], stock_len: int,
                       kerf: int, trim: int, min_reusable: int,
                       started: float, time_budget_s: float) -> SolveResult | None:
    """Try the capped exact DP without consuming the whole CG time budget."""
    # A small fraction of the budget is enough for the known regressions.  If
    # the exact search is too expensive, CG gets the remaining time below.
    exact_deadline = started + min(2.0, max(0.05, time_budget_s * 0.25))
    try:
        certificate = exact_dp_certificate(
            lengths, demands, stock_len, kerf, trim, deadline=exact_deadline
        )
        selected = [item["counts"] for item in certificate["selected_patterns"]]
        selected_counts = [item["bars"] for item in certificate["selected_patterns"]]
        bars = _build_bars(selected, selected_counts, lengths, stock_len, kerf,
                           trim, min_reusable)
        lower_bound = int(certificate["optimal_bars"])
        if len(bars) != lower_bound:
            raise CertificateError("exact-DP plan does not match its optimum")
        return _summarise(
            bars, stock_len, kerf, trim, lower_bound, None, "PROVEN_OPTIMAL",
            "exact demand DP (pattern enumeration)", time.time() - started,
            patterns=certificate["pattern_count"], converged=True,
            certificate=certificate,
        )
    except (ExactDPUnavailable, CertificateError, ValueError, ArithmeticError):
        return None


def column_generation_solve(lengths: list[int], demands: list[int], stock_len: int,
                            kerf: int = 0, trim: int = 0, min_reusable: int = 0,
                            time_budget_s: float = 45.0,
                            ip_time_limit_s: float = 1.0) -> SolveResult:
    """Solve with capped exact DP when tractable, otherwise CG + integer master."""
    started = time.time()
    _validate(lengths, demands, stock_len, kerf, trim, min_reusable)
    exact = _exact_small_solve(lengths, demands, stock_len, kerf, trim,
                               min_reusable, started, time_budget_s)
    if exact is not None:
        return exact

    from ortools.linear_solver import pywraplp  # noqa: F401  (checked by caller)

    m = len(lengths)
    effective = [length + kerf for length in lengths]
    capacity = stock_len - trim
    patterns: list[list[int]] = []
    for i in range(m):
        pattern = [0] * m
        pattern[i] = 1
        patterns.append(pattern)
    for i in range(m):
        pattern = [0] * m
        pattern[i] = min(demands[i], capacity // effective[i])
        if pattern[i] >= 1 and pattern not in patterns:
            patterns.append(pattern)

    # Reuse one LP model as columns are added.  Recreating a dense master for
    # every pricing iteration is needlessly expensive on large BBS groups.
    lp_solver = pywraplp.Solver.CreateSolver("GLOP")
    if lp_solver is None:
        raise RuntimeError("GLOP solver unavailable")
    lp_solver.SetSolverSpecificParametersAsString("use_dual_simplex: true")
    constraints = [
        lp_solver.RowConstraint(demands[i], demands[i], f"demand_{i}")
        for i in range(m)
    ]
    variables = []
    lp_solver.Minimize(0)

    def add_new_patterns() -> None:
        for k in range(len(variables), len(patterns)):
            variable = lp_solver.NumVar(0, lp_solver.infinity(), f"x{k}")
            variables.append(variable)
            lp_solver.Objective().SetCoefficient(variable, 1.0)
            for i, constraint in enumerate(constraints):
                constraint.SetCoefficient(variable, patterns[k][i])

    add_new_patterns()
    converged = False
    lp_objective: float | None = None
    last_duals: list[float] | None = None
    iterations = 0
    deadline = started + time_budget_s

    while True:
        iterations += 1
        if time.time() > deadline:
            break
        add_new_patterns()
        if lp_solver.Solve() != pywraplp.Solver.OPTIMAL:
            break
        lp_objective = sum(variable.solution_value() for variable in variables)
        duals = [constraint.dual_value() for constraint in constraints]
        last_duals = duals

        # Fast unbounded pricing is a safe search aid.  If its best value is
        # at most one, demand-bounded pricing cannot exceed it either, so the
        # restricted master is converged even when the returned column would
        # contain more pieces than the job needs.  Otherwise, an over-demand
        # column is not useful to an exact-demand master; price again with the
        # actual demand limits before deciding whether to add it.
        dp = [0.0] * (capacity + 1)
        choice: list[int | None] = [None] * (capacity + 1)
        for space in range(capacity + 1):
            best, best_type = dp[space], None
            for i in range(m):
                if effective[i] <= space and dp[space - effective[i]] + duals[i] > best + 1e-9:
                    best = dp[space - effective[i]] + duals[i]
                    best_type = i
            dp[space], choice[space] = best, best_type
        pattern = [0] * m
        space = capacity
        while space > 0 and choice[space] is not None:
            pattern[choice[space]] += 1
            space -= effective[choice[space]]
        pricing_value = sum(duals[i] * pattern[i] for i in range(m))
        if pricing_value <= 1 + EPS:
            converged = True
            break
        if any(pattern[i] > demands[i] for i in range(m)):
            pricing_value, pattern = _bounded_price(effective, duals, capacity, demands)
            if pricing_value <= 1 + EPS:
                converged = True
                break
        if pattern in patterns:
            # A repeated column with positive reduced cost is a numerical
            # stall, not proof that the full master has converged.
            converged = False
            break
        patterns.append(pattern)

    pool = [list(pattern) for pattern in patterns]
    if converged and lp_objective is not None and last_duals is not None:
        enumeration_deadline = min(deadline + 10.0, time.time() + 10.0)
        extra, _ = _enumerate_near_optimal(
            effective, last_duals, capacity, 1.0 - 1e-6, 4000,
            enumeration_deadline, demands,
        )
        seen = {tuple(pattern) for pattern in pool}
        for pattern in extra:
            key = tuple(pattern)
            if key not in seen:
                seen.add(key)
                pool.append(pattern)

    integer_solver = pywraplp.Solver.CreateSolver("SCIP") or pywraplp.Solver.CreateSolver("CBC")
    if integer_solver is None:
        raise RuntimeError("no MIP solver (SCIP/CBC) available")
    integer_solver.SetTimeLimit(int(ip_time_limit_s * 1000))
    variables = [integer_solver.IntVar(0, integer_solver.infinity(), f"xi{k}") for k in range(len(pool))]
    for i in range(m):
        integer_solver.Add(sum(pool[k][i] * variables[k] for k in range(len(pool))) == demands[i])
    integer_solver.Minimize(sum(variables))
    status = integer_solver.Solve()
    if status not in (pywraplp.Solver.OPTIMAL, pywraplp.Solver.FEASIBLE):
        fallback = heuristic_solve(lengths, demands, stock_len, kerf, trim,
                                   min_reusable, time_budget_s)
        fallback.warnings.append(f"integer master status={status}; heuristic fallback used")
        return fallback
    counts = [int(round(variable.solution_value())) for variable in variables]
    if any(abs(variable.solution_value() - count) > 1e-5 for variable, count in zip(variables, counts)):
        fallback = heuristic_solve(lengths, demands, stock_len, kerf, trim,
                                   min_reusable, time_budget_s)
        fallback.warnings.append("integer master returned a non-integral solution; heuristic fallback used")
        return fallback
    bars = _build_bars(pool, counts, lengths, stock_len, kerf, trim, min_reusable)

    improved = _repack([bar.pieces for bar in bars], capacity, kerf)
    alternative = heuristic_solve(lengths, demands, stock_len, kerf, trim,
                                  min_reusable, time_budget_s)
    candidates = [
        (len(bars), [bar.pieces for bar in bars]),
        (len(improved), improved),
        (len(alternative.bars), [bar.pieces for bar in alternative.bars]),
    ]
    best_count = min(candidate[0] for candidate in candidates)
    chosen = next(candidate[1] for candidate in candidates if candidate[0] == best_count)
    bars = [
        BarPlan(
            pieces=list(bar),
            remainder_mm=capacity - _used(bar, kerf),
            reusable=_is_reusable(capacity - _used(bar, kerf), min_reusable),
            utilisation_pct=sum(bar) / stock_len * 100.0,
        )
        for bar in chosen
    ]

    warnings: list[str] = []
    proofs = [volume_certificate(lengths, demands, stock_len, kerf, trim)]
    lower_bounds = [certified_lower_bound(proofs[0])]
    if last_duals is not None:
        try:
            dual_proof = dual_certificate(
                lengths, demands, stock_len, kerf, trim, last_duals
            )
            lower_bounds.append(certified_lower_bound(dual_proof))
            proofs.append(dual_proof)
        except (CertificateError, ValueError, ArithmeticError) as exc:
            warnings.append(f"dual certificate rejected; using counting bound: {exc}")
    lower_bound = max(lower_bounds)
    if len(bars) < lower_bound:
        raise RuntimeError("internal error: certified lower bound exceeds feasible plan")
    certificate = combine_certificates(proofs)
    optimality = "PROVEN_OPTIMAL" if len(bars) == lower_bound else (
        "BEST_FOUND" if converged else "FEASIBLE"
    )
    lp_bound = lp_objective if converged and lp_objective is not None else None

    import ortools
    solver_name = f"column-generation (ortools {ortools.__version__})"
    return _summarise(
        bars, stock_len, kerf, trim, lower_bound, lp_bound, optimality,
        solver_name, time.time() - started, patterns=len(pool),
        iters=iterations, converged=converged, certificate=certificate,
        warnings=warnings,
    )


def solve_group(lengths: list[int], demands: list[int], stock_len: int,
                kerf: int = 0, trim: int = 0, min_reusable: int = 0,
                time_budget_s: float = 45.0) -> SolveResult:
    """Solve one diameter/grade group, retaining a valid heuristic fallback."""
    try:
        return column_generation_solve(lengths, demands, stock_len, kerf, trim,
                                       min_reusable, time_budget_s)
    except ImportError:
        return heuristic_solve(lengths, demands, stock_len, kerf, trim,
                               min_reusable, time_budget_s)
    except Exception as exc:
        fallback = heuristic_solve(lengths, demands, stock_len, kerf, trim,
                                   min_reusable, time_budget_s)
        fallback.warnings.append(f"column generation failed ({exc}); heuristic fallback used")
        return fallback


def _finalize_job(groups: list[dict], output_groups: list[dict], totals: dict,
                  stock_len: int, kerf: int, trim: int, min_reusable: int) -> dict:
    """Independently validate a job before marking it exportable."""
    try:
        from .validation import ResultValidationError, validate_result
    except ImportError:
        from validation import ResultValidationError, validate_result
    job = {
        "stock_len_mm": stock_len,
        "kerf_mm": kerf,
        "trim_mm": trim,
        "min_reusable_offcut_mm": min_reusable,
        "groups": groups,
    }
    result = {"groups": output_groups, "totals": totals}
    try:
        checked = validate_result(job, result)
    except ResultValidationError as exc:
        result["validation"] = {
            "status": "INVALID_RESULT",
            "exportable": False,
            "errors": list(exc.errors),
        }
        return result
    except Exception as exc:
        # Validation is a safety boundary.  Unexpected malformed input must not
        # become a downloadable plan merely because the solver produced bars.
        result["validation"] = {
            "status": "INVALID_RESULT",
            "exportable": False,
            "errors": [f"independent validation failed: {type(exc).__name__}: {exc}"],
        }
        return result
    result["validation"] = {
        "status": "checked",
        "exportable": checked["exportable"],
        "certificates_verified": checked["certificates_verified"],
        "calculation": checked["calculation"],
        "optimisation": checked["optimisation"],
        "engineering_input": checked["engineering_input"],
        "mass_formula": checked["mass_formula"],
        "groups": checked["groups"],
        "totals": checked["totals"],
    }
    return result


def solve_job(groups: list[dict], stock_len: int, kerf: int = 0, trim: int = 0,
              min_reusable: int = 0, time_budget_s: float = 45.0,
              mode: str = "optimizer") -> dict:
    """Solve all diameter/grade groups and independently validate the job.

    ``mode='heuristic'`` uses the same result schema and validation as the
    optimizer path, so server exports cannot accidentally bypass final checks.
    """
    if mode not in {"optimizer", "heuristic"}:
        raise ValueError("mode must be optimizer or heuristic")
    output_groups = []
    total_bars = total_pieces = total_useful = total_kerf = total_trim = 0
    total_reusable = total_scrap = total_consumption = 0
    for group in groups:
        if mode == "heuristic":
            result = heuristic_solve(
                group["lengths"], group["quantities"], stock_len, kerf, trim,
                min_reusable, time_budget_s,
            )
        else:
            result = solve_group(
                group["lengths"], group["quantities"], stock_len, kerf, trim,
                min_reusable, time_budget_s,
            )
        item = result.to_dict()
        item.update({"diameter": group.get("diameter"), "grade": group.get("grade")})
        output_groups.append(item)
        total_bars += result.bars_used
        total_pieces += result.total_pieces
        total_useful += result.useful_mm
        total_kerf += result.kerf_loss_mm
        total_trim += result.trim_loss_mm
        total_reusable += result.reusable_offcut_mm
        total_scrap += result.scrap_mm
        total_consumption += result.total_consumption_mm
    totals = {
        "bars_used": total_bars,
        "total_pieces": total_pieces,
        "useful_mm": total_useful,
        "kerf_loss_mm": total_kerf,
        "trim_loss_mm": total_trim,
        "reusable_offcut_mm": total_reusable,
        "scrap_mm": total_scrap,
        "total_consumption_mm": total_consumption,
        "utilisation_pct": round(total_useful / total_consumption * 100, 2) if total_consumption else 0.0,
        "waste_pct": round((total_scrap + total_kerf + total_trim) / total_consumption * 100, 2) if total_consumption else 0.0,
    }
    return _finalize_job(groups, output_groups, totals, stock_len, kerf, trim,
                         min_reusable)
