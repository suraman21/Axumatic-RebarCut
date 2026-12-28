"""Read a Bar Bending Schedule workbook and normalise it into JSON.

Why this lives in Python and not in PHP (ADR-0009):

* a schedule is a *document*, not a table — title rows, merged cells, units in
  the header, ``TOTAL`` footers, columns in whatever order the engineer chose.
  Getting that right needs iteration against real files, and the project's test
  loop is Python;
* it keeps ``ext-zip``/``ext-dom``/``ext-gd`` out of the import path, which
  matters on shared hosting;
* the output crosses the same trust boundary as the solver result: PHP
  re-validates every row before anything is stored, so a malformed or hostile
  workbook cannot reach the database on the parser's word alone.

CLI (called by PHP through proc_open, always with an argv array):

    python3 -m optimizer.bbs inspect --file S.xlsx
    python3 -m optimizer.bbs parse   --file S.xlsx --sheet 0 \
        --map member=0,diameter=3,quantity=5,length=6 --grade B500BWR --out -

Both print one JSON object on stdout. Exit codes: 0 ok, 2 unreadable/unsupported
input, 3 nothing that looks like a schedule was found.
"""

from __future__ import annotations

import argparse
import csv
import json
import os
import re
import sys
from dataclasses import dataclass, field
from typing import Any, Sequence

# Column keys the rest of the application understands (docs/DATA-MODEL.md §2).
FIELD_ALIASES: dict[str, tuple[str, ...]] = {
    "bar_mark": ("bar mark", "barmark", "mark", "bar no", "bar number", "ref", "label", "id"),
    "member_ref": (
        "footing id", "member", "member ref", "element", "location", "beam", "column",
        "slab", "footing", "grid", "axis", "zone", "panel",
    ),
    "diameter_mm": ("dia", "diameter", "dia (mm)", "diameter (mm)", "bar dia", "bar size", "size", "ø"),
    "length_mm": (
        "cutting length", "cut length", "cutting length (mm)", "length", "length (mm)",
        "piece length", "bar length", "cutting len",
    ),
    "quantity": ("no of bars", "no. of bars", "number of bars", "qty", "quantity", "nos", "no", "count", "pieces"),
    "grade": ("grade", "steel grade", "bar grade", "material", "type"),
    "spacing_mm": ("spacing", "spacing (mm)", "ctc", "spacing c/c", "pitch"),
    "notes": ("notes", "remarks", "comment", "description", "direction", "mat", "layer", "side", "position"),
}

REQUIRED_FIELDS = ("diameter_mm", "length_mm", "quantity")
OPTIONAL_FIELDS = ("bar_mark", "member_ref", "grade", "spacing_mm", "notes")

# A schedule header must contain at least this many of the required fields for us
# to call a row "the header row".
MIN_HEADER_HITS = 2

FOOTER_PATTERN = re.compile(r"^\s*(total|grand total|subtotal|sum|summary)\b", re.IGNORECASE)
DIAMETER_PATTERN = re.compile(r"(?:ø|dia\.?|t|y|d)?\s*(\d{1,3})\s*(?:mm)?", re.IGNORECASE)
NUMBER_PATTERN = re.compile(r"[-+]?\d+(?:[.,]\d+)?")
UNIT_IN_TEXT = re.compile(r"(mm|cm|m)\s*$", re.IGNORECASE)

MAX_SHEETS = 8
MAX_ROWS = 20_000
MAX_COLUMNS = 40


# --------------------------------------------------------------------------- #
# Small value parsing helpers
# --------------------------------------------------------------------------- #
def _clean(cell: Any) -> str:
    if cell is None:
        return ""
    if isinstance(cell, float) and cell.is_integer():
        return str(int(cell))
    return str(cell).strip()


def _normalise_header(text: str) -> str:
    text = _clean(text).lower()
    text = text.replace("ø", " dia ")
    text = re.sub(r"[_\n\r\t]+", " ", text)
    text = re.sub(r"[^a-z0-9./() ]+", " ", text)
    return re.sub(r"\s+", " ", text).strip()


def to_int_mm(value: Any, *, unit_hint: str = "mm") -> tuple[int | None, str | None]:
    """Parse a cell into integer millimetres.

    Returns ``(value, problem)``. ``problem`` is a machine code, so PHP owns the
    wording: ``not_a_number``, ``not_positive``, ``unit_ambiguous``, ``too_large``.

    Accepts ``3200``, ``"3,200"``, ``"3.20 m"``, ``"3200mm"``, ``12.5`` (rounded
    to the nearest millimetre — a BBS has no half millimetres).
    """
    if value is None or (isinstance(value, str) and value.strip() == ""):
        return None, "empty"

    if isinstance(value, bool):
        return None, "not_a_number"

    if isinstance(value, (int, float)):
        mm = float(value) * (1000.0 if unit_hint == "m" else 1.0)
        if mm <= 0:
            return None, "not_positive"
        if mm > 100_000:
            return None, "too_large"
        return int(round(mm)), None

    text = str(value).strip()
    unit = unit_hint
    match = UNIT_IN_TEXT.search(text)
    if match:
        unit = match.group(1).lower()
        text = text[: match.start()].strip()
    text = text.replace(" ", "").replace(",", "")
    if text.count(".") > 1:  # 3.200.000 style thousands separators
        text = text.replace(".", "")
    number = NUMBER_PATTERN.fullmatch(text)
    if not number:
        return None, "not_a_number"
    try:
        numeric = float(number.group(0))
    except ValueError:
        return None, "not_a_number"
    mm = numeric * (1000.0 if unit == "m" else 10.0 if unit == "cm" else 1.0)
    if mm <= 0:
        return None, "not_positive"
    if mm > 100_000:
        return None, "too_large"
    return int(round(mm)), None


def to_diameter(value: Any) -> tuple[int | None, str | None]:
    """``12``, ``"Ø12"``, ``"T12"``, ``"12 mm"``, ``"Y16"`` → integer mm."""
    if value is None or (isinstance(value, str) and value.strip() == ""):
        return None, "empty"
    if isinstance(value, bool):
        return None, "not_a_number"
    if isinstance(value, (int, float)):
        dia = int(round(float(value)))
    else:
        match = DIAMETER_PATTERN.search(str(value))
        if not match:
            return None, "not_a_number"
        dia = int(match.group(1))
    if dia <= 0:
        return None, "not_positive"
    if dia > 200:
        return None, "too_large"
    return dia, None


def to_quantity(value: Any) -> tuple[int | None, str | None]:
    if value is None or (isinstance(value, str) and value.strip() == ""):
        return None, "empty"
    if isinstance(value, bool):
        return None, "not_a_number"
    if isinstance(value, (int, float)):
        qty = float(value)
    else:
        text = str(value).strip().replace(" ", "")
        match = NUMBER_PATTERN.search(text)
        if not match:
            return None, "not_a_number"
        qty = float(match.group(0))
    if qty <= 0:
        return None, "not_positive"
    if qty != int(qty):
        return None, "not_a_whole_number"
    if qty > 10_000:
        return None, "too_large"
    return int(qty), None


def unit_from_header(text: str) -> str | None:
    """``Cutting Length (m)`` / ``Length [cm]`` → the unit the column is in."""
    match = re.search(r"[\(\[]\s*(mm|cm|m)\s*[\)\]]", _clean(text), re.IGNORECASE)
    return match.group(1).lower() if match else None


def _looks_numeric(value: Any) -> bool:
    if isinstance(value, (int, float)) and not isinstance(value, bool):
        return True
    text = _clean(value).replace(",", "")
    return bool(re.fullmatch(r"[-+]?\d+(?:\.\d+)?", text))


def _cell_text(row: Sequence[Any]) -> list[str]:
    return [_normalise_header(c) for c in row]


# --------------------------------------------------------------------------- #
# Workbook → grid
# --------------------------------------------------------------------------- #
def read_grid(path: str, sheet_index: int = 0) -> tuple[str, list[list[Any]]]:
    """Return ``(sheet_name, rows)`` for one sheet, capped by MAX_ROWS/COLUMNS."""
    ext = os.path.splitext(path)[1].lower()

    if ext in (".xlsx", ".xlsm"):
        try:
            import openpyxl  # imported lazily: CSV imports must not need it
        except ImportError as exc:  # pragma: no cover - deployment error
            raise BbsError("missing_dependency", f"openpyxl is required to read {ext}") from exc

        try:
            workbook = openpyxl.load_workbook(path, read_only=True, data_only=True)
        except Exception as exc:
            raise BbsError("unreadable_workbook", f"cannot open workbook: {exc}") from exc

        try:
            names = workbook.sheetnames[:MAX_SHEETS]
            if not names:
                raise BbsError("no_sheets", "the workbook has no sheets")
            if sheet_index < 0 or sheet_index >= len(names):
                raise BbsError(
                    "no_such_sheet",
                    f"sheet {sheet_index} does not exist (workbook has {len(names)})",
                )
            worksheet = workbook[names[sheet_index]]
            rows: list[list[Any]] = []
            for index, row in enumerate(worksheet.iter_rows(values_only=True)):
                if index >= MAX_ROWS:
                    break
                rows.append(list(row[:MAX_COLUMNS]))
            return names[sheet_index], rows
        finally:
            workbook.close()

    if ext in (".csv", ".txt"):
        try:
            with open(path, "r", encoding="utf-8-sig", newline="") as handle:
                sample = handle.read(4096)
                handle.seek(0)
                dialect = csv.Sniffer().sniff(sample, delimiters=",;\t|") if sample.strip() else csv.excel
                reader = csv.reader(handle, dialect)
                rows = [row[:MAX_COLUMNS] for _, row in zip(range(MAX_ROWS), reader)]
        except BbsError:
            raise
        except Exception as exc:
            raise BbsError("unreadable_workbook", f"cannot read CSV: {exc}") from exc
        return os.path.splitext(os.path.basename(path))[0], rows

    raise BbsError("unsupported_format", f"{ext or 'unknown'} files are not supported; use .xlsx, .xlsm or .csv")


# --------------------------------------------------------------------------- #
# Header detection and column mapping
# --------------------------------------------------------------------------- #
@dataclass
class HeaderProposal:
    row_index: int
    columns: dict[str, int]
    headers: list[str]
    score: float
    reasons: list[str] = field(default_factory=list)

    @property
    def missing(self) -> list[str]:
        return [f for f in REQUIRED_FIELDS if f not in self.columns]

    def as_dict(self) -> dict[str, Any]:
        return {
            "row_index": self.row_index,
            "columns": self.columns,
            "headers": self.headers,
            "score": round(self.score, 3),
            "missing": self.missing,
            "reasons": self.reasons,
        }


def _match_columns(cells: Sequence[str]) -> dict[str, int]:
    """Map field -> column index by exact-then-prefix alias matching."""
    mapping: dict[str, int] = {}
    used: set[int] = set()
    # Longest aliases first so "cutting length" wins over "length".
    aliases = sorted(
        ((field_name, alias) for field_name, names in FIELD_ALIASES.items() for alias in names),
        key=lambda pair: len(pair[1]),
        reverse=True,
    )
    for field_name, alias in aliases:
        if field_name in mapping:
            continue
        for column, cell in enumerate(cells):
            if column in used or not cell:
                continue
            if cell == alias or cell.startswith(alias + " ") or cell.startswith(alias + "("):
                mapping[field_name] = column
                used.add(column)
                break
    return mapping


def detect_header(rows: Sequence[Sequence[Any]], scan: int = 25) -> HeaderProposal | None:
    """Score the first ``scan`` rows and return the best header row."""
    best: HeaderProposal | None = None

    for index, row in enumerate(rows[:scan]):
        if not row:
            continue
        cells = _cell_text(row)
        if not any(cells):
            continue
        numeric_cells = sum(1 for cell in row if _looks_numeric(cell))
        if numeric_cells > max(1, len(cells) // 2):
            continue  # a header row is text, not a column of numbers

        columns = _match_columns(cells)
        hits = len(columns)
        if hits < MIN_HEADER_HITS:
            continue

        required_hits = sum(1 for name in REQUIRED_FIELDS if name in columns)
        score = required_hits * 2.0 + hits
        # Prefer the first row that explains the data below it.
        below = [r for r in rows[index + 1 : index + 4] if any(_clean(c) for c in r)]
        if below:
            covered = 0
            for name in ("length_mm", "quantity", "diameter_mm"):
                if name in columns:
                    col = columns[name]
                    if all(len(r) > col and _looks_numeric(r[col]) for r in below):
                        covered += 1
            score += covered

        candidate = HeaderProposal(
            row_index=index,
            columns=columns,
            headers=[_clean(c) for c in row],
            score=score,
            reasons=[f"{required_hits}/3 required columns, {hits} recognised"],
        )
        if best is None or candidate.score > best.score:
            best = candidate

    return best


def _is_footer(row: Sequence[Any]) -> bool:
    first = _clean(row[0]) if row else ""
    return bool(FOOTER_PATTERN.match(first))


# --------------------------------------------------------------------------- #
# Parse
# --------------------------------------------------------------------------- #
@dataclass
class ParsedRow:
    source_row: int
    bar_mark: str
    member_ref: str
    diameter_mm: int | None
    length_mm: int | None
    quantity: int | None
    grade: str
    spacing_mm: int | None
    notes: str
    raw: dict[str, Any]
    problems: list[dict[str, Any]]

    def as_dict(self) -> dict[str, Any]:
        return {
            "source_row": self.source_row,
            "bar_mark": self.bar_mark,
            "member_ref": self.member_ref,
            "diameter_mm": self.diameter_mm,
            "length_mm": self.length_mm,
            "quantity": self.quantity,
            "grade": self.grade,
            "spacing_mm": self.spacing_mm,
            "notes": self.notes,
            "raw": self.raw,
            "problems": self.problems,
        }


def _problem(row: int, field_name: str, code: str, value: Any) -> dict[str, Any]:
    return {
        "source_row": row,
        "field": field_name,
        "code": code,
        "value": None if value is None else str(value)[:80],
    }


def resolve_columns(proposal: HeaderProposal, override: dict[str, int] | None = None) -> dict[str, int]:
    """Detected columns with any user-supplied override applied on top."""
    columns = dict(proposal.columns)
    if override:
        for name, column in override.items():
            if name in FIELD_ALIASES and column >= 0:
                columns[name] = column
    return columns


def parse_rows(
    rows: Sequence[Sequence[Any]],
    proposal: HeaderProposal,
    *,
    default_grade: str = "",
    length_unit: str = "mm",
    mapping_override: dict[str, int] | None = None,
) -> list[ParsedRow]:
    """Turn data rows below the header into typed rows with per-cell problems."""
    columns = resolve_columns(proposal, mapping_override)

    # A header that states its unit beats the CLI default: the engineer already
    # said which unit the column is in.
    effective_unit = length_unit
    length_column = columns.get("length_mm")
    if length_column is not None and length_column < len(proposal.headers):
        effective_unit = unit_from_header(proposal.headers[length_column]) or length_unit

    parsed: list[ParsedRow] = []
    for offset, row in enumerate(rows[proposal.row_index + 1 :]):
        source_row = proposal.row_index + 2 + offset  # 1-based, as the sheet shows
        if not any(_clean(c) for c in row):
            continue
        if _is_footer(row):
            break

        def cell(field_name: str) -> Any:
            column = columns.get(field_name)
            if column is None or column >= len(row):
                return None
            return row[column]

        diameter, dia_problem = to_diameter(cell("diameter_mm"))
        length, length_problem = to_int_mm(cell("length_mm"), unit_hint=effective_unit)
        quantity, qty_problem = to_quantity(cell("quantity"))
        spacing, _ = to_int_mm(cell("spacing_mm"), unit_hint=effective_unit)

        problems: list[dict[str, Any]] = []
        for field_name, problem in (
            ("diameter_mm", dia_problem),
            ("length_mm", length_problem),
            ("quantity", qty_problem),
        ):
            if problem:
                problems.append(_problem(source_row, field_name, problem, cell(field_name)))

        grade = _clean(cell("grade")) or default_grade

        raw = {
            _clean(header)[:40] or f"column_{index + 1}": _clean(row[index])[:120]
            for index, header in enumerate(proposal.headers)
            if index < len(row)
        }

        parsed.append(
            ParsedRow(
                source_row=source_row,
                bar_mark=_clean(cell("bar_mark"))[:64],
                member_ref=_clean(cell("member_ref"))[:120],
                diameter_mm=diameter,
                length_mm=length,
                quantity=quantity,
                grade=grade[:32],
                spacing_mm=spacing,
                notes=_clean(cell("notes"))[:255],
                raw=raw,
                problems=problems,
            )
        )

    return parsed


# --------------------------------------------------------------------------- #
# Public entry points
# --------------------------------------------------------------------------- #
class BbsError(Exception):
    def __init__(self, code: str, message: str) -> None:
        super().__init__(message)
        self.code = code
        self.message = message


def inspect_file(path: str) -> dict[str, Any]:
    """Describe every sheet so the UI can offer a sheet picker + mapping."""
    sheets: list[dict[str, Any]] = []
    ext = os.path.splitext(path)[1].lower()

    if ext in (".xlsx", ".xlsm"):
        try:
            import openpyxl
        except ImportError as exc:  # pragma: no cover
            raise BbsError("missing_dependency", "openpyxl is required to read xlsx") from exc
        try:
            workbook = openpyxl.load_workbook(path, read_only=True, data_only=True)
        except Exception as exc:
            raise BbsError("unreadable_workbook", f"cannot open workbook: {exc}") from exc
        try:
            names = workbook.sheetnames[:MAX_SHEETS]
            for index, name in enumerate(names):
                worksheet = workbook[name]
                rows: list[list[Any]] = []
                for row_number, row in enumerate(worksheet.iter_rows(values_only=True)):
                    if row_number >= 60:  # only the head matters for detection
                        break
                    rows.append(list(row[:MAX_COLUMNS]))
                proposal = detect_header(rows)
                sheets.append(_describe_sheet(index, name, rows, proposal))
        finally:
            workbook.close()
        return {"ok": True, "sheets": sheets, "format": ext.lstrip(".")}

    name, rows = read_grid(path, 0)
    proposal = detect_header(rows[:60])
    return {"ok": True, "sheets": [_describe_sheet(0, name, rows, proposal)], "format": ext.lstrip(".")}


def _describe_sheet(index: int, name: str, rows: Sequence[Sequence[Any]], proposal: HeaderProposal | None) -> dict[str, Any]:
    sample: list[list[str]] = []
    if proposal is not None:
        for row in rows[proposal.row_index + 1 : proposal.row_index + 4]:
            sample.append([_clean(c)[:40] for c in row[:MAX_COLUMNS]])
    return {
        "index": index,
        "name": name,
        "detected_rows": len(rows),
        "header": proposal.as_dict() if proposal else None,
        "sample_rows": sample,
    }


def parse_file(
    path: str,
    sheet_index: int = 0,
    *,
    default_grade: str = "",
    length_unit: str = "mm",
    mapping_override: dict[str, int] | None = None,
) -> dict[str, Any]:
    name, rows = read_grid(path, sheet_index)
    proposal = detect_header(rows)
    if proposal is None:
        raise BbsError(
            "no_header",
            "no row looks like a schedule header (need at least two of: diameter, "
            "cutting length, quantity)",
        )

    columns = resolve_columns(proposal, mapping_override)
    missing = [name for name in REQUIRED_FIELDS if name not in columns]
    if missing:
        raise BbsError(
            "missing_columns",
            "could not find these columns: " + ", ".join(missing) + "; map them by hand",
        )

    parsed = parse_rows(
        rows,
        proposal,
        default_grade=default_grade,
        length_unit=length_unit,
        mapping_override=mapping_override,
    )

    return {
        "ok": True,
        "sheet": {"index": sheet_index, "name": name},
        "header": proposal.as_dict(),
        "units": {"length": _length_unit_for(proposal.headers, columns, length_unit)},
        "rows": [row.as_dict() for row in parsed],
        "stats": {
            "rows": len(parsed),
            "clean": sum(1 for row in parsed if not row.problems),
            "with_problems": sum(1 for row in parsed if row.problems),
            # Pieces that can be cut if every believable row is kept; flagged
            # pieces are the ones the operator still has to look at.
            "pieces": sum(row.quantity or 0 for row in parsed if not row.problems),
            "pieces_flagged": sum(row.quantity or 0 for row in parsed if row.problems),
            "total_length_mm": sum(
                (row.length_mm or 0) * (row.quantity or 0) for row in parsed if not row.problems
            ),
        },
    }


def _length_unit_for(headers: Sequence[str], columns: dict[str, int], default: str) -> str:
    column = columns.get("length_mm")
    if column is not None and column < len(headers):
        return unit_from_header(headers[column]) or default
    return default


def _parse_map(text: str | None) -> dict[str, int] | None:
    if not text:
        return None
    mapping: dict[str, int] = {}
    for part in text.split(","):
        part = part.strip()
        if not part:
            continue
        name, _, column = part.partition("=")
        if not name or not column.strip().lstrip("-").isdigit():
            raise BbsError("bad_mapping", f"cannot read mapping entry {part!r} (expected field=column)")
        mapping[name.strip()] = int(column)
    return mapping


def emit(payload: dict[str, Any], out: str) -> None:
    text = json.dumps(payload, separators=(",", ":"), ensure_ascii=False)
    if out == "-":
        sys.stdout.write(text)
        sys.stdout.flush()
        return
    tmp = out + ".tmp"
    with open(tmp, "w", encoding="utf-8") as handle:
        handle.write(text)
    os.replace(tmp, out)


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description="Read a Bar Bending Schedule workbook")
    sub = parser.add_subparsers(dest="command", required=True)

    inspect_cmd = sub.add_parser("inspect", help="list sheets and propose a header/mapping")
    inspect_cmd.add_argument("--file", required=True)
    inspect_cmd.add_argument("--out", default="-")

    parse_cmd = sub.add_parser("parse", help="normalise one sheet into rows")
    parse_cmd.add_argument("--file", required=True)
    parse_cmd.add_argument("--sheet", type=int, default=0)
    parse_cmd.add_argument("--map", dest="mapping", default=None, help="field=column,...")
    parse_cmd.add_argument("--grade", default="", help="grade applied where the sheet has none")
    parse_cmd.add_argument("--length-unit", default="mm", choices=("mm", "cm", "m"))
    parse_cmd.add_argument("--out", default="-")

    args = parser.parse_args(argv)

    try:
        if args.command == "inspect":
            emit(inspect_file(args.file), args.out)
            return 0
        payload = parse_file(
            args.file,
            args.sheet,
            default_grade=args.grade,
            length_unit=args.length_unit,
            mapping_override=_parse_map(args.mapping),
        )
        emit(payload, args.out)
        return 0
    except BbsError as exc:
        emit({"ok": False, "error": {"code": exc.code, "message": exc.message}}, args.out)
        return 2 if exc.code in ("unreadable_workbook", "unsupported_format", "missing_dependency") else 3
    except Exception as exc:  # pragma: no cover - defensive
        emit({"ok": False, "error": {"code": "internal", "message": str(exc)}}, args.out)
        return 4


if __name__ == "__main__":
    sys.exit(main())
