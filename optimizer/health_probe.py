"""Machine-readable environment probe for /api/health.

Run by PHP (via proc_open) so the health endpoint reports what the optimiser
will *actually* see, instead of guessing from file paths:

    python health_probe.py

Prints one JSON object on stdout and exits 0 when the engine is usable, 1 when
OR-Tools is missing or broken (the app then reports a degraded engine with the
reason, rather than failing at optimisation time).
"""

from __future__ import annotations

import json
import platform
import sys


def probe() -> dict:
    info: dict = {
        "ok": True,
        "python": platform.python_version(),
        "implementation": platform.python_implementation(),
        "machine": platform.machine(),
        "platform": platform.platform(),
        "executable": sys.executable,
        "ortools": None,
        "solvers": {"glop": False, "scip": False, "cbc": False},
        "error": None,
    }
    try:
        import ortools  # noqa: PLC0415  (import is the thing being tested)

        info["ortools"] = getattr(ortools, "__version__", "unknown")
        from ortools.linear_solver import pywraplp  # noqa: PLC0415

        for name in ("GLOP", "SCIP", "CBC"):
            try:
                info["solvers"][name.lower()] = pywraplp.Solver.CreateSolver(name) is not None
            except Exception:  # a missing solver must not fail the probe
                info["solvers"][name.lower()] = False
        if not info["solvers"]["glop"]:
            info["ok"] = False
            info["error"] = "GLOP (LP solver) is unavailable"
    except Exception as exc:
        info["ok"] = False
        info["error"] = f"{type(exc).__name__}: {exc}"
    return info


def main() -> int:
    info = probe()
    print(json.dumps(info, separators=(",", ":")))
    return 0 if info["ok"] else 1


if __name__ == "__main__":
    sys.exit(main())
