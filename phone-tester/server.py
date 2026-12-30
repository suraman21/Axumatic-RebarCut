#!/usr/bin/env python3
"""Small, phone-friendly BBS import and cutting-plan preview.

This is a standalone test harness, not the production PHP application.  It uses
the project's Python BBS reader and cutting-stock solver.  Uploaded schedules
are kept in a temporary directory and are never written into the repository.

Run with an environment that has openpyxl and ortools installed:
    python3 server.py --host 0.0.0.0 --port 8000
"""
from __future__ import annotations

import argparse
import cgi
import csv
import io
import json
import os
import re
import tempfile
import threading
import time
import uuid
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import parse_qs, urlparse

from optimizer.bbs import BbsError, parse_file
from optimizer.solver import solve_job
from optimizer.validation import ResultValidationError, validate_result


MAX_UPLOAD_BYTES = 30 * 1024 * 1024
ALLOWED_EXTENSIONS = {".xlsx", ".xlsm", ".csv", ".tsv"}
JOB_DIR = Path(tempfile.gettempdir()) / "axumatic-phone-bbs-jobs"
JOB_DIR.mkdir(parents=True, exist_ok=True)
JOBS: dict[str, dict] = {}
JOBS_LOCK = threading.Lock()
SOLVE_LOCK = threading.Lock()
JOB_ID_RE = re.compile(r"^[a-f0-9]{32}$")


def json_bytes(payload: object) -> bytes:
    return json.dumps(payload, ensure_ascii=False, separators=(",", ":")).encode("utf-8")


def number(value: object, name: str, *, default: float, minimum: float, maximum: float,
           integer: bool = False) -> int | float:
    """Read a bounded numeric setting without accepting NaN or infinity."""
    if isinstance(value, bool):
        raise ValueError(f"{name} must be a number, not a boolean")
    if value is None or value == "":
        value = default
    try:
        result = float(value)
    except (TypeError, ValueError) as exc:
        raise ValueError(f"{name} must be a number") from exc
    if result != result or result in (float("inf"), float("-inf")):
        raise ValueError(f"{name} must be a finite number")
    if integer:
        if result != int(result):
            raise ValueError(f"{name} must be a whole number")
        result = int(result)
    if result < minimum or result > maximum:
        raise ValueError(f"{name} must be between {minimum} and {maximum}")
    return result


def form_value(form: cgi.FieldStorage, name: str, default: str = "") -> str:
    if name not in form:
        return default
    item = form[name]
    if isinstance(item, list):
        if not item:
            return default
        item = item[0]
    value = getattr(item, "value", item)
    return default if value is None else str(value)


def multipart_form(body: bytes, content_type: str, headers) -> cgi.FieldStorage:
    environ = {
        "REQUEST_METHOD": "POST",
        "CONTENT_TYPE": content_type,
        "CONTENT_LENGTH": str(len(body)),
    }
    return cgi.FieldStorage(fp=io.BytesIO(body), headers=headers, environ=environ)


def upload_file(form: cgi.FieldStorage) -> tuple[str, bytes]:
    if "file" not in form:
        raise ValueError("Choose a BBS file to upload")
    item = form["file"]
    if isinstance(item, list):
        if not item:
            raise ValueError("Choose a BBS file to upload")
        item = item[0]
    filename = os.path.basename(getattr(item, "filename", "") or "")
    extension = Path(filename).suffix.lower()
    if extension not in ALLOWED_EXTENSIONS:
        raise ValueError("Upload an .xlsx, .xlsm, .csv or .tsv BBS file")
    data = item.file.read()
    if not data:
        raise ValueError("The uploaded file is empty")
    if len(data) > MAX_UPLOAD_BYTES:
        raise ValueError("The uploaded file is larger than 30 MB")
    return filename, data


def new_job(filename: str, data: bytes) -> tuple[str, Path]:
    job_id = uuid.uuid4().hex
    extension = Path(filename).suffix.lower()
    path = JOB_DIR / f"{job_id}{extension}"
    path.write_bytes(data)
    with JOBS_LOCK:
        JOBS[job_id] = {
            "id": job_id,
            "filename": filename,
            "path": str(path),
            "created_at": time.time(),
            "parse": None,
            "result": None,
        }
    return job_id, path


def get_job(job_id: str) -> dict:
    if not JOB_ID_RE.fullmatch(job_id or ""):
        raise ValueError("Invalid test session")
    with JOBS_LOCK:
        job = JOBS.get(job_id)
    if job is None:
        raise LookupError("This test session is no longer available. Upload the file again.")
    return job


def parse_options(form: cgi.FieldStorage) -> dict:
    unit = form_value(form, "length_unit", "auto").lower()
    if unit not in {"auto", "mm", "cm", "m"}:
        raise ValueError("Length unit must be auto, mm, cm or m")
    dedupe = form_value(form, "dedupe", "drop").lower()
    if dedupe not in {"drop", "keep", "ask"}:
        raise ValueError("Duplicate handling must be drop, keep or ask")
    sheet_text = form_value(form, "sheet", "").strip()
    sheet = None
    if sheet_text:
        try:
            sheet = int(sheet_text)
        except ValueError as exc:
            raise ValueError("Sheet must be a number") from exc
        if sheet < 0:
            raise ValueError("Sheet cannot be negative")
    return {
        "length_unit": unit,
        "dedupe": dedupe,
        "default_grade": form_value(form, "default_grade", "").strip()[:32],
        "sheet": sheet,
    }


def read_schedule(job: dict, options: dict) -> dict:
    unit = options["length_unit"]
    payload = parse_file(
        job["path"],
        sheet_index=options.get("sheet"),
        default_grade=options.get("default_grade", ""),
        length_unit="mm" if unit == "auto" else unit,
        unit_answered=unit != "auto",
        dedupe=options["dedupe"],
    )
    job["parse"] = payload
    job["parse_options"] = dict(options)
    job["result"] = None
    return payload


def attention_has(payload: dict, code: str) -> bool:
    return any(item.get("code") == code for item in payload.get("attention", []) if isinstance(item, dict))


def row_exclusions(payload: dict, stock_len: int, kerf: int, trim: int) -> list[dict]:
    """Identify rows that must not be silently sent to the solver.

    The parser's own problems are always excluded.  Geometry is checked here as
    well so an over-length row is reported rather than causing a vague solver
    failure.  The caller decides whether a partial plan is allowed.
    """
    excluded: list[dict] = []
    for row in payload.get("rows", []):
        if not isinstance(row, dict):
            continue
        problems = row.get("problems") or []
        diameter = row.get("diameter_mm")
        length = row.get("length_mm")
        quantity = row.get("quantity")
        reason = None
        detail = None
        if problems:
            reason = "import_error"
            detail = problems
        elif not isinstance(diameter, int) or diameter <= 0:
            reason = "invalid_diameter"
        elif not isinstance(length, int) or length <= 0:
            reason = "invalid_length"
        elif not isinstance(quantity, int) or quantity <= 0:
            reason = "invalid_quantity"
        elif length + kerf > stock_len - trim:
            reason = "does_not_fit"
            detail = [{
                "field": "length_mm",
                "code": "exceeds_stock",
                "value": str(length),
            }]
        if reason:
            excluded.append({
                "sheet": row.get("sheet_name", ""),
                "sheet_index": row.get("sheet_index"),
                "source_row": row.get("source_row"),
                "bar_mark": row.get("bar_mark", ""),
                "member_ref": row.get("member_ref", ""),
                "diameter_mm": diameter,
                "length_mm": length,
                "quantity": quantity,
                "reason": reason,
                "detail": detail,
            })
    return excluded


def make_groups(payload: dict, excluded: list[dict]) -> list[dict]:
    excluded_ids = {
        (item.get("sheet_index"), item.get("source_row"), item.get("bar_mark"))
        for item in excluded
    }
    grouped: dict[tuple[int, str], dict[int, int]] = {}
    for row in payload.get("rows", []):
        if not isinstance(row, dict) or row.get("problems"):
            continue
        key = (row.get("sheet_index"), row.get("source_row"), row.get("bar_mark", ""))
        if key in excluded_ids:
            continue
        diameter = row.get("diameter_mm")
        length = row.get("length_mm")
        quantity = row.get("quantity")
        if not all(isinstance(value, int) and value > 0 for value in (diameter, length, quantity)):
            continue
        grade = str(row.get("grade") or "UNSPECIFIED")[:32]
        group = grouped.setdefault((diameter, grade), {})
        group[length] = group.get(length, 0) + quantity
    groups = []
    for (diameter, grade), lengths in sorted(grouped.items()):
        ordered = sorted(lengths)
        groups.append({
            "diameter": diameter,
            "grade": grade,
            "lengths": ordered,
            "quantities": [lengths[length] for length in ordered],
        })
    return groups


def heuristic_job(groups: list[dict], stock_len: int, kerf: int, trim: int,
                  min_reusable: int, time_budget: float) -> dict:
    """Run the heuristic through the same validation/export boundary as CG."""
    return solve_job(
        groups, stock_len, kerf, trim, min_reusable, time_budget,
        mode="heuristic",
    )


def boolean(value: object, name: str) -> bool:
    """Parse a form/JSON boolean without treating the string 'false' as true."""
    if isinstance(value, bool):
        return value
    if value is None or value == "":
        return False
    if isinstance(value, (int, float)) and value in (0, 1):
        return bool(value)
    text = str(value).strip().lower()
    if text in {"1", "true", "yes", "on"}:
        return True
    if text in {"0", "false", "no", "off"}:
        return False
    raise ValueError(f"{name} must be true or false")


def solve_settings(body: dict) -> dict:
    # These are the PC JobRequest ranges/defaults.  Keep the phone API from
    # accepting settings the production request contract would reject.
    stock = number(body.get("stock_len_mm"), "Stock length", default=12000,
                   minimum=1000, maximum=30000, integer=True)
    kerf = number(body.get("kerf_mm"), "Kerf", default=5, minimum=0, maximum=50, integer=True)
    trim = number(body.get("trim_mm"), "End trim", default=20, minimum=0, maximum=500, integer=True)
    reusable = number(body.get("min_reusable_offcut_mm"), "Reusable offcut",
                      default=1000, minimum=0, maximum=5000, integer=True)
    budget = number(body.get("time_budget_s"), "Time budget", default=8,
                    minimum=0.5, maximum=30)
    mode = str(body.get("mode", "optimizer")).lower()
    if mode not in {"optimizer", "heuristic"}:
        raise ValueError("Mode must be optimizer or heuristic")
    if trim * 2 >= stock:
        raise ValueError("End trim is too large for the chosen stock length")
    if reusable > stock // 2:
        raise ValueError("Reusable offcut cannot exceed half a stock bar")
    return {
        "stock_len_mm": int(stock),
        "kerf_mm": int(kerf),
        "trim_mm": int(trim),
        "min_reusable_offcut_mm": int(reusable),
        "time_budget_s": float(budget),
        "mode": mode,
        "allow_partial": boolean(body.get("allow_partial", False), "Allow partial"),
    }


def solve_job_record(job: dict, settings: dict) -> dict:
    payload = job.get("parse")
    if not payload:
        raise ValueError("Read the schedule before running the optimiser")
    options = job.get("parse_options", {})
    if options.get("dedupe") == "ask" and attention_has(payload, "duplicate_across_sheets"):
        raise ValueError("Cross-sheet repeats need a decision. Re-read with 'drop' or 'keep' selected.")
    if options.get("length_unit") == "auto" and payload.get("units", {}).get("ambiguous"):
        raise ValueError("The length unit is ambiguous. Choose mm, cm or m above and read the file again.")
    if payload.get("stats", {}).get("blocks_unread") and not settings["allow_partial"]:
        raise ValueError("Some tables could not be read. Allow a partial plan to use the readable rows.")

    exclusions = row_exclusions(
        payload, settings["stock_len_mm"], settings["kerf_mm"], settings["trim_mm"]
    )
    if exclusions and not settings["allow_partial"]:
        raise ValueError(
            f"{len(exclusions)} row(s) have import errors or do not fit the stock. "
            "Allow a partial plan to exclude them, or fix the schedule."
        )
    groups = make_groups(payload, exclusions)
    if not groups:
        raise ValueError("No clean rows are available to optimise")

    # The solver is CPU-intensive.  Serialising solves keeps a phone request
    # from competing with another test on the same preview.  Both engine modes
    # use the same final validation hook; heuristic mode is not an export bypass.
    with SOLVE_LOCK:
        result = solve_job(
            groups=groups,
            stock_len=settings["stock_len_mm"],
            kerf=settings["kerf_mm"],
            trim=settings["trim_mm"],
            min_reusable=settings["min_reusable_offcut_mm"],
            time_budget_s=settings["time_budget_s"],
            mode=settings["mode"],
        )
    validation = result.get("validation") or {}
    if validation.get("status") != "checked" or validation.get("exportable") is not True:
        detail = "; ".join((validation.get("errors") or ["result was not validated"])[:3])
        raise ValueError(f"The solver result failed validation and cannot be exported: {detail}")
    record = {
        "result": result,
        "settings": settings,
        "groups": groups,
        "excluded_rows": exclusions,
        "import_stats": payload.get("stats", {}),
        "import_attention": payload.get("attention", []),
    }
    # Replace the solver-supplied envelope with a freshly recomputed one.  The
    # download payload therefore cannot inherit tampered validation totals.
    checked_record(record)
    job["result"] = record
    return record


def checked_record(record: dict) -> dict:
    """Revalidate a stored result immediately before any download is released.

    A result already marked invalid is never resurrected by a later call.  For
    older in-memory records without a validation envelope, the same independent
    validator is still run before export.
    """
    result = record.get("result") if isinstance(record, dict) else None
    if not isinstance(result, dict):
        raise ValueError("Run the optimiser before downloading a result")
    stored = result.get("validation")
    if "validation" in result and (
        not isinstance(stored, dict)
        or stored.get("status") != "checked"
        or stored.get("exportable") is not True
    ):
        # Missing envelopes are supported for older in-memory records, but a
        # present malformed or explicitly invalid envelope must never be
        # ignored and replaced by a fresh approval.
        raise ValueError("This result failed validation and cannot be exported")
    job = {
        "settings": record.get("settings"),
        "groups": record.get("groups"),
    }
    try:
        checked = validate_result(job, result)
    except ResultValidationError as exc:
        raise ValueError(f"Result validation failed; download refused: {exc}") from exc
    except Exception as exc:
        raise ValueError(
            f"Result validation failed ({type(exc).__name__}); download refused"
        ) from exc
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
    return checked


def csv_cell(value: object) -> str:
    """Prevent spreadsheet formula execution in uploaded text fields."""
    text = "" if value is None else str(value)
    if text and text[0] in "=+-@\t\r":
        text = "'" + text
    return text


def export_cut_list(record: dict) -> bytes:
    checked = checked_record(record)
    output = io.StringIO(newline="")
    writer = csv.writer(output)
    header = [
        "diameter_mm", "grade", "bar_number", "piece_count", "pieces_mm",
        "remainder_mm", "reusable_offcut", "utilisation_pct", "optimality",
        "calculation", "engineering_input",
    ]
    writer.writerow([csv_cell(value) for value in header])
    for group in record["result"].get("groups", []):
        for index, bar in enumerate(group.get("bars", []), start=1):
            pieces = bar.get("pieces_mm", [])
            row = [
                group.get("diameter", ""), group.get("grade", ""), index, len(pieces),
                ";".join(str(piece) for piece in pieces), bar.get("remainder_mm", ""),
                "yes" if bar.get("reusable") else "no", bar.get("utilisation_pct", ""),
                group.get("optimality", ""), checked.get("calculation", "checked"),
                checked.get("engineering_input", "not_checked"),
            ]
            writer.writerow([csv_cell(value) for value in row])
    return ("\ufeff" + output.getvalue()).encode("utf-8")


class PreviewHandler(BaseHTTPRequestHandler):
    server_version = "AxumaticPhonePreview/1.0"

    def log_message(self, format: str, *args) -> None:
        # Keep the preview log useful without logging uploaded file contents.
        super().log_message(format, *args)

    def send_bytes(self, status: int, data: bytes, content_type: str,
                   extra_headers: dict[str, str] | None = None) -> None:
        self.send_response(status)
        self.send_header("Content-Type", content_type)
        self.send_header("Content-Length", str(len(data)))
        self.send_header("Cache-Control", "no-store")
        self.send_header("X-Content-Type-Options", "nosniff")
        for key, value in (extra_headers or {}).items():
            self.send_header(key, value)
        self.end_headers()
        self.wfile.write(data)

    def send_json(self, status: int, payload: object) -> None:
        self.send_bytes(status, json_bytes(payload), "application/json; charset=utf-8")

    def send_error_json(self, status: int, message: str, code: str = "error", detail: object = None) -> None:
        payload = {"ok": False, "error": {"code": code, "message": message}}
        if detail is not None:
            payload["error"]["detail"] = detail
        self.send_json(status, payload)

    def do_GET(self) -> None:
        parsed = urlparse(self.path)
        if parsed.path in {"/", "/index.html"}:
            index = Path(__file__).with_name("index.html")
            self.send_bytes(200, index.read_bytes(), "text/html; charset=utf-8")
            return
        if parsed.path == "/api/health":
            try:
                import openpyxl
                import ortools
                dependencies = {"openpyxl": openpyxl.__version__, "ortools": ortools.__version__}
            except ImportError as exc:
                self.send_json(503, {"ok": False, "error": str(exc)})
                return
            self.send_json(200, {
                "ok": True,
                "service": "Axumatic phone BBS tester",
                "engine": "project Python parser + cutting-stock solver",
                "dependencies": dependencies,
            })
            return
        if parsed.path == "/api/export":
            query = parse_qs(parsed.query)
            job_id = query.get("job_id", [""])[0]
            fmt = query.get("format", ["csv"])[0].lower()
            try:
                job = get_job(job_id)
                record = job.get("result")
                if not record:
                    raise ValueError("Run the optimiser before downloading a result")
                if fmt == "json":
                    checked_record(record)
                    payload = {
                        "job_id": job_id,
                        "filename": job["filename"],
                        "import": record["import_stats"],
                        "excluded_rows": record["excluded_rows"],
                        "settings": record["settings"],
                        "result": record["result"],
                    }
                    self.send_bytes(200, json_bytes(payload), "application/json; charset=utf-8", {
                        "Content-Disposition": f'attachment; filename="{job_id}-result.json"',
                    })
                    return
                if fmt != "csv":
                    raise ValueError("Export format must be csv or json")
                self.send_bytes(200, export_cut_list(record), "text/csv; charset=utf-8", {
                    "Content-Disposition": f'attachment; filename="{job_id}-cut-list.csv"',
                })
                return
            except (ValueError, LookupError) as exc:
                self.send_error_json(409 if isinstance(exc, ValueError) else 404, str(exc))
                return
        self.send_error_json(404, "Not found", "not_found")

    def do_HEAD(self) -> None:
        """Answer lightweight health/page checks without returning a body."""
        path = urlparse(self.path).path
        if path in {"/", "/index.html", "/api/health"}:
            self.send_response(200)
            self.send_header("Content-Type", "text/html; charset=utf-8" if path != "/api/health" else "application/json; charset=utf-8")
            self.send_header("Cache-Control", "no-store")
            self.end_headers()
            return
        self.send_error_json(404, "Not found", "not_found")

    def do_POST(self) -> None:
        parsed = urlparse(self.path)
        try:
            length_text = self.headers.get("Content-Length")
            if length_text is None:
                raise ValueError("Content-Length is required")
            length = int(length_text)
            if length < 0 or length > MAX_UPLOAD_BYTES + 1024 * 1024:
                self.send_error_json(413, "Upload is too large (30 MB maximum)", "too_large")
                return
            body = self.rfile.read(length)
            if parsed.path == "/api/parse":
                self.handle_parse(body)
                return
            if parsed.path == "/api/solve":
                self.handle_solve(body)
                return
            self.send_error_json(404, "Not found", "not_found")
        except LookupError as exc:
            self.send_error_json(404, str(exc), "session_missing")
        except (ValueError, TypeError) as exc:
            self.send_error_json(400, str(exc), "bad_request")
        except Exception as exc:
            # Do not expose a traceback or any uploaded cell contents in logs to
            # the browser.  The parser and solver have their own safe errors.
            self.send_error_json(500, "The preview could not complete this request", "internal")
            print(f"preview error: {type(exc).__name__}: {exc}", flush=True)

    def handle_parse(self, body: bytes) -> None:
        content_type = self.headers.get("Content-Type", "")
        if "multipart/form-data" not in content_type:
            raise ValueError("Use a file upload form")
        form = multipart_form(body, content_type, self.headers)
        filename, data = upload_file(form)
        options = parse_options(form)
        job_id, _path = new_job(filename, data)
        job = get_job(job_id)
        try:
            payload = read_schedule(job, options)
        except BbsError as exc:
            with JOBS_LOCK:
                JOBS.pop(job_id, None)
            try:
                os.unlink(job["path"])
            except OSError:
                pass
            self.send_json(422, {
                "ok": False,
                "error": {"code": exc.code, "message": exc.message, "detail": exc.detail},
            })
            return
        self.send_json(200, {
            "ok": True,
            "job_id": job_id,
            "filename": filename,
            "parse": payload,
            "parse_options": options,
        })

    def handle_solve(self, body: bytes) -> None:
        try:
            request = json.loads(body.decode("utf-8"))
        except (UnicodeDecodeError, json.JSONDecodeError) as exc:
            raise ValueError("Send a valid JSON request") from exc
        if not isinstance(request, dict):
            raise ValueError("Send a JSON object")
        job = get_job(str(request.get("job_id", "")))
        settings = solve_settings(request)
        try:
            record = solve_job_record(job, settings)
        except ValueError as exc:
            self.send_error_json(409, str(exc), "review_required")
            return
        self.send_json(200, {
            "ok": True,
            "job_id": job["id"],
            "filename": job["filename"],
            "record": record,
        })


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--host", default="0.0.0.0")
    parser.add_argument("--port", type=int, default=8000)
    args = parser.parse_args()
    server = ThreadingHTTPServer((args.host, args.port), PreviewHandler)
    server.daemon_threads = True
    print(f"Axumatic phone BBS tester listening on http://{args.host}:{args.port}", flush=True)
    try:
        server.serve_forever()
    except KeyboardInterrupt:
        pass
    finally:
        server.server_close()


if __name__ == "__main__":
    main()
