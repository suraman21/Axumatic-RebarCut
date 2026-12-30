"""FastAPI entry point for the permanent phone BBS tester deployment."""
from __future__ import annotations

import os
import sys
from pathlib import Path

from fastapi import FastAPI, Request
from fastapi.responses import HTMLResponse, JSONResponse

ROOT = Path(__file__).resolve().parent
API_DIR = ROOT / "api"
if str(API_DIR) not in sys.path:
    sys.path.insert(0, str(API_DIR))

import phone_tester_core as core  # noqa: E402
from optimizer.bbs import BbsError  # noqa: E402

app = FastAPI(title="Axumatic phone BBS tester", docs_url=None, redoc_url=None)


def error(status: int, message: str, code: str = "error", detail: object = None) -> JSONResponse:
    payload = {"ok": False, "error": {"code": code, "message": message}}
    if detail is not None:
        payload["error"]["detail"] = detail
    return JSONResponse(payload, status_code=status)


@app.get("/", response_class=HTMLResponse)
@app.get("/index.html", response_class=HTMLResponse)
def index() -> HTMLResponse:
    return HTMLResponse((ROOT / "index.html").read_text(encoding="utf-8"))


@app.get("/api/health")
def health() -> JSONResponse:
    try:
        import openpyxl
        import ortools
        dependencies = {"openpyxl": openpyxl.__version__, "ortools": ortools.__version__}
    except ImportError as exc:
        return error(503, str(exc))
    return JSONResponse({
        "ok": True,
        "service": "Axumatic phone BBS tester (Vercel)",
        "engine": "project Python parser + cutting-stock solver",
        "dependencies": dependencies,
        "stateful_sessions": False,
    })


@app.post("/api/index")
@app.post("/api/parse")
@app.post("/api/solve")
async def schedule_request(request: Request) -> JSONResponse:
    """Parse or solve one uploaded schedule without relying on warm state."""
    path = request.url.path
    try:
        body = await request.body()
        if len(body) > core.MAX_UPLOAD_BYTES + 1024 * 1024:
            return error(413, "Upload is too large (30 MB maximum)", "too_large")
        content_type = request.headers.get("content-type", "")
        if "multipart/form-data" not in content_type:
            return error(400, "Use the file upload form", "bad_request")
        form = core.multipart_form(body, content_type, request.headers)
        filename, data = core.upload_file(form)
        options = core.parse_options(form)
        action = core.form_value(form, "action", "").lower()
        if not action:
            action = "solve" if path == "/api/solve" else "parse" if path == "/api/parse" else ""
        if action not in {"parse", "solve"}:
            return error(400, "Action must be parse or solve", "bad_request")

        job_id, path_on_disk = core.new_job(filename, data)
        try:
            job = core.get_job(job_id)
            payload = core.read_schedule(job, options)
            if action == "parse":
                return JSONResponse({
                    "ok": True,
                    "job_id": job_id,
                    "filename": filename,
                    "parse": payload,
                    "parse_options": options,
                })

            settings = core.solve_settings({
                "stock_len_mm": core.form_value(form, "stock_len_mm", "12000"),
                "kerf_mm": core.form_value(form, "kerf_mm", "5"),
                "trim_mm": core.form_value(form, "trim_mm", "10"),
                "min_reusable_offcut_mm": core.form_value(form, "min_reusable_offcut_mm", "300"),
                "time_budget_s": core.form_value(form, "time_budget_s", "8"),
                "mode": core.form_value(form, "mode", "optimizer"),
                "allow_partial": core.form_value(form, "allow_partial", "false").lower() in {"1", "true", "yes", "on"},
            })
            try:
                record = core.solve_job_record(job, settings)
            except ValueError as exc:
                return error(409, str(exc), "review_required")
            return JSONResponse({
                "ok": True,
                "job_id": job_id,
                "filename": filename,
                "record": record,
            })
        except BbsError as exc:
            return error(422, exc.message, exc.code, exc.detail)
        finally:
            with core.JOBS_LOCK:
                core.JOBS.pop(job_id, None)
            try:
                os.unlink(path_on_disk)
            except OSError:
                pass
    except (ValueError, TypeError) as exc:
        return error(400, str(exc), "bad_request")
    except Exception as exc:
        print(f"vercel preview error: {type(exc).__name__}: {exc}", file=sys.stderr, flush=True)
        return error(500, "The hosted tester could not complete this request", "internal")
