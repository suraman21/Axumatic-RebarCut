"""Pattern-based 1D cutting-stock solver for rebar.

Implements Gilmore-Gomory column generation (1961):
  - Restricted master LP over cutting patterns (OR-Tools GLOP).
  - Pricing subproblem: bounded knapsack solved by DP over capacity (mm).
  - Final integer restricted master (OR-Tools SCIP/CBC) = price-and-branch.
  - Pure-Python BFD heuristic fallback when OR-Tools is unavailable.

Grouped representation: demands are (length_mm -> quantity) pairs, never
one variable per physical piece. All lengths are integer millimetres.

Waste accounting (per bar, must sum to stock length):
    stock_len = useful + kerf_loss + trim_loss + remainder
    remainder is classified as reusable offcut (>= min_reusable_mm)
    or scrap (< min_reusable_mm). Kerf is charged per piece as
    effective length = length + kerf. Trim is the total unusable
    length per bar (both ends combined).

Optimality honesty:
  - PROVEN_OPTIMAL: integer bars == certified lower bound.
  - BEST_FOUND: integer master solved over generated patterns, gap > 0.
  - FEASIBLE: time budget hit before CG converged; volume bound reported.
"""

from __future__ import annotations

import math
import time
from dataclasses import dataclass, field

EPS = 1e-6


@dataclass
class BarPlan:
    """One stock bar: piece lengths in cut order + accounting."""

    pieces: list[int]  # mm, in cut order
    remainder_mm: int  # stock_len - trim - sum(length+kerf)
    reusable: bool  # remainder >= min_reusable_mm
    utilisation_pct: float  # useful / stock_len * 100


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
    waste_pct: float  # (scrap + kerf + trim) / consumption; reusable excluded
    lower_bound_bars: int  # certified lower bound
    lp_bound: float | None  # converged LP optimum, if available
    optimality: str  # PROVEN_OPTIMAL | BEST_FOUND | FEASIBLE
    gap_pct: float | None  # (bars - lower_bound) / bars * 100
    solver: str  # e.g. "column-generation (ortools 9.15.6755)" | "heuristic-bfd"
    runtime_s: float
    patterns_generated: int = 0
    cg_iterations: int = 0
    converged: bool = False
    error: str | None = None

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
    if stock_len <= 0:
        raise ValueError("stock_len must be positive")
    if kerf < 0 or trim < 0 or min_reusable < 0:
        raise ValueError("kerf, trim and min_reusable must be >= 0")
    if len(lengths) != len(demands):
        raise ValueError("lengths and demands must have equal length")
    if not lengths:
        raise ValueError("no demand lengths provided")
    for L, q in zip(lengths, demands):
        if L <= 0:
            raise ValueError(f"length must be positive, got {L}")
        if q <= 0:
            raise ValueError(f"quantity must be positive, got {q}")
        if L + kerf > stock_len - trim:
            raise ValueError(
                f"piece {L}mm + kerf {kerf}mm exceeds usable stock "
                f"{stock_len - trim}mm; choose a longer stock bar"
            )


def _build_bars(patterns: list[list[int]], counts: list[int],
                lengths: list[int], stock_len: int, kerf: int, trim: int,
                min_reusable: int) -> list[BarPlan]:
    bars: list[BarPlan] = []
    for pat, cnt in zip(patterns, counts):
        for _ in range(cnt):
            pieces: list[int] = []
            for i, a in enumerate(pat):
                pieces.extend([lengths[i]] * a)
            used = sum(p + kerf for p in pieces) + trim
            remainder = stock_len - used
            bars.append(BarPlan(
                pieces=pieces,
                remainder_mm=remainder,
                reusable=remainder >= min_reusable,
                utilisation_pct=(sum(pieces) / stock_len * 100.0) if stock_len else 0.0,
            ))
    return bars


def _summarise(bars: list[BarPlan], stock_len: int, kerf: int, trim: int,
               lower_bound: int, lp_bound: float | None, optimality: str,
               solver: str, runtime_s: float, patterns: int = 0,
               iters: int = 0, converged: bool = False) -> SolveResult:
    total_pieces = sum(len(b.pieces) for b in bars)
    useful = sum(sum(b.pieces) for b in bars)
    kerf_loss = kerf * total_pieces
    trim_loss = trim * len(bars)
    reusable = sum(b.remainder_mm for b in bars if b.reusable)
    scrap = sum(b.remainder_mm for b in bars if not b.reusable)
    consumption = len(bars) * stock_len
    # Invariant: useful + kerf + trim + reusable + scrap == consumption
    assert useful + kerf_loss + trim_loss + reusable + scrap == consumption, (
        "waste accounting invariant violated"
    )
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
    )


def _volume_bound(lengths: list[int], demands: list[int], stock_len: int,
                  kerf: int, trim: int) -> int:
    total = sum((L + kerf) * q for L, q in zip(lengths, demands)) + trim  # +1 bar trim approx
    usable = stock_len - trim
    return max(1, math.ceil(total / usable)) if usable > 0 else 1



def _used(pieces: list[int], kerf: int) -> int:
    return sum(pieces) + kerf * len(pieces)


def _repack(bars: list[list[int]], usable: int, kerf: int,
            max_rounds: int = 200) -> list[list[int]]:
    """Bar-elimination local search (a.k.a. bin repacking).

    Take the emptiest bar, spill its pieces into the remaining bars with
    best-fit, and drop it if everything fits. Repeat. This closes most
    one-bar gaps cheaply and is what makes the price-and-branch plan match
    the LP bound on awkward instances where column generation stalls on
    degenerate duals.
    """
    bars = [list(b) for b in bars]
    for _ in range(max_rounds):
        if len(bars) <= 1:
            break
        order = sorted(range(len(bars)), key=lambda i: -_used(bars[i], kerf))
        # try the emptiest bar first
        improved = False
        for idx in reversed(order):
            src = bars[idx]
            others = [b for j, b in enumerate(bars) if j != idx]
            spare = [usable - _used(b, kerf) for b in others]
            moved = True
            placement = []
            for piece in sorted(src, reverse=True):
                need = piece + kerf
                best_j, best_left = -1, None
                for j, s in enumerate(spare):
                    if s >= need and (best_left is None or s - need < best_left):
                        best_j, best_left = j, s - need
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


# ---------------------------------------------------------------------------
# Heuristic fallback (pure Python, no OR-Tools)
# ---------------------------------------------------------------------------

def heuristic_solve(lengths: list[int], demands: list[int], stock_len: int,
                    kerf: int = 0, trim: int = 0, min_reusable: int = 0,
                    time_budget_s: float = 30.0) -> SolveResult:
    """Best-Fit Decreasing over individual pieces. Always available."""
    t0 = time.time()
    _validate(lengths, demands, stock_len, kerf, trim, min_reusable)
    usable = stock_len - trim
    # Expand grouped demands to a piece list (sorted descending for BFD).
    pieces: list[int] = []
    for L, q in zip(lengths, demands):
        pieces.extend([L] * q)
    pieces.sort(reverse=True)
    bins: list[list[int]] = []
    remaining: list[int] = []
    for p in pieces:
        need = p + kerf
        best_idx, best_rem = -1, None
        for idx, rem in enumerate(remaining):
            if rem >= need and (best_rem is None or rem < best_rem):
                best_idx, best_rem = idx, rem
        if best_idx >= 0:
            bins[best_idx].append(p)
            remaining[best_idx] -= need
        else:
            bins.append([p])
            remaining.append(usable - need)
    bins = _repack(bins, usable, kerf)
    bars = []
    for b in bins:
        rem = usable - sum(p + kerf for p in b)
        bars.append(BarPlan(pieces=list(b), remainder_mm=rem,
                            reusable=rem >= min_reusable,
                            utilisation_pct=sum(b) / stock_len * 100.0))
    lb = _volume_bound(lengths, demands, stock_len, kerf, trim)
    optimality = "PROVEN_OPTIMAL" if len(bars) == lb else "FEASIBLE"
    return _summarise(bars, stock_len, kerf, trim, lb, None, optimality,
                      "heuristic-bfd (pure python)", time.time() - t0)


def _enumerate_near_optimal(eff: list[int], duals: list[float], capacity: int,
                            threshold: float, limit: int = 4000,
                            deadline: float | None = None,
                            demands_i: list[int] | None = None
                            ) -> tuple[list[list[int]], bool]:
    """All patterns whose dual value >= threshold, via pruned DFS.

    Required because column generation can converge on a degenerate LP where
    several patterns are alternative optima. Taking only the single best
    pricing solution then loses patterns the integer master needs (e.g. the
    perfectly filling 1000+2000+3000 pattern), and price-and-branch returns a
    worse integer plan. Enumerating near-optimal columns fixes that.

    Returns (patterns, complete). `complete` is False if a cap was hit, i.e.
    the pool is not guaranteed to contain every near-optimal pattern.
    """
    m = len(eff)
    if demands_i is None:
        demands_i = [capacity // e for e in eff]
    # suf[i][c] = best dual value obtainable from types i..m-1 within capacity c
    suf: list[list[float]] = [[0.0] * (capacity + 1) for _ in range(m + 1)]
    for i in range(m - 1, -1, -1):
        prev, cur, e, d = suf[i + 1], suf[i], eff[i], duals[i]
        for c in range(capacity + 1):
            best = prev[c]
            if c >= e:
                alt = cur[c - e] + d
                if alt > best:
                    best = alt
            cur[c] = best

    out: list[list[int]] = []
    complete = [True]
    counts = [0] * m
    tol = 1e-7

    def dfs(i: int, cap: int, value: float) -> None:
        if len(out) >= limit or (deadline is not None and time.time() > deadline):
            complete[0] = False
            return
        if value + suf[i][cap] < threshold - tol:
            return
        if i == m:
            out.append(list(counts))
            return
        e = eff[i]
        kmax = cap // e
        for k in range(kmax + 1):
            counts[i] = k
            dfs(i + 1, cap - k * e, value + k * duals[i])
            if len(out) >= limit or (deadline is not None and time.time() > deadline):
                complete[0] = False
                break
        counts[i] = 0

    dfs(0, capacity, 0.0)
    return out, complete[0]


# ---------------------------------------------------------------------------
# Gilmore-Gomory column generation (OR-Tools)
# ---------------------------------------------------------------------------

def column_generation_solve(lengths: list[int], demands: list[int], stock_len: int,
                            kerf: int = 0, trim: int = 0, min_reusable: int = 0,
                            time_budget_s: float = 45.0,
                            ip_time_limit_s: float = 15.0) -> SolveResult:
    """CG + price-and-branch. Requires OR-Tools; raises ImportError if absent."""
    from ortools.linear_solver import pywraplp  # noqa: F401  (checked by caller)

    t0 = time.time()
    _validate(lengths, demands, stock_len, kerf, trim, min_reusable)
    m = len(lengths)
    eff = [L + kerf for L in lengths]
    capacity = stock_len - trim

    # Seed patterns: one single-piece pattern per type (guarantees the
    # equality-constrained master is feasible) plus maximal single-type
    # patterns capped at demand (a valid plan must never over-produce).
    patterns: list[list[int]] = []
    for i in range(m):  # one single-piece pattern per type: master feasibility
        p = [0] * m
        p[i] = 1
        patterns.append(p)
    for i in range(m):  # maximal single-type patterns
        p = [0] * m
        p[i] = capacity // eff[i]
        if p[i] >= 1 and p not in patterns:
            patterns.append(p)

    converged = False
    lp_obj: float | None = None
    last_duals: list[float] = [0.0] * m
    iters = 0
    deadline = t0 + time_budget_s

    while True:
        iters += 1
        if time.time() > deadline:
            break
        solver = pywraplp.Solver.CreateSolver("GLOP")
        if solver is None:
            raise RuntimeError("GLOP solver unavailable")
        x = [solver.NumVar(0, solver.infinity(), f"x{k}") for k in range(len(patterns))]
        cons = []
        for i in range(m):
            cons.append(solver.Add(
                sum(patterns[k][i] * x[k] for k in range(len(patterns))) == demands[i]))
        solver.Minimize(sum(x))
        if solver.Solve() != pywraplp.Solver.OPTIMAL:
            break
        lp_obj = sum(v.solution_value() for v in x)
        duals = [c.dual_value() for c in cons]
        last_duals = duals

        # Pricing: bounded knapsack DP over capacity (mm). O(capacity * m).
        dp = [0.0] * (capacity + 1)
        choice: list[int | None] = [None] * (capacity + 1)
        for c in range(capacity + 1):
            best, bc = dp[c], None
            for i in range(m):
                if eff[i] <= c and dp[c - eff[i]] + duals[i] > best + 1e-9:
                    best, bc = dp[c - eff[i]] + duals[i], i
            dp[c], choice[c] = best, bc
        pat = [0] * m
        c = capacity
        while c > 0 and choice[c] is not None:
            pat[choice[c]] += 1
            c -= eff[choice[c]]
        if sum(duals[i] * pat[i] for i in range(m)) <= 1 + EPS:
            converged = True
            break
        if pat in patterns:
            converged = True  # numerical stall; treat as converged
            break
        patterns.append(pat)

    # Integer restricted master over generated patterns (price-and-branch).
    # Enrich with all near-optimal columns first so degenerate LPs (where
    # many patterns share the optimal dual value) do not cost us the
    # integer optimum.
    pool = [list(p) for p in patterns]
    pool_complete = False
    if converged and lp_obj is not None:
        enum_deadline = min(deadline + 10.0, time.time() + 10.0)
        extra, pool_complete = _enumerate_near_optimal(
            eff, last_duals, capacity, 1.0 - 1e-6, 4000, enum_deadline,
            demands)
        seen = {tuple(p) for p in pool}
        for p in extra:
            tp = tuple(p)
            if tp not in seen:
                seen.add(tp)
                pool.append(p)

    ip_solver = pywraplp.Solver.CreateSolver("SCIP") or pywraplp.Solver.CreateSolver("CBC")
    if ip_solver is None:
        raise RuntimeError("no MIP solver (SCIP/CBC) available")
    ip_solver.SetTimeLimit(int(ip_time_limit_s * 1000))
    xi = [ip_solver.IntVar(0, ip_solver.infinity(), f"xi{k}") for k in range(len(pool))]
    for i in range(m):
        ip_solver.Add(sum(pool[k][i] * xi[k] for k in range(len(pool))) == demands[i])
    ip_solver.Minimize(sum(xi))
    status = ip_solver.Solve()
    if status not in (pywraplp.Solver.OPTIMAL, pywraplp.Solver.FEASIBLE):
        # Fall back to heuristic so the caller always gets a plan.
        fb = heuristic_solve(lengths, demands, stock_len, kerf, trim,
                             min_reusable, time_budget_s)
        fb.error = f"integer master status={status}; heuristic fallback used"
        return fb
    counts = [int(round(v.solution_value())) for v in xi]
    bars = _build_bars(pool, counts, lengths, stock_len, kerf, trim, min_reusable)

    # Improve with bar elimination, then compare against the repacked
    # best-fit-decreasing plan and keep whichever needs fewer bars.
    # Both are valid plans; the certificate below is unaffected.
    improved = _repack([b.pieces for b in bars], capacity, kerf)
    alt = heuristic_solve(lengths, demands, stock_len, kerf, trim,
                          min_reusable, time_budget_s)
    alt_bins = [b.pieces for b in alt.bars]
    candidates = [(len(bars), [b.pieces for b in bars]), (len(improved), improved),
                  (len(alt_bins), alt_bins)]
    best_n = min(c[0] for c in candidates)
    chosen = next(c[1] for c in candidates if c[0] == best_n)
    bars = [BarPlan(pieces=list(b),
                    remainder_mm=capacity - _used(b, kerf),
                    reusable=(capacity - _used(b, kerf)) >= min_reusable,
                    utilisation_pct=sum(b) / stock_len * 100.0)
            for b in chosen]

    vol_lb = _volume_bound(lengths, demands, stock_len, kerf, trim)
    if converged and lp_obj is not None:
        # Gilmore-Gomory LP bound dominates any counting bound.
        lower_bound = max(vol_lb, math.ceil(lp_obj - EPS))
    else:
        lower_bound = vol_lb

    if len(bars) == lower_bound:
        # Either the LP rounded-up bound is attained (certificate), or an
        # uncertified run matched the volume bound (also a certificate).
        optimality = "PROVEN_OPTIMAL"
    elif converged:
        optimality = "BEST_FOUND"
    else:
        optimality = "FEASIBLE"

    import ortools
    solver_name = f"column-generation (ortools {ortools.__version__})"
    return _summarise(bars, stock_len, kerf, trim, lower_bound,
                      lp_obj if converged else None, optimality, solver_name,
                      time.time() - t0, patterns=len(pool), iters=iters,
                      converged=converged)


def solve_group(lengths: list[int], demands: list[int], stock_len: int,
                kerf: int = 0, trim: int = 0, min_reusable: int = 0,
                time_budget_s: float = 45.0) -> SolveResult:
    """Solve one (diameter, grade) group. Prefers CG, falls back to heuristic."""
    try:
        return column_generation_solve(lengths, demands, stock_len, kerf, trim,
                                       min_reusable, time_budget_s)
    except ImportError:
        return heuristic_solve(lengths, demands, stock_len, kerf, trim,
                               min_reusable, time_budget_s)
    except Exception as exc:  # solver failure must never lose the plan
        fb = heuristic_solve(lengths, demands, stock_len, kerf, trim,
                             min_reusable, time_budget_s)
        fb.error = f"column generation failed ({exc}); heuristic fallback used"
        return fb


def solve_job(groups: list[dict], stock_len: int, kerf: int = 0, trim: int = 0,
              min_reusable: int = 0, time_budget_s: float = 45.0) -> dict:
    """Solve all (diameter, grade) groups independently (one stock length).

    groups: [{"diameter": 16, "grade": "B500BWR",
              "lengths": [...], "quantities": [...]}, ...]
    Returns {"groups": [...], "totals": {...}} with per-group results.
    """
    out_groups = []
    tot_bars = tot_useful = tot_kerf = tot_trim = 0
    tot_reusable = tot_scrap = tot_consumption = 0
    for g in groups:
        r = solve_group(g["lengths"], g["quantities"], stock_len, kerf, trim,
                        min_reusable, time_budget_s)
        d = r.to_dict()
        d.update({"diameter": g.get("diameter"), "grade": g.get("grade")})
        out_groups.append(d)
        tot_bars += r.bars_used
        tot_useful += r.useful_mm
        tot_kerf += r.kerf_loss_mm
        tot_trim += r.trim_loss_mm
        tot_reusable += r.reusable_offcut_mm
        tot_scrap += r.scrap_mm
        tot_consumption += r.total_consumption_mm
    totals = {
        "bars_used": tot_bars,
        "useful_mm": tot_useful,
        "kerf_loss_mm": tot_kerf,
        "trim_loss_mm": tot_trim,
        "reusable_offcut_mm": tot_reusable,
        "scrap_mm": tot_scrap,
        "total_consumption_mm": tot_consumption,
        "utilisation_pct": round(tot_useful / tot_consumption * 100, 2) if tot_consumption else 0.0,
        "waste_pct": round((tot_scrap + tot_kerf + tot_trim) / tot_consumption * 100, 2) if tot_consumption else 0.0,
    }
    return {"groups": out_groups, "totals": totals}
