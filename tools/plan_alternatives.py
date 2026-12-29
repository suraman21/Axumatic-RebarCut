#!/usr/bin/env python3
"""Every minimum-bar plan for one group — what else the same steel could be cut into.

A cutting plan answers "how do I cut these bars". It does not answer "is there
another way that leaves me better offcuts" — and for a given bar count there
almost always is. This tool enumerates **all** feasible cutting patterns for one
group, finds the minimum number of stock bars exactly, and lists every plan that
reaches it, with the offcuts each one leaves.

It changes nothing: it reads a plan (or the recorded fixtures) and prints. The
point is evidence. When a customer asks "why this plan?", the answer is a table
of every plan with the same bar count and the reason this one was chosen.

    python tools/plan_alternatives.py --stock 12m
    python tools/plan_alternatives.py --stock 12m --diameter 16 --limit 20
    python tools/plan_alternatives.py --file storage/plans/9c1e7d0b.json --json

Reads the fixtures by default (`tests/fixtures/bbs/job-<stock>.json` and
`engine-<stock>.json`), or any JSON with `groups[].bars[].pieces_mm` — a stored
plan, an engine result, or an API response.

Exit code 0 = enumerated, 2 = the input could not be read or nothing matched.
"""

from __future__ import annotations

import argparse
import json
import sys
from collections import Counter
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
MAX_NODES = 2_000_000
MAX_PLANS_STORED = 2_000
LETTERS = "ABCDEFGHIJKLMNOPQRSTUVWXYZ"


class Budget(Exception):
    """Raised when an enumeration would take too long for a command-line tool."""


# --------------------------------------------------------------- reading input --


def fixtures(stock: str) -> dict:
    job = json.loads((ROOT / "tests/fixtures/bbs" / f"job-{stock}.json").read_text())
    engine = json.loads((ROOT / "tests/fixtures/bbs" / f"engine-{stock}.json").read_text())
    return {"params": job, "groups": engine["result"]["groups"], "totals": engine["result"]["totals"]}


def load(path: Path) -> dict:
    document = json.loads(path.read_text())
    for key in ("plan", "result"):
        if isinstance(document.get(key), dict) and "groups" in document[key]:
            document = document[key]
            break
    if "groups" not in document:
        raise SystemExit(f"{path} does not look like a plan (no groups[])")
    return {
        "params": document.get("params") or {},
        "groups": document["groups"],
        "totals": document.get("totals") or {},
    }


def demand_of(group: dict) -> Counter:
    demand: Counter = Counter()
    for bar in group.get("bars") or []:
        for piece in bar.get("pieces_mm") or []:
            demand[int(piece)] += 1
    return demand


# ------------------------------------------------------------------ the maths --


def feasible_patterns(lengths: list[int], demand: Counter, capacity: int, kerf: int) -> list[tuple[int, ...]]:
    """Every way to fill one bar without over-producing and without exceeding capacity."""
    found: list[tuple[int, ...]] = []
    nodes = [0]

    def walk(index: int, counts: list[int], used: int) -> None:
        nodes[0] += 1
        if nodes[0] > MAX_NODES:
            raise Budget()
        if index == len(lengths):
            if used > 0:
                found.append(tuple(counts))
            return
        step = lengths[index] + kerf
        for count in range(demand[lengths[index]] + 1):
            if used + count * step > capacity:
                break
            counts.append(count)
            walk(index + 1, counts, used + count * step)
            counts.pop()

    walk(0, [], 0)

    return found


def bar_counts(patterns: list[tuple[int, ...]], lengths: list[int], capacity: int, kerf: int) -> list[int]:
    """The offcut each pattern leaves, in the same order."""
    return [
        capacity - sum(pattern[i] * (lengths[i] + kerf) for i in range(len(lengths)))
        for pattern in patterns
    ]


def minimum_bars(demand: Counter, patterns: list[tuple[int, ...]], lengths: list[int]) -> dict[tuple, int]:
    """Fewest bars for every remaining-demand state, exactly (memoised search).

    `memo[state]` is the true minimum, not a bound: the search tries every
    pattern that fits the state and keeps the best, so a plan that ties the
    optimum is provably a minimum-bar plan.
    """
    memo: dict[tuple, int] = {tuple(0 for _ in lengths): 0}
    calls = [0]

    def solve(state: tuple[int, ...]) -> int:
        if state in memo:
            return memo[state]
        calls[0] += 1
        if calls[0] > MAX_NODES:
            raise Budget()
        best = None
        for pattern in patterns:
            if any(pattern[i] > state[i] for i in range(len(lengths))):
                continue
            candidate = 1 + solve(tuple(state[i] - pattern[i] for i in range(len(lengths))))
            if best is None or candidate < best:
                best = candidate
        if best is None:
            raise Budget()  # only reachable when no pattern fits: a single piece always does
        memo[state] = best

        return best

    solve(tuple(demand[length] for length in lengths))

    return memo


def enumerate_plans(
    demand: Counter,
    patterns: list[tuple[int, ...]],
    lengths: list[int],
    memo: dict[tuple, int],
) -> tuple[list[Counter], int]:
    """Every multiset of patterns that uses exactly the minimum number of bars.

    Patterns are visited in index order and only forward, so each multiset is
    produced once. `memo[rest]` is exact, so a branch is abandoned the moment it
    cannot tie the optimum — that is what keeps this from exploring everything.
    """
    full = tuple(demand[length] for length in lengths)
    best = memo[full]
    plans: list[Counter] = []
    total = [0]

    def walk(state: tuple[int, ...], start: int, used: list[int]) -> None:
        if all(value == 0 for value in state):
            total[0] += 1
            if len(plans) < MAX_PLANS_STORED:
                plans.append(Counter(used))
            return
        if len(used) >= best:
            return
        for position in range(start, len(patterns)):
            pattern = patterns[position]
            if any(pattern[i] > state[i] for i in range(len(lengths))):
                continue
            rest = tuple(state[i] - pattern[i] for i in range(len(lengths)))
            remaining = memo.get(rest)
            if remaining is None or len(used) + 1 + remaining != best:
                continue
            walk(rest, position, used + [position])

    walk(full, 0, [])

    return plans, total[0]


# ------------------------------------------------------------------- analysis --


def analyse_group(
    group: dict,
    *,
    stock: int,
    trim: int,
    kerf: int,
    reusable_from: int,
    limit: int,
) -> dict | None:
    diameter = int(group.get("diameter") or 0)
    demand = demand_of(group)
    if not demand:
        return None
    lengths = sorted(demand, reverse=True)
    capacity = stock - trim

    patterns = feasible_patterns(lengths, demand, capacity, kerf)
    offcuts = bar_counts(patterns, lengths, capacity, kerf)
    memo = minimum_bars(demand, patterns, lengths)
    plans, total = enumerate_plans(demand, patterns, lengths, memo)

    # Only the patterns a minimum-bar plan actually uses get a letter: the rest
    # are legal ways to cut a bar that no minimum-bar plan wants.
    used = {position for plan in plans for position in plan}
    # Letter them by the offcut they leave: A is always the "roomiest".
    order = sorted(used, key=lambda index: (-offcuts[index], -sum(patterns[index])))
    letters = {position: (LETTERS[rank] if rank < len(LETTERS) else f"P{rank + 1}") for rank, position in enumerate(order)}
    catalogue = [
        {
            "letter": letters[position],
            "counts": {lengths[i]: count for i, count in enumerate(patterns[position]) if count},
            "cuts": " + ".join(f"{count} × {lengths[i]} mm" for i, count in enumerate(patterns[position]) if count),
            "pieces": sum(patterns[position]),
            "offcut_mm": offcuts[position],
        }
        for position in order
    ]
    catalogue.sort(key=lambda entry: entry["letter"])

    def signature(bar_pieces: list[int]) -> tuple[int, ...]:
        counts = Counter(bar_pieces)
        return tuple(counts[length] for length in lengths)

    current_signature = Counter(signature([int(piece) for piece in bar.get("pieces_mm") or []]) for bar in group.get("bars") or [])

    rows = []
    for plan in plans[: max(1, limit)]:
        waste: Counter = Counter()
        mix: dict[str, int] = {}
        for position, times in plan.items():
            waste[offcuts[position]] += times
            mix[letters[position]] = mix.get(letters[position], 0) + times
        plan_signature = Counter({patterns[position]: times for position, times in plan.items()})
        rows.append(
            {
                "mix": mix,
                "offcuts": {length: times for length, times in sorted(waste.items(), reverse=True)},
                "largest_offcut_mm": max(waste) if waste else 0,
                "smallest_offcut_mm": min(waste) if waste else 0,
                "reusable_mm": sum(length * times for length, times in waste.items() if length >= reusable_from),
                "scrap_mm": sum(length * times for length, times in waste.items() if length < reusable_from),
                "scrap_count": sum(times for length, times in waste.items() if length < reusable_from),
                "is_current": plan_signature == current_signature,
            }
        )

    return {
        "diameter": diameter,
        "grade": str(group.get("grade") or ""),
        "stock_len_mm": stock,
        "trim_mm": trim,
        "kerf_mm": kerf,
        "capacity_mm": capacity,
        "demand": {length: demand[length] for length in lengths},
        "pieces": sum(demand.values()),
        "feasible_patterns": len(patterns),
        "min_bars": memo[tuple(demand[length] for length in lengths)],
        "minimum_bar_plans": total,
        "minimum_bar_plans_listed": min(len(plans), max(1, limit)),
        "patterns": catalogue,
        "plans": rows,
        "current": next((row for row in rows if row["is_current"]), None),
    }


# -------------------------------------------------------------------- output --


def print_group(result: dict) -> None:
    grade = result["grade"] or "grade not given"
    print()
    print(
        f"Ø{result['diameter']}  {grade}  ·  {result['min_bars']} bars  ·  "
        f"{result['minimum_bar_plans']} plans at that bar count  ·  "
        f"{result['feasible_patterns']} feasible patterns"
    )
    print(
        f"  {result['stock_len_mm']:,} mm stock − {result['trim_mm']} mm trim = "
        f"{result['capacity_mm']:,} mm usable; {result['kerf_mm']} mm kerf charged per piece"
    )
    print("  demand: " + ", ".join(f"{count} × {length} mm" for length, count in result["demand"].items()))
    print()

    for entry in result["patterns"]:
        print(f"  {entry['letter']:<3}{entry['cuts']:<36}{entry['offcut_mm']:>6} mm left")

    print()
    header = f"  {'plan':<26}{'offcuts (mm × count)':<34}{'largest':>9}{'smallest':>10}{'scrap':>7}"
    print(header)
    for index, plan in enumerate(result["plans"], start=1):
        mix = " + ".join(f"{times}×{letter}" for letter, times in plan["mix"].items())
        offcuts = ", ".join(f"{times} × {length:,}" for length, times in plan["offcuts"].items())
        marker = "  ← current plan" if plan["is_current"] else ""
        print(
            f"  {str(index) + '.':<4}{mix:<22}{offcuts:<34}"
            f"{plan['largest_offcut_mm']:>9,}{plan['smallest_offcut_mm']:>10,}"
            f"{plan['scrap_count']:>7}{marker}"
        )
    if result["minimum_bar_plans_listed"] < result["minimum_bar_plans"]:
        hidden = result["minimum_bar_plans"] - result["minimum_bar_plans_listed"]
        print(f"  … {hidden} more not listed (raise --limit)")

    current = result["current"]
    print()
    if current is None:
        print("  The plan in this file is not in the list above: it is not a minimum-bar plan,")
        print("  or the bars were regrouped after the solve.")
    else:
        print(
            f"  The plan in this file is one of the {result['minimum_bar_plans']}: "
            f"{current['reusable_mm']:,} mm reusable, {current['scrap_mm']:,} mm scrap, "
            f"smallest offcut {current['smallest_offcut_mm']:,} mm."
        )
    print("  Every plan above buys the same steel and cuts the same pieces; they differ")
    print("  only in where the remainder ends up — a decision about your rack, not the maths.")


# ---------------------------------------------------------------------- main --


def main() -> int:
    parser = argparse.ArgumentParser(description="Enumerate every minimum-bar plan for a group.")
    parser.add_argument("--file", type=Path, help="a stored plan, engine result or API response")
    parser.add_argument("--stock", default="12m", choices=["6m", "12m"], help="fixtures to read (default 12m)")
    parser.add_argument("--diameter", type=int, help="only this diameter")
    parser.add_argument("--limit", type=int, default=20, help="how many plans to list per group (default 20)")
    parser.add_argument("--json", action="store_true", help="print JSON instead of a table")
    options = parser.parse_args()

    source = load(options.file) if options.file else fixtures(options.stock)
    params = source["params"]
    stock = int(params.get("stock_len_mm") or 12_000)
    trim = int(params["trim_mm"]) if params.get("trim_mm") is not None else 20
    kerf = int(params["kerf_mm"]) if params.get("kerf_mm") is not None else 5
    reusable_from = int(params.get("min_reusable_offcut_mm") or 1_000)

    results = []
    for group in source["groups"]:
        if options.diameter is not None and int(group.get("diameter") or 0) != options.diameter:
            continue
        try:
            result = analyse_group(
                group,
                stock=stock,
                trim=trim,
                kerf=kerf,
                reusable_from=reusable_from,
                limit=options.limit,
            )
        except Budget:
            print(f"Ø{group.get('diameter')}: too large to enumerate exhaustively — skipped", file=sys.stderr)
            continue
        if result is not None:
            results.append(result)

    if not results:
        print("nothing to report: no group matched", file=sys.stderr)
        return 2

    if options.json:
        print(json.dumps({"stock_len_mm": stock, "groups": results}, indent=2, ensure_ascii=False))
        return 0

    print(f"Axumatic RebarCut — alternatives at the same bar count — stock {stock:,} mm")
    for result in results:
        print_group(result)

    return 0


if __name__ == "__main__":
    sys.exit(main())
