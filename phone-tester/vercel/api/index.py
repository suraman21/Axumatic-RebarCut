"""Vercel serverless entry point for the phone BBS tester.

Vercel does not guarantee that two requests reach the same warm instance.  The
browser therefore sends the selected file with both parse and solve requests;
this handler keeps no state between invocations.  The parsing and solving logic
is shared with the local preview in phone_tester_core.py.
"""
from __future__ import annotations

import os
import sys
from pathlib import Path
from urllib.parse import urlparse

# Vercel loads this file as a function.  Keep the shared core and the project's
# optimizer package inside the API bundle so imports do not depend on the
# process working directory.
API_DIR = Path(__file__).resolve().parent
if str(API_DIR) not in sys.path:
    sys.path.insert(0, str(API_DIR))

import phone_tester_core as core  # noqa: E402
from optimizer.bbs import BbsError  # noqa: E402


class handler(core.PreviewHandler):
    """BaseHTTPRequestHandler subclass required by Vercel's Python runtime."""

    def do_GET(self) -> None:
        path = urlparse(self.path).path
        if path in {"/api/health", "/api/index"}:
            try:
                import openpyxl
                import ortools
                dependencies = {"openpyxl": openpyxl.__version__, "ortools": ortools.__version__}
            except ImportError as exc:
                self.send_json(503, {"ok": False, "error": str(exc)})
                return
            self.send_json(200, {
                "ok": True,
                "service": "Axumatic phone BBS tester (Vercel)",
                "engine": "project Python parser + cutting-stock solver",
                "dependencies": dependencies,
                "stateful_sessions": False,
            })
            return
        self.send_error_json(404, "Not found", "not_found")

    def do_POST(self) -> None:
        path = urlparse(self.path).path
        if path not in {"/api/index", "/api/parse", "/api/solve"}:
            self.send_error_json(404, "Not found", "not_found")
            return
        try:
            length_text = self.headers.get("Content-Length")
            if length_text is None:
                raise ValueError("Content-Length is required")
            length = int(length_text)
            if length < 0 or length > core.MAX_UPLOAD_BYTES + 1024 * 1024:
                self.send_error_json(413, "Upload is too large (30 MB maximum)", "too_large")
                return
            body = self.rfile.read(length)
            content_type = self.headers.get("Content-Type", "")
            if "multipart/form-data" not in content_type:
                raise ValueError("Use the file upload form")
            form = core.multipart_form(body, content_type, self.headers)
            filename, data = core.upload_file(form)
            options = core.parse_options(form)
            action = core.form_value(form, "action", "").lower()
            if not action:
                action = "solve" if path == "/api/solve" else "parse" if path == "/api/parse" else ""
            if action not in {"parse", "solve"}:
                raise ValueError("Action must be parse or solve")

            job_id, path_on_disk = core.new_job(filename, data)
            try:
                job = core.get_job(job_id)
                payload = core.read_schedule(job, options)
                if action == "parse":
                    self.send_json(200, {
                        "ok": True,
                        "job_id": job_id,
                        "filename": filename,
                        "parse": payload,
                        "parse_options": options,
                    })
                    return

                settings_input = {
                    "stock_len_mm": core.form_value(form, "stock_len_mm", "12000"),
                    "kerf_mm": core.form_value(form, "kerf_mm", "5"),
                    "trim_mm": core.form_value(form, "trim_mm", "10"),
                    "min_reusable_offcut_mm": core.form_value(form, "min_reusable_offcut_mm", "300"),
                    "time_budget_s": core.form_value(form, "time_budget_s", "8"),
                    "mode": core.form_value(form, "mode", "optimizer"),
                    "allow_partial": core.form_value(form, "allow_partial", "false").lower() in {"1", "true", "yes", "on"},
                }
                settings = core.solve_settings(settings_input)
                try:
                    record = core.solve_job_record(job, settings)
                except ValueError as exc:
                    self.send_error_json(409, str(exc), "review_required")
                    return
                self.send_json(200, {
                    "ok": True,
                    "job_id": job_id,
                    "filename": filename,
                    "record": record,
                })
            except BbsError as exc:
                self.send_json(422, {
                    "ok": False,
                    "error": {"code": exc.code, "message": exc.message, "detail": exc.detail},
                })
            finally:
                # The uploaded file and in-memory job are only needed for this
                # invocation.  Never leave phone schedules in /tmp.
                with core.JOBS_LOCK:
                    core.JOBS.pop(job_id, None)
                try:
                    os.unlink(path_on_disk)
                except OSError:
                    pass
        except LookupError as exc:
            self.send_error_json(404, str(exc), "session_missing")
        except (ValueError, TypeError) as exc:
            self.send_error_json(400, str(exc), "bad_request")
        except Exception as exc:
            self.send_error_json(500, "The hosted tester could not complete this request", "internal")
            print(f"vercel preview error: {type(exc).__name__}: {exc}", file=sys.stderr, flush=True)


if __name__ == "__main__":
    # Optional local API smoke test; Vercel uses the handler class above.
    from http.server import ThreadingHTTPServer
    server = ThreadingHTTPServer(("0.0.0.0", 8001), handler)
    print("Vercel API local smoke test on http://0.0.0.0:8001", flush=True)
    server.serve_forever()
