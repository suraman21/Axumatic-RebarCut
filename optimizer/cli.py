"""CLI entry point called by PHP via proc_open.

Contract (deliberately boring, so it is easy to reason about on shared hosting):

    python3 -m optimizer.cli --job /path/job.json --out /path/result.json
    python3 -m optimizer.cli --job - --out -            # stdin/stdout

Exit codes:
    0  result written (check result["ok"] for solve success)
    2  bad input / validation error (geometry, empty group, non-integer)
    3  reserved (the solver degrades to a heuristic rather than failing)
    4  internal error (no traceback unless --debug)

Why a file/JSON contract instead of importable PHP bindings: it is the only
mechanism available on cPanel shared hosting without a service, and JSON keeps
PHP and Python decoupled. PHP must always treat the output as untrusted and
re-validate it before storing.
"""

from __future__ import annotations

import argparse
import json
import os
import sys
import traceback

# Allow `python3 optimizer/cli.py` as well as `python3 -m optimizer.cli`.
sys.path.insert(0, os.path.dirname(os.path.dirname(os.path.abspath(__file__))))

from optimizer.solver import solve_job  # noqa: E402


def _read(path: str) -> str:
    if path == "-":
        return sys.stdin.read()
    with open(path, "r", encoding="utf-8") as fh:
        return fh.read()


def _write(path: str, text: str) -> None:
    if path == "-":
        sys.stdout.write(text)
        sys.stdout.flush()
        return
    tmp = path + ".tmp"
    with open(tmp, "w", encoding="utf-8") as fh:
        fh.write(text)
    os.replace(tmp, path)  # atomic: PHP never reads a half-written result


def validate_job(job: dict) -> None:
    """Full pre-flight validation. Raises ValueError with a user-facing message."""
    if not isinstance(job, dict):
        raise ValueError("job must be a JSON object")
    stock = job.get("stock_len_mm")
    if not isinstance(stock, int) or stock <= 0:
        raise ValueError("stock_len_mm must be a positive integer")
    groups = job.get("groups")
    if not isinstance(groups, list) or not groups:
        raise ValueError("groups must be a non-empty list")
    for idx, g in enumerate(groups):
        if not isinstance(g, dict):
            raise ValueError(f"group {idx} must be an object")
        lengths, qtys = g.get("lengths"), g.get("quantities")
        if not isinstance(lengths, list) or not isinstance(qtys, list):
            raise ValueError(f"group {idx}: lengths/quantities must be lists")
        if len(lengths) != len(qtys) or not lengths:
            raise ValueError(f"group {idx}: lengths and quantities must match and be non-empty")
        for L, q in zip(lengths, qtys):
            if not isinstance(L, int) or not isinstance(q, int):
                raise ValueError(f"group {idx}: lengths/quantities must be integers (mm)")
            if L <= 0 or q <= 0:
                raise ValueError(f"group {idx}: lengths/quantities must be positive")
            kerf = job.get("kerf_mm", 0) or 0
            trim = job.get("trim_mm", 0) or 0
            if L + kerf > stock - trim:
                raise ValueError(
                    f"group {idx}: a {L} mm cut plus {kerf} mm kerf does not fit "
                    f"in {stock} mm stock minus {trim} mm end trim "
                    f"({stock - trim} mm usable); choose a longer stock bar"
                )


def main(argv: list[str] | None = None) -> int:
    ap = argparse.ArgumentParser(description="Axumatic RebarCut optimiser CLI")
    ap.add_argument("--job", required=True, help="input JSON path, or - for stdin")
    ap.add_argument("--out", required=True, help="output JSON path, or - for stdout")
    ap.add_argument("--time-budget", type=float, default=45.0,
                    help="column-generation wall-clock budget in seconds")
    ap.add_argument("--debug", action="store_true",
                    help="include a traceback in error output (never enable in production)")
    args = ap.parse_args(argv)

    try:
        job = json.loads(_read(args.job))
        validate_job(job)
    except Exception as exc:
        _safe_write(args.out, {"ok": False, "error": f"invalid job: {exc}"})
        return 2

    try:
        result = solve_job(
            groups=job["groups"],
            stock_len=job["stock_len_mm"],
            kerf=job.get("kerf_mm", 0),
            trim=job.get("trim_mm", 0),
            min_reusable=job.get("min_reusable_offcut_mm", 0),
            time_budget_s=args.time_budget,
        )
        _safe_write(args.out, {"ok": True, "result": result})
        return 0
    except ValueError as exc:
        # Solver-level validation failure (bad geometry for the chosen stock).
        _safe_write(args.out, {"ok": False, "error": str(exc)})
        return 2
    except Exception as exc:  # never surface a stack trace to the browser
        payload = {"ok": False, "error": str(exc)}
        if args.debug:
            payload["trace"] = traceback.format_exc(limit=5)
        _safe_write(args.out, payload)
        return 4


def _safe_write(path: str, payload: dict) -> None:
    try:
        _write(path, json.dumps(payload, separators=(",", ":")))
    except Exception:
        # Last-resort fallback so PHP always gets parseable output.
        sys.stdout.write(json.dumps(payload))


if __name__ == "__main__":
    sys.exit(main())
