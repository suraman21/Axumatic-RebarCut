"""Reproducible benchmark harness for the Axumatic RebarCut solver.

Deterministic: same --seed always yields the same instances, so results are
comparable between the sandbox, a workstation and the real cPanel server.

    python3 tools/benchmark.py --out docs/benchmark-results.json
    python3 tools/benchmark.py --instances S,M,L --repeat 3

Instances mimic real BBS groups: each group is one (diameter, grade) with
4-12 distinct cutting lengths drawn from common structural bar combinations.
Piece counts are what actually drives runtime, so they are the size axis.
"""

from __future__ import annotations

import argparse
import json
import os
import platform
import random
import resource
import sys
import time

sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from optimizer.solver import (  # noqa: E402
    column_generation_solve,
    heuristic_solve,
    solve_job,
)

# Piece-count targets per size label (total pieces in the whole job).
SIZES = {
    "XS": 60,
    "S": 150,
    "M": 400,
    "L": 1000,
    "XL": 2000,
    "XXL": 5000,
    "XXXL": 10000,
}

# Typical cut lengths seen on Ethiopian BBS for 8-32 mm bar (mm, rounded to 50).
COMMON_LENGTHS = [
    450, 600, 750, 900, 1050, 1200, 1350, 1500, 1650, 1800, 1950, 2100,
    2250, 2400, 2550, 2700, 2850, 3000, 3150, 3300, 3450, 3600, 3750,
    3900, 4050, 4200, 4350, 4500, 4800, 5100, 5400, 5700, 6000, 6600,
]


def make_job(total_pieces: int, seed: int, stock_len: int = 12000,
             groups: int | None = None, lengths_per_group: int | None = None) -> dict:
    """Build a deterministic BBS-like job of approximately `total_pieces` pieces."""
    rng = random.Random(seed)
    n_groups = groups if groups is not None else rng.choice([2, 3, 4, 5])
    per_group = max(1, total_pieces // n_groups)
    diameters = [8, 10, 12, 14, 16, 20, 24, 32]
    grades = ["B500BWR", "B400BWR"]
    out = []
    # A piece must fit inside stock minus end trim minus its own kerf.
    feasible = [L for L in COMMON_LENGTHS if L <= stock_len - 100]
    for gi in range(n_groups):
        n_types = lengths_per_group or rng.choice([4, 5, 6, 7, 8, 10, 12])
        n_types = min(n_types, len(feasible))
        pool = rng.sample(feasible, n_types)
        # Roughly bell-shaped quantities: a few dominant lengths, long tail.
        weights = [rng.randint(1, 10) for _ in pool]
        total_w = sum(weights)
        qtys = [max(1, round(per_group * w / total_w)) for w in weights]
        out.append({
            "diameter": rng.choice(diameters),
            "grade": rng.choice(grades),
            "lengths": sorted(pool),
            "quantities": qtys,
        })
    return {"stock_len_mm": stock_len, "kerf_mm": 5, "trim_mm": 20,
            "min_reusable_offcut_mm": 1000, "groups": out}


def _rss_mb() -> float:
    return resource.getrusage(resource.RUSAGE_SELF).ru_maxrss / 1024.0  # KB -> MB


def bench_instance(name: str, job: dict, repeat: int) -> dict:
    total_pieces = sum(sum(g["quantities"]) for g in job["groups"])
    row = {
        "instance": name,
        "pieces": total_pieces,
        "groups": len(job["groups"]),
        "distinct_lengths": sum(len(g["lengths"]) for g in job["groups"]),
        "stock_len_mm": job["stock_len_mm"],
        "runs": [],
    }

    # Heuristic (always available, no OR-Tools needed).
    t0 = time.time()
    hs = heuristic_solve(
        [L for g in job["groups"] for L in g["lengths"]],
        [q for g in job["groups"] for q in g["quantities"]],
        job["stock_len_mm"], job["kerf_mm"], job["trim_mm"],
        job["min_reusable_offcut_mm"], 60.0)
    row["heuristic"] = {
        "runtime_s": round(time.time() - t0, 3),
        "bars": hs.bars_used,
        "optimality": hs.optimality,
    }

    # Pattern-based per-group solve, repeated for stability.
    for _ in range(repeat):
        t0 = time.time()
        res = solve_job(job["groups"], job["stock_len_mm"], job["kerf_mm"],
                        job["trim_mm"], job["min_reusable_offcut_mm"], 300.0)
        wall = time.time() - t0
        per_group = []
        for idx, g in enumerate(res["groups"]):
            src = job["groups"][idx]
            per_group.append({
                "diameter": src["diameter"],
                "grade": src["grade"],
                "pieces": g["total_pieces"],
                "distinct_lengths": len(src["lengths"]),
                "bars": g["bars_used"],
                "optimality": g["optimality"],
                "lp_bound": g["lp_bound"],
                "lower_bound_bars": g["lower_bound_bars"],
                "gap_pct": g["gap_pct"],
                "runtime_s": g["runtime_s"],
                "patterns": g["patterns_generated"],
                "iters": g["cg_iterations"],
            })
        row["runs"].append({
            "wall_s": round(wall, 3),
            "bars": res["totals"]["bars_used"],
            "utilisation_pct": res["totals"]["utilisation_pct"],
            "waste_pct": res["totals"]["waste_pct"],
            "optimality": sorted({g["optimality"] for g in res["groups"]}),
            "peak_rss_mb": round(_rss_mb(), 1),
            "groups": per_group,
        })
    return row


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("--instances", default="XS,S,M,L,XL,XXL,XXXL")
    ap.add_argument("--repeat", type=int, default=1)
    ap.add_argument("--seed", type=int, default=20261228)
    ap.add_argument("--stock", type=int, default=12000)
    ap.add_argument("--out", default="docs/benchmark-results.json")
    ap.add_argument("--single-group", action="store_true",
                    help="worst case: all pieces in ONE (diameter, grade) group")
    ap.add_argument("--lengths-per-group", type=int, default=None,
                    help="force a fixed number of distinct lengths per group")
    args = ap.parse_args()

    meta = {
        "generated_at_utc": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime()),
        "python": platform.python_version(),
        "platform": platform.platform(),
        "machine": platform.machine(),
        "cpu_count": os.cpu_count(),
        "seed": args.seed,
        "stock_len_mm": args.stock,
        "kerf_mm": 5,
        "trim_mm": 20,
        "min_reusable_offcut_mm": 1000,
        "note": "Times are single-process wall clock; no GPU/thread tuning.",
    }
    try:
        import ortools
        meta["ortools"] = ortools.__version__
    except Exception:
        meta["ortools"] = None

    results = []
    for label in [s.strip() for s in args.instances.split(",") if s.strip()]:
        if label not in SIZES:
            print(f"unknown instance {label}", file=sys.stderr)
            continue
        job = make_job(
            SIZES[label], args.seed + SIZES[label], stock_len=args.stock,
            groups=1 if args.single_group else None,
            lengths_per_group=args.lengths_per_group,
        )
        print(f"[{label}] ~{SIZES[label]} pieces ...", file=sys.stderr, flush=True)
        row = bench_instance(label, job, args.repeat)
        best = min(r["wall_s"] for r in row["runs"])
        label_row = row["runs"][0]
        print(
            f"  {row['pieces']:>6} pieces  {label_row['bars']:>5} bars  "
            f"{best:>7.2f}s  {label_row['utilisation_pct']:>5.2f}% used  "
            f"{','.join(label_row['optimality'])}",
            file=sys.stderr, flush=True,
        )
        results.append(row)

    payload = {"meta": meta, "instances": results}
    out_path = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))),
                            args.out) if not os.path.isabs(args.out) else args.out
    os.makedirs(os.path.dirname(out_path), exist_ok=True)
    with open(out_path, "w", encoding="utf-8") as fh:
        json.dump(payload, fh, indent=2)
    print(f"wrote {out_path}", file=sys.stderr)
    return 0


if __name__ == "__main__":
    sys.exit(main())
