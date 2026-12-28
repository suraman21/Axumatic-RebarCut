#!/usr/bin/env python3
"""Hosting capability probe for Axumatic RebarCut.

Called by tools/hosting_check.php from the *web* PHP process, so whatever
this script can do is exactly what the application will be able to do.
Can also be run over SSH for comparison (results may differ: CLI PHP often
has a looser php.ini than the FPM pool serving the site).

    python3 tools/hosting_check.py            # human-readable
    python3 tools/hosting_check.py --json     # machine-readable

Never needs root. Reads only, creates one temp file in the system temp dir.
"""

from __future__ import annotations

import argparse
import json
import os
import platform
import resource
import shutil
import subprocess
import sys
import tempfile
import time


def _read(path: str) -> str | None:
    try:
        with open(path, "r", encoding="utf-8", errors="replace") as fh:
            return fh.read().strip()
    except Exception:
        return None


def _cmd(args: list[str], timeout: float = 15.0) -> dict:
    t0 = time.time()
    try:
        proc = subprocess.run(args, capture_output=True, text=True, timeout=timeout)
        return {
            "ok": proc.returncode == 0,
            "returncode": proc.returncode,
            "stdout": proc.stdout.strip()[:2000],
            "stderr": proc.stderr.strip()[:1000],
            "seconds": round(time.time() - t0, 3),
        }
    except Exception as exc:
        return {"ok": False, "error": str(exc), "seconds": round(time.time() - t0, 3)}


def probe_identity() -> dict:
    return {
        "python_version": platform.python_version(),
        "python_executable": sys.executable,
        "python_prefix": sys.prefix,
        "platform": platform.platform(),
        "machine": platform.machine(),
        "cpu_count": os.cpu_count(),
        "pid": os.getpid(),
        "cwd": os.getcwd(),
        "user": os.environ.get("USER") or _read("/proc/self/loginuid"),
        "tmpdir": tempfile.gettempdir(),
        "tmpdir_writable": os.access(tempfile.gettempdir(), os.W_OK),
    }


def probe_glibc() -> dict:
    out = {"getconf": _cmd(["getconf", "GNU_LIBC_VERSION"]),
           "ldd": _cmd(["ldd", "--version"])}
    version = out["getconf"].get("stdout") or ""
    out["glibc_version"] = version.replace("glibc", "").strip() or None
    return out


def probe_limits() -> dict:
    limits = {}
    for name in ("RLIMIT_AS", "RLIMIT_CPU", "RLIMIT_NPROC", "RLIMIT_FSIZE",
                 "RLIMIT_NOFILE", "RLIMIT_DATA", "RLIMIT_STACK"):
        key = getattr(resource, name, None)
        if key is None:
            continue
        try:
            soft, hard = resource.getrlimit(key)
            limits[name] = {"soft": soft, "hard": hard}
        except Exception:
            pass
    return {
        "rlimits": limits,
        "cgroup_memory_max": _read("/sys/fs/cgroup/memory.max"),
        "cgroup_memory_current": _read("/sys/fs/cgroup/memory.current"),
        "cgroup_cpu_max": _read("/sys/fs/cgroup/cpu.max"),
        "cgroup_pids_max": _read("/sys/fs/cgroup/pids.max"),
        "meminfo_memtotal_kb": (lambda m: m.split()[1] if m else None)(
            _read("/proc/meminfo")),
        "lve_present": os.path.exists("/proc/lve") or os.path.exists("/proc/user_beancounters"),
        "loadavg": os.getloadavg() if hasattr(os, "getloadavg") else None,
    }


def probe_ortools() -> dict:
    """Import OR-Tools and solve a tiny job; this is the real compatibility test."""
    res: dict = {}
    t0 = time.time()
    try:
        import ortools  # noqa: F401
        res["import_ok"] = True
        res["version"] = getattr(ortools, "__version__", "unknown")
    except Exception as exc:
        res["import_ok"] = False
        res["import_error"] = f"{type(exc).__name__}: {exc}"
        res["import_seconds"] = round(time.time() - t0, 3)
        return res
    res["import_seconds"] = round(time.time() - t0, 3)

    root = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
    if root not in sys.path:
        sys.path.insert(0, root)
    try:
        from optimizer.solver import solve_group
        t1 = time.time()
        out = solve_group([1200, 2400, 3600, 4800], [30, 40, 25, 15], 12000,
                          kerf=5, trim=20, min_reusable=1000, time_budget_s=30.0)
        res["tiny_solve"] = {
            "ok": True,
            "seconds": round(time.time() - t1, 3),
            "bars": out.bars_used,
            "optimality": out.optimality,
            "lp_bound": out.lp_bound,
            "solver": out.solver,
        }
    except Exception as exc:
        res["tiny_solve"] = {"ok": False, "error": f"{type(exc).__name__}: {exc}"}
    return res


def probe_benchmark(pieces: int = 5000) -> dict:
    """Worst-case-ish solve used for the go/no-go timeout decision."""
    root = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
    if root not in sys.path:
        sys.path.insert(0, root)
    try:
        from tools.benchmark import make_job
        from optimizer.solver import solve_job
    except Exception as exc:
        return {"ok": False, "error": f"{type(exc).__name__}: {exc}"}
    job = make_job(pieces, 20261228, groups=1, lengths_per_group=12)
    real_pieces = sum(sum(g["quantities"]) for g in job["groups"])
    t0 = time.time()
    try:
        out = solve_job(job["groups"], job["stock_len_mm"], job["kerf_mm"],
                        job["trim_mm"], job["min_reusable_offcut_mm"], 120.0)
    except Exception as exc:
        return {"ok": False, "error": f"{type(exc).__name__}: {exc}"}
    return {
        "ok": True,
        "pieces": real_pieces,
        "seconds": round(time.time() - t0, 3),
        "bars": out["totals"]["bars_used"],
        "utilisation_pct": out["totals"]["utilisation_pct"],
        "peak_rss_mb": round(resource.getrusage(resource.RUSAGE_SELF).ru_maxrss / 1024, 1),
    }


def probe_disk() -> dict:
    try:
        usage = shutil.disk_usage(os.path.expanduser("~"))
        return {"home_total_gb": round(usage.total / 2**30, 2),
                "home_free_gb": round(usage.free / 2**30, 2)}
    except Exception as exc:
        return {"error": str(exc)}


def main() -> int:
    ap = argparse.ArgumentParser()
    ap.add_argument("--json", action="store_true")
    ap.add_argument("--bench-pieces", type=int, default=5000)
    ap.add_argument("--skip-bench", action="store_true")
    args = ap.parse_args()

    payload = {
        "identity": probe_identity(),
        "glibc": probe_glibc(),
        "limits": probe_limits(),
        "disk": probe_disk(),
        "ortools": probe_ortools(),
    }
    if not args.skip_bench:
        payload["benchmark"] = probe_benchmark(args.bench_pieces)

    if args.json:
        print(json.dumps(payload, indent=2))
    else:
        for section, data in payload.items():
            print(f"== {section} ==")
            print(json.dumps(data, indent=2))
    return 0


if __name__ == "__main__":
    sys.exit(main())
