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
import difflib
import json
import os
import re
import sys
from dataclasses import dataclass, field
from typing import Any, Mapping, Sequence

# Column keys the rest of the application understands (docs/DATA-MODEL.md §2).
FIELD_ALIASES: dict[str, tuple[str, ...]] = {
    "bar_mark": (
        "bar mark", "barmark", "bar mk", "mark", "bar no", "bar number", "bar id",
        "ref", "reference", "label", "member mark", "bbs mark",
    ),
    "member_ref": (
        "footing id", "member", "member id", "member ref", "element", "location",
        "beam", "column", "slab", "footing", "grid", "axis", "zone", "panel",
        "structure", "part", "item", "description of member",
    ),
    "diameter_mm": (
        "dia", "diameter", "bar dia", "bar diameter", "bar size", "size", "ø",
        "bar ø", "φ",
    ),
    "length_mm": (
        "cutting length", "cut length", "cutting len", "length", "piece length",
        "bar length", "cut", "len", "l", "total length", "developed length",
        "cutting size",
    ),
    "quantity": (
        "no of bars", "number of bars", "number", "qty", "quantity", "nos", "count",
        "pieces", "q'ty", "qty.", "no.", "no", "bars", "nos.", "unit qty",
        "quant", "qnty", "q'nty",
    ),
    "grade": ("grade", "steel grade", "bar grade", "material", "material grade", "type", "spec"),
    "spacing_mm": ("spacing", "ctc", "c/c", "spacing c/c", "pitch", "spacing mm", "spc"),
    "notes": (
        "notes", "note", "remarks", "remark", "comment", "description", "direction",
        "mat", "layer", "side", "position", "details", "bending",
    ),
}

REQUIRED_FIELDS = ("diameter_mm", "length_mm", "quantity")
OPTIONAL_FIELDS = ("bar_mark", "member_ref", "grade", "spacing_mm", "notes")

# How a heading was recognised, strongest first. ``contains`` is still the sheet
# naming the column — "Required Qty" *is* a quantity — so it counts as stated;
# it is reported separately from ``exact`` so the preview can show that the
# heading carried extra words. ``fuzzy`` is a heading one or two letters away
# from a name the reader knows ("Quanity", "Cuting Length"): it is *not* stated,
# so its column has to earn its confidence from the values below it.
_MATCH_QUALITY = {3: "exact", 2: "prefix", 1: "contains", 0: "fuzzy"}

# A misspelling is close: 0.86 lets "quanity"→"quantity" (0.88) and
# "cuting length"→"cutting length" (0.96) through while "note"→"nos" (0.57) and
# "grade"→"mark" (0.44) stay out. Two fields that guess equally well are not
# guessed between: the column becomes a question instead.
FUZZY_RATIO = 0.86
FUZZY_MIN_ALIAS = 4
FUZZY_CONTEST = 0.03


# Short human labels for reasons the sidecar writes into a payload (the full
# sentences live in PHP, which owns the wording).
FIELD_LABELS = {
    "diameter_mm": "a diameter",
    "length_mm": "a cutting length",
    "quantity": "a bar count",
    "spacing_mm": "a spacing",
    "grade": "a grade",
    "bar_mark": "a bar mark",
    "member_ref": "a member",
    "notes": "a note",
}

# A schedule header must contain at least this many of the required fields for us
# to call a row "the header row".
MIN_HEADER_HITS = 2

# How many rows under a heading-less candidate to look for the real heading. A
# title block ends two or three rows above the columns; a second table's heading
# does not, so the window stays short on purpose.
WEAK_WINDOW = 4

# "SUB TOTAL", "Sub-Total", "S/Total", "GRAND TOTAL", "Total:", "Summary" and a
# lone "Σ" all mean the same thing on a schedule: the line is arithmetic, not a bar.
FOOTER_PATTERN = re.compile(
    r"^\s*(?:sub[\s\-–./]*total|grand[\s\-–./]*total|s\s*/\s*total|net[\s\-–./]*total"
    r"|total|sum(?:mary)?|\u03a3)\b",
    re.IGNORECASE,
)
DIAMETER_PATTERN = re.compile(r"(?:ø|dia\.?|t|y|d)?\s*(\d{1,3})\s*(?:mm)?", re.IGNORECASE)
NUMBER_PATTERN = re.compile(r"[-+]?\d+(?:[.,]\d+)?")
UNIT_IN_TEXT = re.compile(r"(mm|cm|m)\s*$", re.IGNORECASE)

MAX_SHEETS = 8
MAX_ROWS = 20_000
MAX_COLUMNS = 40

# The upload contract is shared with FileStore and the browser.  Macro-enabled
# workbooks are read as data only; openpyxl never executes their VBA project.
WORKBOOK_EXTENSIONS = (".xlsx", ".xlsm")
DELIMITED_EXTENSIONS = (".csv", ".txt")
SUPPORTED_EXTENSIONS = WORKBOOK_EXTENSIONS + DELIMITED_EXTENSIONS


# --------------------------------------------------------------------------- #
# Small value parsing helpers
# --------------------------------------------------------------------------- #
def _clean(cell: Any) -> str:
    if cell is None:
        return ""
    if isinstance(cell, float) and cell.is_integer():
        return str(int(cell))
    return str(cell).strip()


def _fold(value: Any) -> str:
    """A heading, comparable: case, spacing and punctuation removed."""
    return re.sub(r"[^a-z0-9]+", " ", _clean(value).lower()).strip()


def _normalise_header(text: str) -> str:
    text = _clean(text).lower()
    text = text.replace("ø", " dia ").replace("φ", " dia ")
    text = re.sub(r"[_\n\r\t]+", " ", text)
    text = re.sub(r"[^a-z0-9/() ]+", " ", text)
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
        scale = 1000.0 if unit_hint == "m" else 10.0 if unit_hint == "cm" else 1.0
        mm = float(value) * scale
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
    text = _clean(value).replace(",", "").replace(" ", "")
    return bool(re.fullmatch(r"[-+]?\d+(?:\.\d+)?", text))


# --------------------------------------------------------------------------- #
# Workbook → grid
# --------------------------------------------------------------------------- #
def read_grid(path: str, sheet_index: int = 0) -> tuple[str, list[list[Any]]]:
    """Return ``(sheet_name, rows)`` for one sheet, capped by MAX_ROWS/COLUMNS."""
    ext = os.path.splitext(path)[1].lower()

    if ext in WORKBOOK_EXTENSIONS:
        try:
            import openpyxl  # imported lazily: delimited imports must not need it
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

    if ext in DELIMITED_EXTENSIONS:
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

    raise BbsError(
        "unsupported_format",
        f"{ext or 'unknown'} files are not supported; use .xlsx, .xlsm, .csv or .txt",
    )


# --------------------------------------------------------------------------- #
# Header detection and column mapping
# --------------------------------------------------------------------------- #
@dataclass
class HeaderProposal:
    """One table's heading: where it is, what it maps, and how sure we are."""

    row_index: int
    columns: dict[str, int]
    headers: list[str]
    score: float
    reasons: list[str] = field(default_factory=list)
    header_rows: list[int] = field(default_factory=list)
    quality: dict[str, str] = field(default_factory=dict)
    fit: dict[str, float] = field(default_factory=dict)
    first_data_row: int = 0
    last_data_row: int = 0
    group_label: str = ""
    # (index, total) when two tables share a worksheet side by side
    segment: tuple[int, int] | None = None
    # How sure each required field's reading is, and what else it could be.
    confidence: dict[str, str] = field(default_factory=dict)
    evidence: dict[str, dict[str, Any]] = field(default_factory=dict)

    @property
    def span(self) -> int:
        """Rows the heading occupies (2 when a group title sits above the columns)."""
        return max(1, len(self.header_rows) or 1)

    @property
    def missing(self) -> list[str]:
        return [f for f in REQUIRED_FIELDS if f not in self.columns]

    def as_dict(self) -> dict[str, Any]:
        payload: dict[str, Any] = {
            "row_index": self.row_index,
            "header_rows": self.header_rows or [self.row_index],
            "columns": self.columns,
            "headers": self.headers,
            "score": round(self.score, 3),
            "missing": self.missing,
            "reasons": self.reasons,
            "rows": max(0, self.last_data_row - self.first_data_row + 1),
        }
        if self.quality:
            payload["match"] = self.quality
        if self.segment is not None:
            payload["segment"] = [self.segment[0], self.segment[1]]
        if self.confidence:
            payload["confidence"] = self.confidence
        return payload


def _forward_fill(cells: Sequence[str]) -> list[str]:
    """Merged group headings only write their text into the first cell."""
    filled: list[str] = []
    last = ""
    for cell in cells:
        if cell:
            last = cell
        filled.append(last)
    return filled


def _has_digit(text: str) -> bool:
    return any(character.isdigit() for character in text)


def _ratio(left: str, right: str) -> float:
    """``difflib``'s sequence ratio, after a cheap exact prune.

    ``quick_ratio`` is an upper bound computed from letter counts in linear time;
    when it is already below the threshold the full ratio cannot reach it either,
    so the quadratic comparison is skipped. On a heading sheet almost every
    (cell, alias) pair is pruned this way, which is the difference between a typo
    test that costs a tenth of the read and one that costs a third of it.
    """
    matcher = difflib.SequenceMatcher(None, left, right)
    if matcher.quick_ratio() < FUZZY_RATIO:
        return 0.0
    return matcher.ratio()


def _similar(left: str, right: str) -> float:
    """How close two normalised headings are, 0..1 — a typo test, not a guess.

    ``difflib`` is in the standard library, so teaching the reader misspellings
    costs no dependency on the machine that has to run it. Three readings, best
    wins: the whole cell, each of the cell's words, and the letters in order —
    because the commonest typos are not substitutions but transpositions
    ("lenght", "widht"), which a sequence ratio scores badly.
    """
    best = _ratio(left, right)
    if best < FUZZY_RATIO:
        # Nothing else can rescue a cell this far away, and the word and
        # transposition readings are the expensive ones.
        words = [word for word in left.split() if len(word) >= 5]
        for word in words:
            best = max(best, _ratio(word, right))
            if best >= FUZZY_RATIO:
                break
        else:
            if len(right) >= 5 and sorted(left.replace(" ", "")) == sorted(right.replace(" ", "")):
                best = max(best, 0.95)  # the same letters, in a different order
    return best


def _match_columns(
    cells: Sequence[str], *, glued: bool = False
) -> tuple[dict[str, int], dict[str, str]]:
    """Map field -> column index, plus *how* each field was recognised.

    Every (heading, alias) pair is a candidate; the strongest candidates win
    first, one field and one column each. Strongest means: the heading *is* the
    alias, then a required field over an optional one, then the longer alias — so
    "Direction" becomes the notes column ahead of "Mat", "Cutting Length" wins
    over "Length", and "No. of Bars" is the quantity rather than a bar mark.
    """
    pairs: list[tuple[str, str]] = []
    for field_name, aliases in FIELD_ALIASES.items():
        seen: set[str] = set()
        for alias in aliases:
            normalised = _normalise_header(alias)
            if normalised and normalised not in seen:
                seen.add(normalised)
                pairs.append((field_name, normalised))

    candidates: list[tuple[tuple[int, int, int], str, int]] = []
    # (ratio, field, alias length) per column, for headings one letter away from
    # a name the reader knows. Resolved after the exact tiers, so a real heading
    # always wins over a typo of another.
    misspelt: dict[int, list[tuple[float, str, int]]] = {}
    for column, cell in enumerate(cells):
        if not cell:
            continue
        padded = f" {cell} "
        for field_name, alias in pairs:
            if (
                cell == alias
                or cell.startswith(alias + "(")
                or cell.startswith(alias + " (")
                or cell.startswith(alias + " [")
            ):
                tier = 3  # "Dia (mm)" is the heading "Dia" with its unit attached
            elif (
                cell.startswith(alias + " ")
                or cell.startswith(alias + "/")
                or cell.startswith(alias + ":")
            ):
                tier = 2
            elif (
                not glued
                and len(alias) >= 3
                and not _has_digit(cell)
                and f" {alias} " in padded
            ):
                # The field's own word with a qualifier in front of it: "Required
                # Qty", "Rebar Dia.", "Total Cutting Length", "Cumulative Number
                # of Bars". A sheet names the column; it just does not always name
                # it first. One-letter and two-letter aliases ("l", "no") stay out
                # of this tier, because inside another word's neighbourhood they
                # mean nothing, and so does any cell carrying a digit: "Ø12 … 6 nos"
                # is a bar, not a heading.
                tier = 1
            else:
                if glued or _has_digit(cell) or len(alias) < FUZZY_MIN_ALIAS:
                    continue
                ratio = _similar(cell, alias)
                if ratio < FUZZY_RATIO:
                    continue
                misspelt.setdefault(column, []).append((ratio, field_name, len(alias)))
                continue
            rank = (tier, 1 if field_name in REQUIRED_FIELDS else 0, len(alias))
            candidates.append((rank, field_name, column))

    for column, guesses in misspelt.items():
        guesses.sort(key=lambda guess: (guess[0], guess[2]), reverse=True)
        best_ratio, best_field, best_length = guesses[0]
        near_ties = {
            field_name
            for ratio, field_name, _length in guesses[1:]
            if field_name != best_field and ratio > best_ratio - FUZZY_CONTEST
        }
        if near_ties:
            # "Qty count" would be a quantity and a count; two equally good
            # readings of one heading are a question, never a coin toss.
            continue
        candidates.append(
            ((0, 1 if best_field in REQUIRED_FIELDS else 0, best_length), best_field, column)
        )

    candidates.sort(key=lambda entry: entry[0], reverse=True)
    mapping: dict[str, int] = {}
    quality: dict[str, str] = {}
    used: set[int] = set()
    for rank, field_name, column in candidates:
        if field_name in mapping or column in used:
            continue
        mapping[field_name] = column
        quality[field_name] = _MATCH_QUALITY[rank[0]]
        used.add(column)
    return mapping, quality


def _cell_text(row: Sequence[Any]) -> list[str]:
    return [_normalise_header(c) for c in row]


# Spreadsheet cells are often text even when they contain measurements.  A
# row such as ``SR-002-C | Ø16 | 5165mm | 142 pcs`` therefore looks like a
# row of words to a naive "is this numeric?" test.  These deliberately small
# recognisers are used only to keep data rows out of header detection; they do
# not decide the final mapping.
_DIAMETER_CELL = re.compile(
    r"^\s*(?:(?:ø|φ|dia\.?|ds\.?|d|t|y)\s*[-– ]?)?\s*\d{1,3}\s*(?:mm)?\s*$",
    re.IGNORECASE,
)
_QUANTITY_CELL = re.compile(
    r"^\s*[-+]?\d[\d\s,]*(?:\.\d+)?\s*"
    r"(?:pcs?\.?|pieces?|nos?\.?|no\.?|nrs?\.?|each|ea\.?|units?|bars?|qty)?\s*$",
    re.IGNORECASE,
)
_BAR_MARK_CELL = re.compile(
    r"^(?:[A-Za-z][A-Za-z0-9]*(?:[-_/][A-Za-z0-9]+)+|[A-Za-z]+\d+)$"
)


def _is_diameter_cell(value: Any) -> bool:
    if value is None or isinstance(value, bool):
        return False
    if isinstance(value, (int, float)):
        return True
    return bool(_DIAMETER_CELL.fullmatch(_clean(value)))


def _is_length_cell(value: Any) -> bool:
    if value is None or isinstance(value, bool):
        return False
    if isinstance(value, (int, float)):
        return True
    _mm, problem = to_int_mm(value)
    return problem not in ("empty", "not_a_number")


def _is_quantity_cell(value: Any) -> bool:
    if value is None or isinstance(value, bool):
        return False
    if isinstance(value, (int, float)):
        return True
    return bool(_QUANTITY_CELL.fullmatch(_clean(value)))


def _is_bar_mark_cell(value: Any) -> bool:
    return bool(_BAR_MARK_CELL.fullmatch(_clean(value)))


def _looks_like_bar_row(row: Sequence[Any]) -> bool:
    """Would this row be read as a bar rather than as column names?

    Spreadsheet cells are often text even when they contain measurements.  The
    guard deliberately requires measurement evidence, rather than treating any
    row with two numbers as a bar: ``150 c/c`` is spacing, not a diameter, and
    must remain available to the existing contradicted-heading question.
    """
    shapes: set[str] = set()
    has_mark = False
    numeric_count = 0
    explicit_diameter = False
    bare_diameter = False
    explicit_measurement = False
    for value in row:
        text = _clean(value)
        if not text:
            continue
        if _looks_numeric(value):
            numeric_count += 1
        if _is_diameter_cell(value):
            shapes.add("diameter_mm")
            diameter, _ = to_diameter(value)
            if diameter is not None and 6 <= diameter <= 40:
                if isinstance(value, str) and re.match(
                    r"^\s*(?:ø|φ|dia\.?|ds\.?|d|t|y)\s*[-– ]?\s*\d|^\s*\d{1,3}\s*mm\s*$",
                    value,
                    re.IGNORECASE,
                ):
                    explicit_diameter = True
        if _is_length_cell(value):
            shapes.add("length_mm")
        if _is_quantity_cell(value):
            shapes.add("quantity")
        if _is_bar_mark_cell(value):
            has_mark = True
        if isinstance(value, str) and re.search(
            r"(?:mm|cm|m|pcs?\.?|pieces?|nos?\.?|no\.?|nrs?\.?|each|ea\.?)\s*$",
            text,
            re.IGNORECASE,
        ):
            explicit_measurement = True

    # A bare diameter is only useful as evidence when the row has at least
    # three numeric cells; otherwise a quantity such as 8 could be mistaken for
    # the diameter in a spacing row.
    if numeric_count >= 3:
        for value in row:
            if _is_diameter_cell(value):
                diameter, _ = to_diameter(value)
                if diameter is not None and 6 <= diameter <= 40:
                    bare_diameter = True
                    break

    if len(shapes) == 3 and (
        explicit_diameter or bare_diameter or (has_mark and explicit_measurement)
    ):
        return True
    if has_mark and len(shapes) >= 2 and (
        explicit_diameter or bare_diameter or explicit_measurement
    ):
        return True
    return bool(
        (explicit_diameter or bare_diameter)
        and len(shapes) >= 2
        and explicit_measurement
    )


def _mostly_text(row: Sequence[Any]) -> bool:
    cells = [_clean(c) for c in row]
    filled = [c for c in cells if c]
    if not filled:
        return False
    numeric = sum(1 for c in filled if _looks_numeric(c))
    return numeric * 2 <= len(filled)


def _column_values(
    rows: Sequence[Sequence[Any]], start: int, column: int, limit: int = 12
) -> list[Any]:
    values: list[Any] = []
    for row in rows[start : start + limit]:
        if not any(_clean(c) for c in row) or _is_footer(row):
            continue
        values.append(row[column] if column < len(row) else None)
    return values


def _fit_score(field_name: str, values: Sequence[Any]) -> float:
    """Do the cells below a heading actually look like that field?

    ``+1.5`` when every sampled cell fits, negative when they contradict. This is
    what lets "Size / Len / Count" through while refusing a "Size" column of
    quantities, and it is the only reason a title row is never mistaken for a
    header: its cells fit nothing.
    """
    good = bad = 0
    for value in values:
        if value is None or _clean(value) == "":
            continue
        if field_name == "diameter_mm":
            dia, _ = to_diameter(value)
            if dia is None or not 6 <= dia <= 40:
                bad += 1  # a diameter no bar is made in
            else:
                good += 1
        elif field_name == "length_mm":
            mm, problem = to_int_mm(value, unit_hint="mm")
            if mm is None:
                bad += 1
            elif 100 <= mm <= 12_000 or to_int_mm(value)[1] is None and 0 < mm < 13:
                good += 1
            else:
                bad += 1  # 37 600 is a total length, not a cutting length
        elif field_name == "quantity":
            qty, _ = to_quantity(value)
            if qty is None or qty > 1_000:
                bad += 1  # a count of bars in one schedule row is small
            else:
                good += 1
        elif field_name == "spacing_mm":
            mm, _ = to_int_mm(value)
            if mm is not None and 20 <= mm <= 600:
                good += 1
        else:
            return 0.0
    sample = good + bad
    if sample == 0:
        return 0.0
    return round((good - bad) / sample * 1.5 * min(1.0, sample / 3), 3)


# --------------------------------------------------------------------------- #
# Read the values when the heading is not a heading
# --------------------------------------------------------------------------- #
# The load-bearing idea of this section: a schedule column says what it is twice —
# once in its heading, once in the values below it. When the heading is a word no
# reader knows ("Item", "Size", "Col 3"), the values still say "bar diameter" or
# "a count of bars", and that is enough to import a real workbook without a
# mapping form. A column is only *inferred* when the evidence is one-sided, and
# the preview says which ones were (match: "inferred").

STOCK_DIAMETERS = frozenset({6, 8, 10, 12, 14, 16, 20, 24, 25, 28, 32, 36, 40})
DIAMETER_PREFIX = re.compile(r"^\s*(?:ø|Ø|φ|Φ|dia\.?|ds\.?|d|t|y)\s*[-– ]?\s*\d", re.IGNORECASE)
CELL_UNIT = re.compile(r"\b(mm|cm|m)\b\s*$", re.IGNORECASE)
# A count is a number, optionally followed by a word for "pieces". "B500BWR" is
# not a count of 500, and a schedule is full of numbers hiding inside words.
COUNT_CELL = re.compile(
    r"^\s*(\d{1,5})(?:\.0+)?\s*(?:pcs?\.?|pieces?|nos?\.?|no\.?|nrs?\.?|each|ea\.?"
    r"|units?|bars?|qty)?\s*$",
    re.IGNORECASE,
)

# Minimum evidence for each field: below this a column stays unmapped and the
# preview asks, rather than importing a guess.
INFER_THRESHOLD = {"diameter_mm": 1.3, "length_mm": 0.9, "quantity": 1.3}
MIN_SAMPLE = 2


def _lookahead_end(rows: Sequence[Sequence[Any]], start: int, limit: int = 200) -> int:
    """Rows below a heading that can be sampled: stops at a gap or a subtotal."""
    blanks = 0
    for index in range(start, min(len(rows), start + limit)):
        row = rows[index]
        if _blank(row):
            blanks += 1
            if blanks >= BLANK_GAP:
                return index
            continue
        blanks = 0
        if _is_footer(row):
            return index
    return min(len(rows), start + limit)


def _data_values(
    rows: Sequence[Sequence[Any]], start: int, end: int, column: int, limit: int = 80
) -> list[Any]:
    values: list[Any] = []
    for index in range(start, min(len(rows), end)):
        row = rows[index]
        if _blank(row) or _is_footer(row):
            continue
        value = row[column] if column < len(row) else None
        if _clean(value) == "":
            continue
        values.append(value)
        if len(values) >= limit:
            break
    return values


def _diameter_evidence(values: Sequence[Any]) -> float:
    """``Ø12``, ``D12``, ``T16``, ``12mm``, ``12`` — a diameter column, or not."""
    parsed: list[int] = []
    prefixed = 0
    for value in values:
        dia, _problem = to_diameter(value)
        if dia is None:
            continue
        parsed.append(dia)
        if isinstance(value, str) and DIAMETER_PREFIX.match(value):
            prefixed += 1
    if not parsed:
        return 0.0
    share = len(parsed) / len(values)
    if share < 0.8:
        return 0.0
    score = share
    if prefixed * 3 >= len(values):
        score += 1.0  # "Ø" or "D" in front is the strongest signal there is
    distinct = set(parsed)
    if distinct <= STOCK_DIAMETERS and len(distinct) <= 8:
        score += 0.5  # 12/16/20 are bar sizes; 64/12 are not
    return round(score, 3)


def _length_evidence(values: Sequence[Any]) -> float:
    """A cutting length is 100–12 000 mm, or a small number with a unit on it."""
    plausible = 0
    stated = 0
    magnitudes: list[int] = []
    for value in values:
        mm, problem = to_int_mm(value)
        if mm is None or problem is not None:
            continue
        if isinstance(value, str) and CELL_UNIT.search(_clean(value)):
            stated += 1
            plausible += 1
            magnitudes.append(mm)
        elif 100 <= mm <= 12_000:
            plausible += 1
            magnitudes.append(mm)
        elif isinstance(value, (int, float)) and 0 < float(value) < 12:
            plausible += 1  # bare metres, the ambiguity is reported elsewhere
            magnitudes.append(mm)
    if not plausible:
        return 0.0
    share = plausible / len(values)
    if share < 0.8:
        return 0.0
    score = share
    if stated:
        score += 0.5  # "2,350 mm" said what it was
    if len(magnitudes) >= 3 and min(magnitudes) < max(magnitudes):
        score += 0.3  # a column of one constant is a setting, not a schedule
    return round(score, 3)


def _count_of(value: Any) -> int | None:
    """The count in ``64``, ``64 pcs``, ``16 No.``, ``12 each`` — nothing else."""
    if isinstance(value, bool):
        return None
    if isinstance(value, int):
        return value if 0 < value <= 10_000 else None
    if isinstance(value, float):
        return int(value) if value.is_integer() and 0 < value <= 10_000 else None
    text = _clean(value)
    if not text:
        return None
    match = COUNT_CELL.match(text)
    if not match:
        return None
    count = int(match.group(1))
    return count if 0 < count <= 10_000 else None


def _quantity_evidence(values: Sequence[Any]) -> float:
    """``64``, ``64 pcs``, ``16 No.``, ``12 each`` — a count, not a length."""
    counts: list[int] = []
    for value in values:
        count = _count_of(value)
        if count is None:
            continue
        counts.append(count)
    if not counts:
        return 0.0
    share = len(counts) / len(values)
    if share < 0.9:
        return 0.0
    if len(set(counts)) < 2:
        # A column of one repeated number is a setting (a 150 mm spacing), and
        # calling it a count would multiply every bar by 150.
        return 0.0
    score = share + (0.6 if share == 1.0 else 0.0)
    if max(counts) <= 1_000:
        score += 0.3
    if sorted(counts)[len(counts) // 2] >= 100:
        # Rows of 150, 200, 250 are spacings far more often than they are counts
        # of bars in one line of a schedule.
        score *= 0.8
    score += 0.2
    return round(score, 3)


_EVIDENCE = {
    "diameter_mm": _diameter_evidence,
    "length_mm": _length_evidence,
    "quantity": _quantity_evidence,
}


def infer_columns(
    rows: Sequence[Sequence[Any]],
    start: int,
    end: int,
    columns: dict[str, int],
    quality: dict[str, str],
    bounds: tuple[int, int] | None = None,
) -> list[str]:
    """Let the values correct and complete the headings.

    Two passes, both only for the three fields a schedule cannot do without:

    1. **Drop a heading the values contradict.** A "Qty" column full of
       "2 350 mm" is not a quantity. One stray note under a column is not a
       contradiction, so this only fires when most cells disagree.
    2. **Fill a required field from the column whose values say what it is.**
       A column may be taken from an *optional* field ("Item", "Remarks") when
       that field has no positive evidence of its own — a required field the file
       clearly contains beats an optional label the reader merely recognised.

    Returns the field names that were inferred rather than read from a heading.
    """
    low, high = bounds if bounds is not None else (0, 0)
    width = 0
    for index in range(start, min(len(rows), end)):
        width = max(width, len(rows[index]))
    if bounds is not None:
        width = min(width, high)
    if width <= low:
        return []

    cache: dict[int, list[Any]] = {}

    def values(column: int) -> list[Any]:
        if column not in cache:
            cache[column] = _data_values(rows, start, end, column)
        return cache[column]

    holders = {column: field for field, column in columns.items()}
    inferred: list[str] = []

    # 1. a required heading contradicted by its own column is not a mapping
    for field_name in REQUIRED_FIELDS:
        column = columns.get(field_name)
        if column is None:
            continue
        sample = values(column)
        if len(sample) < 2 or _fit_score(field_name, sample) >= 0:
            continue
        del columns[field_name]
        quality.pop(field_name, None)
        holders.pop(column, None)

    # 2. fill what is still missing, strongest evidence first
    for field_name in REQUIRED_FIELDS:
        if field_name in columns:
            continue
        evidence = _EVIDENCE[field_name]
        best: tuple[float, int] | None = None
        for column in range(low, width):
            sample = values(column)
            # Two rows are enough to read a column when the values agree; the
            # evidence functions reject constants, so a spacing cannot sneak in.
            if len(sample) < MIN_SAMPLE:
                continue
            holder = holders.get(column)
            if holder in REQUIRED_FIELDS:
                continue
            if holder is not None:
                # An optional heading keeps its column when its own values agree
                # with it; a bare label with nothing behind it does not.
                if quality.get(holder) == "exact" and _fit_score(holder, sample) > 0:
                    continue
            score = evidence(sample)
            if score < INFER_THRESHOLD[field_name]:
                continue
            if best is None or score > best[0]:
                best = (score, column)
        if best is None:
            continue
        _score, column = best
        taken_from = holders.pop(column, None)
        if taken_from is not None:
            columns.pop(taken_from, None)
            quality.pop(taken_from, None)
        columns[field_name] = column
        quality[field_name] = "inferred"
        holders[column] = field_name
        inferred.append(field_name)

    return inferred


# What counts as sure. A heading that names the field and values that agree is
# "high" whatever else is true; an *inferred* reading has to earn it from the
# values, and a column that would also pass as another field is never high.
CONFIDENCE_HIGH = 2.0
CONFIDENCE_MEDIUM = 1.5
CONTEST_MARGIN = 0.25


def _samples(values: Sequence[Any], limit: int = 3) -> list[str]:
    """A few of the cells, for the question the operator has to answer."""
    found: list[str] = []
    for value in values:
        text = _clean(value)[:24]
        if text and text not in found:
            found.append(text)
        if len(found) >= limit:
            break
    return found


def judge_columns(
    rows: Sequence[Sequence[Any]],
    start: int,
    end: int,
    columns: dict[str, int],
    quality: dict[str, str],
) -> dict[str, dict[str, Any]]:
    """How sure is each reading, and what else could the column have been?

    A schedule column of ``12, 16, 20`` is a diameter, a spacing or a count, and
    the values alone cannot say which. So every required field is judged three
    ways: the values' own evidence, the **rival fields** those values would also
    satisfy, and the **alternative columns** that would serve the same field.
    Anything less than high confidence becomes a question, never a decision.
    """
    width = 0
    for index in range(start, min(len(rows), end)):
        width = max(width, len(rows[index]))
    claimed = set(columns.values())
    judged: dict[str, dict[str, Any]] = {}

    for field_name in REQUIRED_FIELDS:
        column = columns.get(field_name)
        if column is None:
            continue
        values = _data_values(rows, start, end, column)
        evidence = _EVIDENCE[field_name](values)
        match = quality.get(field_name, "assumed")
        # The heading named the column, even when it named it with qualifiers in
        # front ("Required Qty", "Rebar Dia.") or misspelt it ("Quanity"): the
        # sheet stated the field. A fuzzy heading is only allowed to state it after
        # the near-tie guard in `_match_columns` found no rival reading, and its
        # values still have to agree below.
        stated = match in ("exact", "prefix", "contains", "fuzzy")

        if stated:
            # The sheet named the column; the values only have to not contradict it
            # — *its own* values, inside this table. Reading on past the block finds
            # the next table's text and calls a perfectly good column uncertain.
            agreed = _fit_score(field_name, values or _column_values(rows, start, column)) > 0
            confidence = "high" if agreed else "medium"
        elif evidence >= CONFIDENCE_HIGH:
            confidence = "high"
        elif evidence >= CONFIDENCE_MEDIUM:
            confidence = "medium"
        else:
            confidence = "low"

        rivals: list[str] = []
        alternatives: list[dict[str, Any]] = []
        contested = False
        if not stated:
            for other in REQUIRED_FIELDS:
                if other == field_name:
                    continue
                if _EVIDENCE[other](values) >= INFER_THRESHOLD[other]:
                    rivals.append(other)
            for other_column in range(width):
                if other_column == column:
                    continue
                sample = _data_values(rows, start, end, other_column)
                if len(sample) < MIN_SAMPLE:
                    continue
                score = _EVIDENCE[field_name](sample)
                if score < INFER_THRESHOLD[field_name]:
                    continue
                alternatives.append(
                    {
                        "column": other_column,
                        "evidence": score,
                        "samples": _samples(sample),
                        "claimed": other_column in claimed,
                    }
                )
            alternatives.sort(key=lambda entry: entry["evidence"], reverse=True)
            contested = any(
                entry["evidence"] >= evidence - CONTEST_MARGIN and not entry["claimed"]
                for entry in alternatives
            )
            if rivals or contested:
                confidence = "low"  # never high, never medium: ask

        judged[field_name] = {
            "column": column,
            "evidence": evidence,
            "confidence": confidence,
            "match": match,
            "rivals": rivals,
            "alternatives": alternatives[:3],
            "contested": contested,
            "samples": _samples(values),
        }
    return judged


def _header_variants(
    rows: Sequence[Sequence[Any]], index: int
) -> list[tuple[list[int], list[str], list[str], bool]]:
    """Headings that start on ``index``.

    Three readings of a heading block, because merged cells lose their text:

    * the row on its own;
    * row + sub-heading glued together ("Cutting" + "Length (mm)");
    * the sub-heading where it exists, the row above where it does not — this is
      what a merged "Bar | Cutting" band over "Mark | Dia | Length" really means,
      because forward-filling "Cutting" into the next column invents a heading
      nobody wrote.

    The last element says whether the cells are *glued* from two rows. In a glued
    heading the words in front belong to a band that spans columns ("FOOTINGS"
    over "Bar Mark"), so only a heading that *starts* with the field's name counts;
    letting "footings bar mark" match as a bar mark would read a group title as a
    column name.
    """
    cells = _cell_text(rows[index])
    labels = [_clean(c) for c in rows[index]]
    variants: list[tuple[list[int], list[str], list[str], bool]] = []
    if any(cells) and _mostly_text(rows[index]):
        variants.append(([index], cells, labels, False))

    if index + 1 < len(rows):
        second = rows[index + 1]
        parent_ok = _mostly_text(rows[index]) and all(
            len(_clean(c)) <= 40 for c in rows[index] if _clean(c)
        )
        child_ok = (
            _mostly_text(second)
            and not _looks_like_bar_row(second)
            and any(_clean(c) for c in second)
            and all(len(_clean(c)) <= 40 for c in second if _clean(c))
        )
        # A row with one text cell ("FOOTING F2") is a section title, not the
        # top half of a merged heading: it names the members below, so it is
        # picked up as the table's group label instead.
        if parent_ok and child_ok and _single_text(rows[index]) == '' and not _is_footer(rows[index]):
            # "SUB TOTAL 28" above "Mark | Dia" is arithmetic under a table, not
            # the top half of a heading: merging it would invent a column headed
            # "28" and report the next table as starting on the totals row.
            parents = _forward_fill(cells)
            children = _cell_text(second)
            child_labels = [_clean(c) for c in second]
            width = max(len(parents), len(children))

            combined: list[str] = []
            child_first: list[str] = []
            child_first_labels: list[str] = []
            for column in range(width):
                parent = parents[column] if column < len(parents) else ""
                child = children[column] if column < len(children) else ""
                combined.append(f"{parent} {child}".strip())
                child_first.append(child or parent)
                label = (child_labels[column] if column < len(child_labels) else "") or (
                    labels[column] if column < len(labels) else ""
                )
                child_first_labels.append(label)

            variants.append(([index, index + 1], combined, labels + child_labels, True))
            variants.append(([index, index + 1], child_first, child_first_labels, False))
    return variants


def _spans(cells: Sequence[str]) -> list[tuple[int, int]]:
    """Column windows of ``cells``: the whole row, or one per side-by-side table."""
    starts = _segment_starts(cells)
    if len(starts) < 2:
        return [(0, len(cells))]
    return [
        (low, starts[number + 1] if number + 1 < len(starts) else len(cells))
        for number, low in enumerate(starts)
    ]


def _proposal_at(
    rows: Sequence[Sequence[Any]], index: int
) -> HeaderProposal | None:
    """Build the best header proposal starting at exactly row ``index``."""
    # Do this before considering a two-row glued heading: otherwise a data row
    # can become the parent of the next data row and invent a header from its
    # values (``5165mm`` and ``142 pcs`` in particular).
    if _looks_like_bar_row(rows[index]):
        return None
    best: HeaderProposal | None = None
    for header_rows, cells, labels, glued in _header_variants(rows, index):
        start = header_rows[-1] + 1
        lookahead = _lookahead_end(rows, start)
        # Two schedules side by side share a heading row; each block is scored on
        # its own columns, never as one wide table that mixes them.
        for low, high in _spans(cells):
            window = cells[low:high]
            columns, quality = _match_columns(window, glued=glued)
            if not columns:
                continue
            columns = {name: column + low for name, column in columns.items()}
            # The heading is only half the evidence: "Item | Mark | Cutting
            # Length | Remarks" is a real table whose diameter and quantity are
            # in the values.
            inferred = infer_columns(rows, start, lookahead, columns, quality, bounds=(low, high))
            hits = len(columns)
            if hits < MIN_HEADER_HITS:
                continue

            required_hits = sum(
                1
                for name in REQUIRED_FIELDS
                if columns.get(name) is not None and quality.get(name) != "inferred"
            )
            # Values may complete a heading, and where the sheet labels nothing at
            # all they may carry it — but only into a question, never into a
            # silent import: a row with no required heading is never high
            # confidence, so the operator confirms the reading first.
            if required_hits < 1 and not (inferred and hits >= MIN_HEADER_HITS):
                continue
            score = required_hits * 2.0 + hits
            fit: dict[str, float] = {}
            for field_name, column in columns.items():
                column_fit = _fit_score(field_name, _column_values(rows, start, column))
                fit[field_name] = column_fit
                score += column_fit

            reasons = [f"{required_hits}/3 required columns, {hits} recognised"]
            if required_hits < 1:
                reasons.append("no heading names a required column: read from the values")
            if inferred:
                reasons.append(
                    "read from the values: " + ", ".join(FIELD_LABELS[name] for name in inferred)
                )
            contradicted = [
                FIELD_LABELS[name] for name, column_fit in fit.items() if column_fit < 0
            ]
            if contradicted:
                reasons.append("values do not look like " + ", ".join(contradicted))

            judged = judge_columns(rows, start, lookahead, columns, quality)
            candidate = HeaderProposal(
                row_index=index,
                columns=columns,
                headers=labels,
                score=score,
                reasons=reasons,
                header_rows=list(header_rows),
                quality=quality,
                fit=fit,
                confidence={
                    name: str(entry["confidence"]) for name, entry in judged.items()
                },
                evidence=judged,
            )
            if best is None or candidate.score > best.score:
                best = candidate
    return best


def detect_header(rows: Sequence[Sequence[Any]], scan: int = 40) -> HeaderProposal | None:
    """Score the first ``scan`` rows and return the best header row."""
    best: HeaderProposal | None = None
    for index in range(min(scan, len(rows))):
        candidate = _proposal_at(rows, index)
        if candidate is None:
            continue
        if best is None or candidate.score > best.score:
            best = candidate
    return best


def footer_label(row: Sequence[Any]) -> str:
    """``"SUB TOTAL"`` when the row is a subtotal/summary line, else ``""``.

    The label is not always in the first column — "Total:" often sits under the
    description — so the first few non-empty cells are all considered.
    """
    checked = 0
    for cell in row:
        text = _clean(cell)
        if not text:
            continue
        if FOOTER_PATTERN.match(text) and _is_label(text):
            return text[:60]
        checked += 1
        if checked >= 3:
            break
    return ""


_CLAUSE_WORDS = frozenset(
    """are is was were be been being must shall should will would may might can could
    do does did not if when then than there this that these those included include
    includes contained contains excluded exclude applies apply unless except""".split()
)


def _is_label(text: str) -> bool:
    """``SUB TOTAL 76`` and ``GRAND TOTAL (ALL FOOTINGS)`` are labels; a sentence
    that merely starts with the word "Subtotal" is prose, and prose is not
    arithmetic.

    "Subtotal and grand-total lines are included." is 46 characters and six
    words, so a length test alone lets it through — and then the sheet's own note
    is listed as a subtotal, which is a small lie with a long life. A label ends
    with a number, a unit or a bracket; a clause has a verb in it and usually a
    full stop.
    """
    words = text.split()
    if len(words) > 6 or len(text) > 48:
        return False
    bare = {word.strip(".,:;()[]'\"/").lower() for word in words}
    if bare & _CLAUSE_WORDS:
        return False
    return not (len(words) >= 4 and text.rstrip().endswith("."))


def _is_footer(row: Sequence[Any]) -> bool:
    return footer_label(row) != ""


PROSE_MIN_WORDS = 4
PROSE_MIN_CHARS = 15


def _prose(value: Any) -> str:
    """The sentence a cell carries when it is commentary, not a measurement.

    ``1) Lengths are not all in the same unit.`` is four words or more of words; a
    diameter, a cutting length and a count never are. The threshold is on words
    rather than characters because a heading ("CUTTING LENGTH (MM)") is allowed to
    be long, and a measurement is never a sentence.
    """
    text = _clean(value)
    if len(text) < PROSE_MIN_CHARS or len(text.split()) < PROSE_MIN_WORDS:
        return ""
    if re.search(r"\d", text) and _looks_numeric(text.split()[-1]):
        return ""  # "SUB TOTAL 76" is arithmetic, not a sentence
    if not re.search(r"[A-Za-z\u00c0-\u024f]", text):
        return ""
    return text


def _note_row(row: Sequence[Any], columns: dict[str, int]) -> str:
    """The sentence in a row that is commentary printed inside a table.

    A legend line sits in the same columns a bar uses — the words under ``Bar dia``
    are still in the diameter column — so it has to be recognised by what is in the
    cells. A row with no number in it anywhere, and at least one sentence, is a
    note: not a bar with three empty fields, and not something to ask the operator
    to fix.
    """
    if any(_looks_numeric(cell) for cell in row):
        return ""
    sentence = ""
    for cell in row:
        sentence = sentence or _prose(cell)
    return sentence


BLANK_GAP = 3  # consecutive empty rows end a table
MAX_TABLES = 6


def _blank(row: Sequence[Any]) -> bool:
    return not any(_clean(cell) for cell in row)


def _single_text(row: Sequence[Any]) -> str:
    """``["FOOTING F2", None, None]`` → "FOOTING F2", anything else → ""."""
    filled = [_clean(cell) for cell in row if _clean(cell)]
    if len(filled) != 1:
        return ""
    only = filled[0]
    if _looks_numeric(only) or len(only) > 60:
        return ""
    return only


def _heading_below(rows: Sequence[Sequence[Any]], start: int, limit: int = 4) -> bool:
    """Is a row of headings just below ``start``?

    A block title is followed by its own headings; a caption is followed by more
    rows of the table it sits in.
    """
    for index in range(start, min(len(rows), start + limit)):
        row = rows[index]
        if _blank(row):
            continue
        if not _mostly_text(row):
            return False
        proposal = _proposal_at(rows, index)
        return proposal is not None and len(proposal.columns) >= 2
    return False


def table_bounds(rows: Sequence[Sequence[Any]], proposal: HeaderProposal) -> tuple[int, int]:
    """Data rows that belong to ``proposal``: first index, last index (inclusive).

    A subtotal row does not end the scan on its own — a worksheet often carries
    a second table below one — it is skipped, and only a run of empty rows or the
    end of the sheet ends the table.
    """
    start = proposal.row_index + proposal.span
    last = start - 1
    blanks = 0
    for index in range(start, len(rows)):
        row = rows[index]
        if _blank(row):
            blanks += 1
            if blanks >= BLANK_GAP:
                break
            continue
        blanks = 0
        if _is_footer(row):
            continue
        if _single_text(row):
            # "FOOTING F2" above the next block's headings starts a new table; a
            # caption between the rows is a note, and the table continues below.
            if _heading_below(rows, index + 1):
                break
            continue
        if not _carries_bar(row, proposal.columns):
            # A trailing heading, note, or grand-total block is not data for the
            # table above it.  In particular, a repeated heading followed only
            # by a grand total must not become an empty table of its own.
            continue
        if _mostly_text(row) and index > start:
            later = _proposal_at(rows, index)
            if later is not None and len(later.columns) >= 2:
                break  # the next table's heading
        last = index
    return start, last


def _segment_starts(cells: Sequence[str]) -> list[int]:
    """Where a second schedule begins on the same heading row.

    Two tables side by side write "Dia | Length | Qty | Dia | Length | Qty" into
    one row. The repeat of a required heading is the only reliable signal, so a
    start is placed just after the previous block's last required heading.
    """
    seen: set[str] = set()
    last_required = -1
    starts = [0]
    for column, cell in enumerate(cells):
        if not cell:
            continue
        mapping, _quality = _match_columns([_normalise_header(cell)])
        if not mapping:
            continue
        (field_name,) = mapping
        if field_name not in REQUIRED_FIELDS:
            continue
        if field_name in seen and last_required >= 0:
            starts.append(last_required + 1)
            seen = set()
        seen.add(field_name)
        last_required = column
    return starts


def split_segments(
    rows: Sequence[Sequence[Any]], proposal: HeaderProposal
) -> list[HeaderProposal]:
    """One heading row, several tables: give each its own columns.

    A wide sheet holds two schedules next to each other. Read as one table, the
    left headings win and the right block is either merged in or lost, so each
    block gets its own mapping — and a row that says nothing for a block is not
    that block's row.
    """
    spans = _spans(proposal.headers)
    if len(spans) < 2:
        return [proposal]

    first = proposal.first_data_row or proposal.row_index + proposal.span
    last = (proposal.last_data_row or len(rows) - 1) + 1
    segments: list[HeaderProposal] = []
    for low, high in spans:
        cells = [_normalise_header(cell) for cell in proposal.headers[low:high]]
        columns, quality = _match_columns(cells)
        columns = {name: column + low for name, column in columns.items()}
        infer_columns(rows, first, last, columns, quality, bounds=(low, high))
        if sum(1 for name in REQUIRED_FIELDS if name in columns) < 2:
            return [proposal]  # not two complete tables after all
        judged = judge_columns(rows, first, last, columns, quality)
        segments.append(
            HeaderProposal(
                row_index=proposal.row_index,
                columns=columns,
                headers=list(proposal.headers),
                score=proposal.score,
                reasons=list(proposal.reasons),
                header_rows=list(proposal.header_rows),
                quality=quality,
                fit=dict(proposal.fit),
                first_data_row=proposal.first_data_row,
                last_data_row=proposal.last_data_row,
                group_label=proposal.group_label,
                segment=(len(segments) + 1, len(spans)),
                confidence={name: str(entry["confidence"]) for name, entry in judged.items()},
                evidence=judged,
            )
        )
    return segments


def _names_required(proposal: HeaderProposal) -> bool:
    """Did the sheet *name* a diameter, a length or a count on this row?"""
    return any(
        proposal.columns.get(name) is not None
        and proposal.quality.get(name, "assumed") != "inferred"
        for name in REQUIRED_FIELDS
    )


def detect_tables(rows: Sequence[Sequence[Any]], scan: int = 400) -> list[HeaderProposal]:
    """Every table in one worksheet, top to bottom.

    A real workbook mixes a title block, two schedules and a notes block on one
    sheet. Reading only the first heading loses half the steel, so the scan
    resumes after each table instead of stopping at the first footer.
    """
    tables: list[HeaderProposal] = []
    pointer = 0
    limit = min(len(rows), scan)
    while pointer < limit and len(tables) < MAX_TABLES:
        found: HeaderProposal | None = None
        for index in range(pointer, limit):
            row = rows[index]
            if _blank(row) or not _mostly_text(row):
                continue
            proposal = _proposal_at(rows, index)
            if proposal is None:
                continue
            first, last = table_bounds(rows, proposal)
            if last < first:
                continue  # a heading with no data below it is not a table
            proposal.first_data_row = first
            proposal.last_data_row = last
            # "FOOTING F2" printed above the columns is the member for every
            # row below it; it is optional data, so it is only ever a fallback.
            for above in (index - 1, index - 2):
                if above < 0:
                    continue
                label = _single_text(rows[above])
                if label:
                    proposal.group_label = label
                    break
            if found is None:
                found = proposal
                # A row that names a required column is the heading; rows that
                # only fit the values below them are not, and must not steal the
                # table from the heading printed a line or two further down.
                if _names_required(proposal):
                    break
                continue
            if index > found.row_index + WEAK_WINDOW:
                break
            if proposal.score > found.score:
                found = proposal
                if _names_required(proposal):
                    break
        if found is None:
            break
        tables.extend(split_segments(rows, found))
        pointer = found.last_data_row + 1
        while pointer < len(rows) and (_blank(rows[pointer]) or _is_footer(rows[pointer])):
            pointer += 1
    return tables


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
    sheet_index: int = 0
    sheet_name: str = ""

    def label(self) -> str:
        """The sheet's own words for this line, for a report or a question."""
        bits = [self.member_ref, self.bar_mark]
        numbers = []
        if self.diameter_mm:
            numbers.append(f"Ø{self.diameter_mm}")
        if self.length_mm:
            numbers.append(f"{self.length_mm} mm")
        if self.quantity:
            numbers.append(f"× {self.quantity}")
        text = " ".join(bit for bit in bits if bit)
        if numbers:
            text = (text + " " if text else "") + " ".join(numbers)
        return text.strip()

    def as_dict(self) -> dict[str, Any]:
        return {
            "sheet_index": self.sheet_index,
            "sheet_name": self.sheet_name,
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
        "source": "reader",
        "field": field_name,
        "code": code,
        "value": None if value is None else str(value)[:80],
    }


def _table_column_values(
    rows: Sequence[Sequence[Any]], table: HeaderProposal, column: int
) -> list[Any]:
    first = table.row_index + table.span
    last = table.last_data_row if table.last_data_row else len(rows) - 1
    values = []
    for index in range(first, min(len(rows), last + 1)):
        row = rows[index]
        if _blank(row) or _is_footer(row):
            continue
        if column < len(row) and _clean(row[column]):
            values.append(row[column])
    return values


def borrow_headings(
    rows: Sequence[Sequence[Any]], tables: Sequence[HeaderProposal]
) -> list[dict[str, Any]]:
    """A repeated header that dropped a heading, repaired from the block above.

    Schedules often repeat their column headings before each block, and the repeat
    is sometimes short: ``Bar mark | Bar dia | Length`` over rows that still carry
    a count in the fourth column. The heading is not invented — it is in the same
    worksheet, in the same column, one block up — but the values below must still
    agree with it, and the repair is announced rather than silently applied.
    """
    evidence_for = {
        "diameter_mm": _diameter_evidence,
        "length_mm": _length_evidence,
        "quantity": _quantity_evidence,
    }
    borrowed: list[dict[str, Any]] = []
    for position, table in enumerate(tables):
        for name in REQUIRED_FIELDS:
            column = table.columns.get(name)
            if column is not None and column < len(table.headers) and _clean(table.headers[column]):
                continue  # this block has a heading of its own
            for above in reversed(tables[:position]):
                candidate = above.columns.get(name)
                if candidate is None:
                    continue
                if column is not None and candidate != column:
                    continue  # read from a different column: not the same heading
                if candidate >= len(above.headers) or not _clean(above.headers[candidate]):
                    continue
                values = _table_column_values(rows, table, candidate)
                if evidence_for[name](values) < 1.3:
                    continue
                # The two blocks must be the same schedule in the same columns,
                # otherwise the heading belongs to something else.
                aligned = sum(
                    1
                    for other, other_column in above.columns.items()
                    if other_column < len(table.headers)
                    and other != name
                    and _clean(table.headers[other_column])
                    and _fold(table.headers[other_column]) == _fold(above.headers[other_column])
                )
                if aligned < 2:
                    continue
                headers = list(table.headers)
                while len(headers) <= candidate:
                    headers.append("")
                headers[candidate] = above.headers[candidate]
                table.headers = headers
                table.columns[name] = candidate
                table.quality[name] = "assumed"
                table.confidence[name] = "high"
                table.evidence[name] = {
                    "column": candidate,
                    "evidence": round(evidence_for[name](values), 2),
                    "confidence": "high",
                    "match": "assumed",
                    "samples": [_clean(value)[:24] for value in values[:4]],
                    "rivals": [],
                    "alternatives": [],
                    "contested": False,
                    "borrowed_from_row": above.row_index + 1,
                }
                borrowed.append(
                    {
                        "sheet_index": None,
                        "field": name,
                        "column": candidate,
                        "header": headers[candidate],
                        "header_row": table.row_index + 1,
                        "from_row": above.row_index + 1,
                        "samples": table.evidence[name]["samples"],
                    }
                )
                break
    return borrowed


def resolve_columns(proposal: HeaderProposal, override: dict[str, int] | None = None) -> dict[str, int]:
    """Detected columns with any user-supplied override applied on top.

    An override is a human decision, so it is recorded as ``confirmed``: the
    preview can then say "you confirmed this", and the reader stops asking.
    """
    columns = dict(proposal.columns)
    if override:
        for name, column in override.items():
            if name in FIELD_ALIASES and column >= 0:
                columns[name] = column
                proposal.quality[name] = "confirmed"
                proposal.confidence[name] = "high"
    return columns


def parse_rows(
    rows: Sequence[Sequence[Any]],
    proposal: HeaderProposal,
    *,
    default_grade: str = "",
    length_unit: str = "mm",
    mapping_override: dict[str, int] | None = None,
    sheet: dict[str, Any] | None = None,
) -> list[ParsedRow]:
    """Turn the data rows below one heading into typed rows with per-cell problems.
    """
    columns = resolve_columns(proposal, mapping_override)

    # A header that states its unit beats the inferred/CLI one: the engineer
    # already wrote "(m)" next to the column.
    effective_unit = length_unit
    length_column = columns.get("length_mm")
    if length_column is not None and length_column < len(proposal.headers):
        effective_unit = unit_from_header(proposal.headers[length_column]) or length_unit

    first = proposal.row_index + proposal.span
    last = proposal.last_data_row if proposal.last_data_row else len(rows) - 1
    parsed: list[ParsedRow] = []

    for index in range(first, min(len(rows), last + 1)):
        row = rows[index]
        source_row = index + 1  # 1-based, as the sheet shows
        if _blank(row):
            continue
        if _is_footer(row):
            continue
        if _note_row(row, columns):
            continue  # a legend line printed inside the table, not a bar
        if not _carries_bar(row, columns):
            continue  # a title or a caption inside the table's span, not a bar

        def cell(field_name: str) -> Any:
            column = columns.get(field_name)
            if column is None or column >= len(row):
                return None
            return row[column]

        diameter, dia_problem = to_diameter(cell("diameter_mm"))
        length, length_problem = to_int_mm(cell("length_mm"), unit_hint=effective_unit)
        quantity, qty_problem = to_quantity(cell("quantity"))
        spacing_column = columns.get("spacing_mm")
        spacing_label = (
            proposal.headers[spacing_column]
            if spacing_column is not None and spacing_column < len(proposal.headers)
            else ""
        )
        spacing, _ = to_int_mm(
            cell("spacing_mm"), unit_hint=unit_from_header(spacing_label) or "mm"
        )

        problems: list[dict[str, Any]] = []
        for field_name, problem in (
            ("diameter_mm", dia_problem),
            ("length_mm", length_problem),
            ("quantity", qty_problem),
        ):
            if problem:
                entry = _problem(source_row, field_name, problem, cell(field_name))
                entry["sheet_index"] = int((sheet or {}).get("index", 0))
                entry["sheet_name"] = str((sheet or {}).get("name", ""))
                problems.append(entry)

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
                member_ref=(_clean(cell("member_ref")) or proposal.group_label)[:120],
                diameter_mm=diameter,
                length_mm=length,
                quantity=quantity,
                grade=grade[:32],
                spacing_mm=spacing,
                notes=_clean(cell("notes"))[:255],
                raw=raw,
                problems=problems,
                sheet_index=int((sheet or {}).get("index", 0)),
                sheet_name=str((sheet or {}).get("name", "")),
            )
        )

    return parsed


def _carries_bar(row: Sequence[Any], columns: dict[str, int]) -> bool:
    """Does this row say anything about a bar at all?

    A caption, a spacer or a note sitting inside a table's span is not a bar and
    must not become an "empty row" the operator has to look at.
    """
    for field_name in REQUIRED_FIELDS:
        column = columns.get(field_name)
        if column is not None and column < len(row) and _clean(row[column]):
            return True
    return False


# "76 pcs", "104", "185.8 m", "284.3 kg" — a subtotal is a number with whatever
# the sheet writes after it, and the unit is what tells us which sum to compare.
_SUMMARY_NUMBER = re.compile(
    r"^(-?\d+(?:[.,]\d+)?)\s*(pcs|pc|nos|no|nº|pieces|piece|bars|bar|mm|cm|m|kg|t)?\.?$",
    re.IGNORECASE,
)


def _trailing_number(row: Sequence[Any]) -> float | None:
    """The last number a summary row states — the sheet's own subtotal.

    Counts are usually written with their unit in the same cell ("76 pcs"), so a
    bare-number test would read every one of them as "no subtotal here" — and then
    the strongest check the sheet offers would never run.
    """
    for value in reversed(row):
        if isinstance(value, bool):
            continue
        if isinstance(value, (int, float)):
            return float(value)
        text = _clean(value).strip()
        if not text:
            continue
        match = _SUMMARY_NUMBER.match(text.replace(",", "") if text.count(",") and "." not in text else text)
        if match:
            return float(match.group(1).replace(",", "."))
    return None


# --------------------------------------------------------------------------- #
# Public entry points
# --------------------------------------------------------------------------- #
# A cutting plan this application wrote is not a schedule, and reading it as one
# is never what the operator meant: the files sit in the same download folder and
# have the same extension. Recognising our own output costs one comparison.
PLAN_SHEETS = {"summary", "cutting plan", "offcuts"}
PLAN_TELLTALES = ("bars to buy", "steel utilisation", "plan id", "stock bar length (mm)")


def _looks_like_our_own_plan(sheets: Sequence[tuple[str, Sequence[Sequence[Any]]]]) -> bool:
    names = {name.strip().lower() for name, _rows in sheets}
    if len(PLAN_SHEETS & names) >= 2:
        return True
    for _name, rows in sheets[:2]:
        for row in rows[:25]:
            for cell in row:
                text = _clean(cell).lower()
                if "axumatic rebarcut" in text and "cutting plan" in text:
                    return True
        joined = " ".join(_clean(cell).lower() for row in rows[:25] for cell in row)
        if sum(1 for telltale in PLAN_TELLTALES if telltale in joined) >= 2:
            return True
    return False


class BbsError(Exception):
    """A refusal the UI can act on: a code, a sentence, and what was found."""

    def __init__(self, code: str, message: str, detail: dict[str, Any] | None = None) -> None:
        super().__init__(message)
        self.code = code
        self.message = message
        self.detail: dict[str, Any] = detail or {}

    def with_detail(self, detail: dict[str, Any]) -> BbsError:
        self.detail = detail
        return self


def read_sheets(path: str, *, row_limit: int = MAX_ROWS) -> list[tuple[str, list[list[Any]]]]:
    """Every sheet in the file, in workbook order, capped by ``row_limit``.

    Reading all of them once means the caller can pick a sheet *after* looking at
    the data (auto-selection) instead of guessing sheet 0 and paying for a second
    pass when the guess was wrong.
    """
    ext = os.path.splitext(path)[1].lower()

    if ext in WORKBOOK_EXTENSIONS:
        try:
            import openpyxl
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
            sheets: list[tuple[str, list[list[Any]]]] = []
            for name in names:
                rows: list[list[Any]] = []
                for index, row in enumerate(workbook[name].iter_rows(values_only=True)):
                    if index >= row_limit:
                        break
                    rows.append(list(row[:MAX_COLUMNS]))
                sheets.append((name, rows))
            return sheets
        finally:
            workbook.close()

    name, rows = read_grid(path, 0)
    return [(name, rows)]


def sheet_tables(rows: Sequence[Sequence[Any]], scan: int = 400) -> list[HeaderProposal]:
    return detect_tables(rows, scan=scan)


def sheet_score(tables: Sequence[HeaderProposal]) -> float:
    """How much of a schedule a worksheet holds: columns first, then volume."""
    if not tables:
        return 0.0
    score = 0.0
    for table in tables:
        rows = max(0, table.last_data_row - table.first_data_row + 1)
        score += table.score + min(rows, 50) * 0.2
    return round(score, 3)


def pick_sheet(sheets: Sequence[tuple[str, list[list[Any]]]]) -> int:
    """Index of the worksheet most likely to be *the* schedule."""
    best_index = 0
    best_score = -1.0
    for index, (_name, rows) in enumerate(sheets):
        score = sheet_score(sheet_tables(rows))
        if score > best_score:
            best_index, best_score = index, score
    return best_index


# --------------------------------------------------------------------------- #
# Units
# --------------------------------------------------------------------------- #
UNIT_READINGS = ("mm", "cm", "m")


def _magnitude_readings(raw: str | float) -> dict[str, int]:
    readings: dict[str, int] = {}
    for unit in UNIT_READINGS:
        value, _ = to_int_mm(raw, unit_hint=unit)
        readings[unit] = value or 0
    return readings


def infer_length_unit(
    rows: Sequence[Sequence[Any]],
    proposal: HeaderProposal,
    columns: dict[str, int],
    fallback: str = "mm",
    *,
    answered: bool = False,
) -> dict[str, Any]:
    """Which unit the cutting-length column is in — column by column, value by value.

    Order of evidence:
      1. ``(m)`` / ``[cm]`` in the heading — the engineer already said it.
      2. unit suffixes on the cells themselves (``2.45 m``, ``120 cm``), which
         may differ from row to row; those cells are converted individually and
         the bare ones fall back to millimetres.
      3. the size of the bare numbers: 2.45 is metres, 2450 is millimetres, and
         anything under 1000 could honestly be either — so it is reported as
         ambiguous instead of quietly picked.
    """
    column = columns.get("length_mm")
    unit: dict[str, Any] = {
        "unit": fallback,
        "length": fallback,  # the flat key older callers read
        "source": "answer" if answered else "default",
        "ambiguous": False,
        "candidates": [],
        "samples": [],
        "mixed": False,
        "header": "",
    }
    if column is None:
        return unit

    header_label = proposal.headers[column] if column < len(proposal.headers) else ""
    unit["header"] = header_label
    header_unit = unit_from_header(header_label)
    if answered:
        unit.update(unit=fallback, length=fallback, source="answer")
        return unit
    if header_unit:
        unit.update(unit=header_unit, length=header_unit, source="header")
        return unit

    first = proposal.row_index + proposal.span
    last = proposal.last_data_row if proposal.last_data_row else len(rows) - 1
    values: list[Any] = []
    for row in rows[first : min(len(rows), last + 1)][:300]:
        if _blank(row) or _is_footer(row):
            continue
        values.append(row[column] if column < len(row) else None)

    filled = 0
    suffixed = 0
    numbers: list[tuple[float, str]] = []
    for value in values:
        text = _clean(value)
        if text == "":
            continue
        filled += 1
        if isinstance(value, str) and UNIT_IN_TEXT.search(text):
            suffixed += 1
            continue
        magnitude, problem = to_int_mm(value, unit_hint="mm")
        if magnitude is not None and problem is None:
            numbers.append((float(magnitude), text))

    if suffixed and suffixed * 2 >= max(1, filled):
        # Every cell spoke for itself; nothing to decide, but bare cells among
        # them still need the millimetre default.
        unit.update(unit="mm", length="mm", source="cell", mixed=suffixed < filled, ambiguous=False)
        return unit

    if not numbers:
        return unit

    numbers.sort(key=lambda pair: pair[0])
    magnitudes = [number for number, _raw in numbers]
    median = magnitudes[len(magnitudes) // 2]
    fractional = any(not value.is_integer() for value in magnitudes)
    if median < 12 and (fractional or median < 8):
        chosen, ambiguous = "m", True  # 2.45 / 3.2 without a unit
    elif median < 1000:
        chosen, ambiguous = "mm", True  # a 235 mm stirrup or a 235 cm bar
    elif median <= 12_000:
        chosen, ambiguous = "mm", False
    else:
        chosen, ambiguous = "mm", True

    unit.update(unit=chosen, length=chosen, source="magnitude", ambiguous=ambiguous)
    if ambiguous:
        picks = [numbers[0], numbers[-1]] if len(numbers) > 1 else numbers
        seen: set[str] = set()
        for _magnitude, raw in picks:
            if raw in seen:
                continue
            seen.add(raw)
            unit["samples"].append({"raw": raw, "readings": _magnitude_readings(raw)})
        unit["candidates"] = ["m", "mm"] if chosen == "m" else ["mm", "cm"]
    return unit


# --------------------------------------------------------------------------- #
# Duplicates
# --------------------------------------------------------------------------- #
def find_duplicates(rows: Sequence[ParsedRow]) -> dict[str, Any]:
    """Lines the worksheet repeats verbatim — reported, never removed.

    A repeated line is often a genuine second pour, sometimes a copy-paste
    accident; only the engineer can tell, so the preview points at the pair and
    keeps both rows. The comparison uses every cell in the row, so a difference
    in a column the reader ignores still counts as "not a duplicate". It stays
    inside one worksheet: the same bar on two sheets is a different question
    (``_cross_sheet_repeats``), answered by ``dedupe``.
    """
    groups: dict[tuple[Any, ...], list[ParsedRow]] = {}
    for row in rows:
        if row.problems:
            continue
        # Two lines are duplicates only when *every* cell matches, not just the
        # fields we mapped. Four rows that differ in one unread column (a layer,
        # a mat, a remark) are four real lines, and calling them repeats would
        # teach the operator to ignore the warning.
        key = (
            row.sheet_index,
            row.diameter_mm,
            row.length_mm,
            row.quantity,
            tuple(sorted((header, value.strip().lower()) for header, value in row.raw.items())),
        )
        groups.setdefault(key, []).append(row)

    duplicates = [group for group in groups.values() if len(group) > 1]
    return {
        "groups": len(duplicates),
        "rows": sum(len(group) for group in duplicates),
        "pieces": sum(row.quantity or 0 for group in duplicates for row in group[1:]),
        "details": [
            {
                "source_rows": [row.source_row for row in group],
                "diameter_mm": group[0].diameter_mm,
                "length_mm": group[0].length_mm,
                "quantity": group[0].quantity,
                "member_ref": group[0].member_ref,
                "bar_mark": group[0].bar_mark,
            }
            for group in duplicates[:10]
        ],
    }


def inspect_file(path: str) -> dict[str, Any]:
    """Describe every sheet: its tables, the heading we would use, and the best pick."""
    limit = 400 if os.path.splitext(path)[1].lower() in WORKBOOK_EXTENSIONS else MAX_ROWS
    sheets: list[dict[str, Any]] = []
    for index, (name, rows) in enumerate(read_sheets(path, row_limit=limit)):
        tables = sheet_tables(rows)
        proposed = max(tables, key=lambda table: table.score) if tables else None
        sheets.append(_describe_sheet(index, name, rows, proposed, tables))

    best = 0
    best_score = -1.0
    for sheet in sheets:
        if sheet["score"] > best_score:
            best, best_score = sheet["index"], sheet["score"]
    for sheet in sheets:
        sheet["best"] = sheet["index"] == best

    return {
        "ok": True,
        "sheets": sheets,
        "best_sheet": best,
        "format": os.path.splitext(path)[1].lstrip(".").lower(),
    }


def _describe_sheet(
    index: int,
    name: str,
    rows: Sequence[Sequence[Any]],
    proposal: HeaderProposal | None,
    tables: Sequence[HeaderProposal] = (),
) -> dict[str, Any]:
    sample: list[list[str]] = []
    if proposal is not None:
        for row in rows[proposal.first_data_row : proposal.first_data_row + 3]:
            sample.append([_clean(c)[:40] for c in row[:MAX_COLUMNS]])
    return {
        "index": index,
        "name": name,
        "detected_rows": len(rows),
        "header": proposal.as_dict() if proposal else None,
        "tables": [
            {
                "header_row": table.row_index,
                "header_rows": table.header_rows or [table.row_index],
                "rows": max(0, table.last_data_row - table.first_data_row + 1),
                "score": round(table.score, 3),
            }
            for table in tables
        ],
        "score": sheet_score(tables),
        "sample_rows": sample,
    }


def _column_detail(
    entries: dict[str, tuple[int, HeaderProposal]], units: dict[str, Any]
) -> dict[str, Any]:
    """One reading per field across every table the sheet offered.

    The preview describes the import, not one table in it: where the first table
    reads its diameter from the values and the second has a real "Dia" heading,
    the chips say "inferred" for the first and the tables list shows which is
    which.
    """
    detail: dict[str, Any] = {}
    for name in (*REQUIRED_FIELDS, *OPTIONAL_FIELDS):
        found = entries.get(name)
        if found is None:
            continue
        column, table = found
        header = table.headers[column] if column < len(table.headers) else ""
        entry: dict[str, Any] = {
            "column": column,
            "header": header,
            "match": table.quality.get(name, "assumed"),
            "confidence": table.confidence.get(name, "high"),
            "table_row": table.row_index + 1,
        }
        if table.segment is not None:
            entry["segment"] = list(table.segment)
        if name in ("length_mm", "spacing_mm"):
            entry["unit"] = units.get("unit", "mm")
        detail[name] = entry
    return detail


def parse_file(
    path: str,
    sheet_index: int | None = None,
    *,
    default_grade: str = "",
    length_unit: str = "mm",
    unit_answered: bool = False,
    mapping_override: dict[str, int] | None = None,
    dedupe: str = "ask",
    scan: int = 400,
    incomplete_answer: str | None = None,
) -> dict[str, Any]:
    """Read a workbook into typed rows — every table on every schedule sheet.

    ``sheet_index=None`` means "read the worksheets that hold a schedule": a
    workbook often splits its bars over several sheets, and one of them is usually
    a cover, a notes page or a summary. ``unit_answered`` says the
    millimetre/centimetre/metre question was answered by a human, which stops the
    same question being asked again. ``dedupe`` says what to do when the same bar
    appears on two worksheets: ``ask`` (the default — the plan waits for the
    answer), ``drop`` (keep the first copy) or ``keep`` (import every copy).
    ``incomplete_answer`` is the operator saying, in so many words, that a block
    the reader could not read may be left out of the plan (``include_rest``).
    Without that answer the block is a question, not a warning: a plan built over
    part of a schedule must never look like a plan over all of it.
    """
    if dedupe not in ("ask", "drop", "keep"):
        raise BbsError("bad_dedupe", "dedupe must be ask, drop or keep")


    if incomplete_answer not in (None, "include_rest"):
        raise BbsError("bad_incomplete", "incomplete must be include_rest")

    sheets = read_sheets(path, row_limit=MAX_ROWS)
    # Our own output arrives in the same folder as the schedules it was made
    # from. Saying "this is a cutting plan, upload the schedule" is the message
    # the operator needs; a list of six columns that could not be found is not.
    if _looks_like_our_own_plan(sheets):
        raise BbsError(
            "not_a_schedule",
            "This is a cutting plan, not a bar bending schedule.",
            {"sheets": [name for name, _rows in sheets]},
        )
    if sheet_index is not None and (sheet_index < 0 or sheet_index >= len(sheets)):
        raise BbsError(
            "no_such_sheet",
            f"sheet {sheet_index} does not exist (workbook has {len(sheets)})",
        )

    sources: list[dict[str, Any]] = []
    for index, (sheet_name, sheet_rows) in enumerate(sheets):
        if sheet_index is not None and index != sheet_index:
            continue
        tables = sheet_tables(sheet_rows, scan=scan)
        if not tables:
            continue
        sources.append(
            {"index": index, "name": sheet_name, "rows": sheet_rows, "tables": tables}
        )
    if not sources:
        raise BbsError(
            "no_header",
            "no row looks like a schedule header (need at least two of: diameter, "
            "cutting length, quantity)",
        )

    # The sheet with the most schedule is "the" sheet for the unit decision and for
    # the header the preview leads with; the others are read alongside it.
    primary_source = max(sources, key=lambda source: sheet_score(source["tables"]))
    selected = int(primary_source["index"])
    auto_selected = sheet_index is None

    # Every table is judged on its own headings: one worksheet may hold a complete
    # schedule and a half-written block, and the complete ones decide what can be
    # imported. An incomplete block is reported, not guessed at.
    resolved: dict[int, dict[str, int]] = {}
    readable: list[HeaderProposal] = []
    incomplete: list[dict[str, Any]] = []
    table_sheet: dict[int, dict[str, Any]] = {}
    # A repeated header that dropped a heading is repaired from the block above
    # before anything is judged: the heading is in the same worksheet, in the same
    # column, and the values below it still have to agree with it.
    borrowed: list[dict[str, Any]] = []
    for source in sources:
        for entry in borrow_headings(source["rows"], source["tables"]):
            entry["sheet_index"] = source["index"]
            entry["sheet_name"] = source["name"]
            borrowed.append(entry)
    for source in sources:
        sheet_read = 0
        for table in source["tables"]:
            table_columns = resolve_columns(table, mapping_override)
            resolved[id(table)] = table_columns
            table_sheet[id(table)] = source
            table_missing = [name for name in REQUIRED_FIELDS if name not in table_columns]
            if table_missing:
                incomplete.append(
                    {
                        "sheet_index": source["index"],
                        "sheet_name": source["name"],
                        "header_row": table.row_index + 1,
                        "missing": table_missing,
                        "has": [name for name in REQUIRED_FIELDS if name in table_columns],
                        "inferred": _inferred_fields(table),
                        "segment": list(table.segment) if table.segment else None,
                    }
                )
                continue
            readable.append(table)
            sheet_read += 1
        source["tables_read"] = sheet_read

    primary: HeaderProposal | None = None
    columns: dict[str, int] = {}
    missing: list[str] = []
    if readable:
        # The leading header belongs to the sheet selected for the workbook
        # preview.  Another sheet may have a higher-scoring isolated table, but
        # its column labels must not be displayed as labels for this sheet.
        primary = max(
            readable,
            key=lambda table: (
                table_sheet[id(table)]["index"] == selected,
                table.score,
            ),
        )
        primary_source = table_sheet[id(primary)]
        selected = int(primary_source["index"])
        columns = resolved[id(primary)]
        # One chip per field, and the chip never hides a guess: when one table
        # reads a field from its values and another has a real heading, the weaker
        # reading is the one a human should be told about.
        merged: dict[str, tuple[int, HeaderProposal]] = {}
        rank = {
            "inferred": 0,
            "assumed": 1,
            "fuzzy": 2,
            "contains": 3,
            "prefix": 4,
            "confirmed": 5,
            "exact": 6,
        }
        for table in [primary] + [other for other in readable if other is not primary]:
            for field_name, column in resolved[id(table)].items():
                held = merged.get(field_name)
                if held is None:
                    merged[field_name] = (column, table)
                    continue
                quality = table.quality.get(field_name, "assumed")
                held_quality = held[1].quality.get(field_name, "assumed")
                if rank.get(quality, 1) < rank.get(held_quality, 1):
                    merged[field_name] = (column, table)
    else:
        merged = {}
        primary = max(
            sources, key=lambda source: sheet_score(source["tables"])
        )["tables"][0]
        columns = resolved[id(primary)]
        missing = [name for name in REQUIRED_FIELDS if name not in columns]

    units = infer_length_unit(
        primary_source["rows"],
        primary,
        columns or resolved[id(primary)],
        length_unit,
        answered=unit_answered,
    )
    # Units are a property of a table, not of the workbook.  In particular an
    # Annex sheet may use metres while the register uses millimetres; reusing the
    # primary table's unit for every sheet turns an ordinary 10070 mm value into
    # a meaningless 10,070,000 mm value.
    table_units: dict[int, dict[str, Any]] = {}
    for table in readable:
        source = table_sheet[id(table)]
        table_units[id(table)] = infer_length_unit(
            source["rows"],
            table,
            resolved[id(table)],
            length_unit,
            answered=unit_answered,
        )
    if missing:
        found = {
            field_name: {
                "column": column,
                "header": primary.headers[column] if column < len(primary.headers) else "",
            }
            for field_name, column in columns.items()
        }
        raise BbsError(
            "missing_columns",
            "could not find these columns: " + ", ".join(missing) + "; map them by hand",
            # extra context, attached by main() so the UI can offer the exact
            # columns it did recognise instead of a dead end
        ).with_detail({"missing": missing, "found": found, "header": primary.as_dict()})

    units = table_units.get(id(primary)) or infer_length_unit(
        primary_source["rows"],
        primary,
        columns or resolved[id(primary)],
        length_unit,
        answered=unit_answered,
    )
    parsed: list[ParsedRow] = []
    skipped: list[dict[str, Any]] = []
    for source in sources:
        source_rows = source["rows"]
        source_readable = [table for table in readable if table_sheet[id(table)] is source]
        if not source_readable:
            continue
        for table in source_readable:
            parsed.extend(
                parse_rows(
                    source_rows,
                    table,
                    default_grade=default_grade,
                    length_unit=table_units[id(table)]["unit"],
                    mapping_override=mapping_override,
                    sheet=source,
                )
            )
        for table in source_readable:
            skipped.extend(
                _note_rows(source_rows, table, resolved[id(table)], sheet=source)
            )
        skipped.extend(_gap_notes(source_rows, source_readable, sheet=source))
        skipped.extend(
            _summary_rows(
                source_rows,
                min(table.row_index for table in source_readable),
                sheet=source,
            )
        )
        # One line per spreadsheet row: a note that also matched a footer label is
        # arithmetic, and arithmetic is what the summary list is for.
        seen_rows: set[tuple[int, int]] = set()
        unique: list[dict[str, Any]] = []
        for entry in skipped:
            # Source row numbers are only unique within one worksheet.  Without
            # the sheet index, row 84 on the Annex can hide a different note on
            # another sheet (or vice versa).
            key = (int(entry.get("sheet_index", 0)), int(entry["source_row"]))
            if key in seen_rows:
                continue
            seen_rows.add(key)
            unique.append(entry)
        skipped = unique
        skipped.sort(key=lambda entry: (int(entry.get("sheet_index", 0)), int(entry["source_row"])))

    parsed.sort(key=lambda row: (row.sheet_index, row.source_row))
    repeats = _cross_sheet_repeats(parsed)
    if repeats and dedupe == "drop":
        dropped: list[ParsedRow] = []
        for group in repeats:
            group.sort(key=lambda row: (row.sheet_index, row.source_row))
            dropped.extend(group[1:])
        dropped_ids = {id(row) for row in dropped}
        parsed = [row for row in parsed if id(row) not in dropped_ids]
        for row in dropped:
            skipped.append(
                {
                    "sheet_index": row.sheet_index,
                    "sheet": row.sheet_name,
                    "source_row": row.source_row,
                    "label": "repeat of an earlier row",
                    "text": row.label(),
                    "value": float(row.quantity or 0),
                    "reason": "repeat",
                }
            )
        skipped.sort(key=lambda entry: (entry.get("sheet_index", 0), entry["source_row"]))

    # The sheet's own arithmetic, taken as a checksum on the import.
    summary_rows = [entry for entry in skipped if entry.get("reason") == "summary"]
    total_tables = [
        {
            "sheet_index": int(table_sheet[id(table)]["index"]),
            "header_row": table.row_index + 1,
            "first_data_row": table.first_data_row + 1,
            "last_data_row": table.last_data_row + 1,
        }
        for table in readable
    ]
    totals = reconcile_totals(parsed, summary_rows, tables=total_tables)
    if repeats:
        totals = {
            **totals,
            "agree": None,
            "checked": 0,
            "mismatches": [],
            "figures": [],
            "note": (
                "the same bars were read from more than one worksheet, so the "
                "sheet's own totals cannot be used as a checksum"
            ),
        }

    duplicates = find_duplicates(parsed)
    questions = _column_questions(
        readable, set(mapping_override or {}), merged
    )
    sheet_repeats = _repeat_payload(repeats) if repeats and dedupe == "ask" else None
    kept_repeats = _repeat_payload(repeats) if repeats and dedupe == "keep" else None
    attention = _attention(
        units,
        duplicates,
        parsed,
        readable,
        sheet_count=len(sources),
        skipped=skipped,
        incomplete=incomplete,
        questions=questions,
        sheet_repeats=sheet_repeats,
        kept_repeats=kept_repeats,
        totals=totals,
        borrowed=borrowed,
        incomplete_answer=incomplete_answer,
    )

    return {
        "ok": True,
        "sheet": {
            "index": selected,
            "name": primary_source["name"],
            "auto_selected": auto_selected,
            "sheets_scanned": len(sheets),
            "sheets": [
                {
                    "index": source["index"],
                    "name": source["name"],
                    "tables": len(source["tables"]),
                    "tables_read": int(source.get("tables_read", 0)),
                    "rows": sum(
                        1 for row in parsed if row.sheet_index == source["index"]
                    ),
                    "selected": source["index"] == selected,
                }
                for source in sources
            ],
        },
        "header": primary.as_dict(),
        "tables": [
            {
                "sheet_index": int(table_sheet[id(table)]["index"]),
                "sheet_name": str(table_sheet[id(table)]["name"]),
                "header_row": table.row_index,
                "header_rows": table.header_rows or [table.row_index],
                "first_data_row": table.first_data_row + 1,
                "last_data_row": table.last_data_row + 1,
                "rows": max(0, table.last_data_row - table.first_data_row + 1),
                "columns": _table_columns(table),
                "inferred": _inferred_fields(table),
                "confidence": table.confidence,
                "segment": list(table.segment) if table.segment else None,
            }
            for table in readable
        ],
        "tables_incomplete": incomplete,
        "skipped": skipped,
        "columns": _column_detail(merged, units),
        # What a human has already decided, so the next request (and the plan) can
        # carry the same answers instead of asking again.
        "answers": {
            "mapping": dict(sorted((mapping_override or {}).items())),
            "dedupe": None if dedupe == "ask" else dedupe,
            "length_unit": units["unit"] if unit_answered else None,
            "incomplete": incomplete_answer,
        },
        "units": units,
        "rows": [row.as_dict() for row in parsed],
        "duplicates": duplicates,
        "attention": attention,
        "totals": totals,
        "stats": {
            # What the sheet says it adds up to, and whether the rows this import
            # read agree with it. `None` means nothing could be checked — not that
            # something is wrong.
            "totals_agree": totals.get("agree"),
            "totals_checked": int(totals.get("checked") or 0),
            "rows": len(parsed),
            "tables": len(readable),
            # Blocks that were found and could not be read. Anything above zero
            # means the plan covers part of the workbook, and says so.
            "blocks_unread": len(incomplete),
            "sheets": len(sources),
            "skipped": len(skipped),
            "clean": sum(1 for row in parsed if not row.problems),
            # Missing required values keep their row out of the plan, always: only
            # a clean row is importable.
            "with_problems": sum(1 for row in parsed if row.problems),
            "excluded_rows": sum(1 for row in parsed if row.problems),
            # A question is something a person has to answer before the plan is
            # built; a warning is something a person has to see (rows kept out, a
            # block they agreed to leave out). Notes ("2 summary rows skipped") are
            # neither.
            "questions": sum(1 for entry in attention if entry.get("question")),
            "warnings": sum(1 for entry in attention if entry.get("severity") == "warn"),
            # Pieces that can be cut if every believable row is kept; flagged
            # pieces are the ones the operator still has to look at.
            "pieces": sum(row.quantity or 0 for row in parsed if not row.problems),
            "pieces_flagged": sum(row.quantity or 0 for row in parsed if row.problems),
            "total_length_mm": sum(
                (row.length_mm or 0) * (row.quantity or 0) for row in parsed if not row.problems
            ),
        },
    }


def _cross_sheet_repeats(rows: Sequence[ParsedRow]) -> list[list[ParsedRow]]:
    """The same bar, read from two different worksheets.

    A workbook often carries a summary sheet beside the schedules it summarises;
    importing both doubles the steel, and dropping one silently is a decision only
    the engineer can make. A repeat is only claimed when the member, the mark and
    the numbers all agree — a different member is a different bar, however alike.
    """
    groups: dict[tuple[Any, ...], list[ParsedRow]] = {}
    for row in rows:
        if row.problems or not row.sheet_name:
            continue
        key = (
            row.member_ref.strip().lower(),
            row.bar_mark.strip().lower(),
            row.diameter_mm,
            row.length_mm,
            row.quantity,
            row.grade.strip().lower(),
        )
        groups.setdefault(key, []).append(row)
    return [
        group
        for group in groups.values()
        if len({row.sheet_name for row in group}) > 1
    ]


# The sheet's own arithmetic is only a checksum if it is compared like for like:
# a subtotal rounded to a metre ("185.8 m") is not an error in a column of
# millimetres.
TOTAL_TOLERANCE = 0.005
TOTAL_TOLERANCE_ABS = 0.51


def _diameter_in_text(text: str) -> int | None:
    """The bar size a subtotal line names — "SUB TOTAL Ø12", "TOTAL 16 mm"."""
    for match in re.finditer(r"(?:ø|φ|dia\.?|bar)\s*(\d{1,3})", text, re.IGNORECASE):
        size = int(match.group(1))
        if 6 <= size <= 40:
            return size
    return None


def reconcile_totals(
    rows: Sequence[ParsedRow],
    summaries: Sequence[dict[str, Any]],
    tables: Sequence[dict[str, Any]] | None = None,
) -> dict[str, Any]:
    """Check each printed total against the rows in its own scope.

    A subtotal belongs to the block above it; a grand total belongs to its
    worksheet.  Comparing either with the whole workbook creates warnings for a
    perfectly good import when a workbook contains several sheets or blocks.
    ``tables`` is optional for compatibility with callers that only have parsed
    rows and summary entries; the parser supplies the table boundaries so block
    scopes are precise.

    A figure only counts as evidence when it agrees with a sum that could be it
    — pieces, metres or millimetres — or when it is plainly a count.  A weight,
    an area or a price remains unchecked rather than becoming a false warning.
    """
    pieces = sum(row.quantity or 0 for row in rows if not row.problems)
    length_mm = sum((row.length_mm or 0) * (row.quantity or 0) for row in rows if not row.problems)

    table_scopes: list[dict[str, Any]] = []
    for table in tables or []:
        table_scopes.append(
            {
                "sheet_index": int(table.get("sheet_index", 0)),
                "header_row": int(table.get("header_row", 0)),
                "first_data_row": int(table.get("first_data_row", 0)),
                "last_data_row": int(table.get("last_data_row", 0)),
            }
        )

    def is_grand(summary: dict[str, Any]) -> bool:
        label = str(summary.get("label") or "")
        return bool(re.search(r"\bgrand\s+total\b", label, re.IGNORECASE))

    def is_grouped_diameter_summary(
        summary: dict[str, Any], sheet_index: int, source_row: int, diameter: int | None
    ) -> bool:
        """Are consecutive diameter subtotals a sheet-level summary group?

        Some schedules print Ø12 and Ø16 subtotals on adjacent lines after all
        of their tables.  A table header between two subtotal rows, on the other
        hand, means they belong to different blocks.  Only the former case needs
        the wider sheet scope.
        """
        if diameter is None or is_grand(summary):
            return False
        for other in summaries:
            if other is summary or is_grand(other):
                continue
            other_row = int(other.get("source_row", 0))
            other_sheet = int(other.get("sheet_index", 0))
            if other_sheet != sheet_index or other_row <= source_row:
                continue
            other_text = str(other.get("text") or other.get("label") or "")
            other_diameter = _diameter_in_text(other_text)
            if other_diameter == diameter:
                continue
            # A repeated heading between the two lines makes them independent
            # block subtotals, not a sheet-level diameter summary.
            between_headers = [
                table for table in table_scopes
                if table["sheet_index"] == sheet_index
                and source_row < table["header_row"] < other_row
            ]
            if not between_headers:
                return True
        return False

    figures: list[dict[str, Any]] = []
    mismatches: list[dict[str, Any]] = []
    for summary in summaries:
        value = summary.get("value")
        if value is None:
            continue
        sheet_index = int(summary.get("sheet_index", 0))
        source_row = int(summary.get("source_row", 0))
        text = str(summary.get("text") or summary.get("label") or "")
        label = str(summary.get("label") or "")
        diameter = _diameter_in_text(text)
        sheet_rows = [row for row in rows if row.sheet_index == sheet_index]
        scoped_rows = sheet_rows
        scope = "sheet"
        table_header_row: int | None = None

        if not is_grand(summary):
            candidates = [
                table for table in table_scopes
                if table["sheet_index"] == sheet_index and table["header_row"] < source_row
            ]
            if candidates:
                current = max(candidates, key=lambda table: table["header_row"])
                sheet_tables = [
                    table for table in table_scopes if table["sheet_index"] == sheet_index
                ]
                grouped = is_grouped_diameter_summary(
                    summary, sheet_index, source_row, diameter
                )
                plain_total = bool(re.search(r"\btotal\b", label, re.IGNORECASE)) and not bool(
                    re.search(r"\bsub[\s\-–./]*total\b", label, re.IGNORECASE)
                )
                is_last_table = current["header_row"] == max(
                    table["header_row"] for table in sheet_tables
                )
                if plain_total and is_last_table and source_row > current["last_data_row"]:
                    # A plain TOTAL after the last table is the worksheet total;
                    # SUB TOTAL remains a block subtotal.
                    scoped_rows = sheet_rows
                    scope = "sheet"
                elif grouped and len(sheet_tables) > 1:
                    # Adjacent diameter totals after all tables are a summary of
                    # the whole sheet, not a subtotal for just the last table.
                    scoped_rows = sheet_rows
                    scope = "sheet"
                else:
                    # Do not include rows below a subtotal when a table happens
                    # to continue after it.  The summary row itself is excluded.
                    scoped_rows = [
                        row for row in sheet_rows
                        if current["first_data_row"] <= row.source_row < source_row
                    ]
                    scope = "block"
                    table_header_row = current["header_row"]

        valid_rows = [row for row in scoped_rows if not row.problems]
        scoped_pieces = sum(row.quantity or 0 for row in valid_rows)
        scoped_pieces_all = sum(row.quantity or 0 for row in scoped_rows)
        scoped_length_mm = sum(
            (row.length_mm or 0) * (row.quantity or 0) for row in valid_rows
        )
        per_diameter: dict[int, int] = {}
        for row in valid_rows:
            if not row.diameter_mm:
                continue
            per_diameter[row.diameter_mm] = (
                per_diameter.get(row.diameter_mm, 0) + (row.quantity or 0)
            )

        if diameter is not None and diameter not in per_diameter:
            # Keep the old timid behaviour for an unrelated diameter line.  A
            # diameter subtotal in the scoped rows is still checked normally.
            continue
        expected_pieces = (
            per_diameter.get(diameter, 0) if diameter is not None else scoped_pieces
        )
        if diameter is not None:
            expected_mm = sum(
                (row.length_mm or 0) * (row.quantity or 0)
                for row in valid_rows
                if row.diameter_mm == diameter
            )
        else:
            expected_mm = scoped_length_mm

        readings: list[tuple[str, float, float]] = [
            ("pieces", float(expected_pieces), float(expected_pieces)),
            ("metres", float(expected_mm) / 1000.0, float(expected_mm) / 1000.0),
            ("millimetres", float(expected_mm), float(expected_mm)),
        ]
        agreed: str | None = None
        for name, _shown, target in readings:
            if target <= 0:
                continue
            if abs(value - target) <= max(TOTAL_TOLERANCE_ABS, target * TOTAL_TOLERANCE):
                agreed = name
                break

        if agreed == "metres":
            read_value = float(expected_mm) / 1000.0
        elif agreed == "millimetres":
            read_value = float(expected_mm)
        else:
            read_value = float(expected_pieces)
        figure: dict[str, Any] = {
            "sheet_index": sheet_index,
            "sheet": str(summary.get("sheet", "")),
            "source_row": source_row,
            "label": label[:60],
            "value": value,
            "diameter_mm": diameter,
            "state": "agree" if agreed else "unchecked",
            "unit": agreed or "",
            "read": read_value,
            "expected_pieces": expected_pieces,
            "expected_length_mm": expected_mm,
            "scope": scope,
            "table_header_row": table_header_row,
        }
        if agreed is None:
            looks_like_a_count = (
                float(value).is_integer()
                and 0 < value <= max(5 * max(scoped_pieces_all, 1), 1)
            )
            if looks_like_a_count and expected_pieces > 0:
                figure["state"] = "disagree"
                figure["read"] = float(expected_pieces)
                mismatches.append(figure)
        figures.append(figure)

    checked = sum(1 for figure in figures if figure["state"] != "unchecked")
    return {
        "pieces": pieces,
        "length_mm": length_mm,
        "checked": checked,
        "agree": (not mismatches) if checked else None,
        "figures": figures,
        "mismatches": mismatches,
    }


def _repeat_payload(repeats: Sequence[Sequence[ParsedRow]]) -> dict[str, Any]:
    details = []
    for group in repeats:
        ordered = sorted(group, key=lambda row: (row.sheet_index, row.source_row))
        details.append(
            {
                "member_ref": ordered[0].member_ref,
                "bar_mark": ordered[0].bar_mark,
                "diameter_mm": ordered[0].diameter_mm,
                "length_mm": ordered[0].length_mm,
                "quantity": ordered[0].quantity,
                "sheets": [row.sheet_name for row in ordered],
                "source_rows": [row.source_row for row in ordered],
            }
        )
    return {
        "rows": len(details),
        "pieces": sum(row.quantity or 0 for group in repeats for row in group[1:]),
        "sheets": sorted({row.sheet_name for group in repeats for row in group}),
        "details": details[:10],
    }


def _note_entry(
    index: int,
    row: Sequence[Any],
    sentence: str,
    sheet: dict[str, Any] | None,
) -> dict[str, Any]:
    """One line of the sheet's own commentary, as the preview lists it."""
    return {
        "sheet_index": int((sheet or {}).get("index", 0)),
        "sheet": str((sheet or {}).get("name", "")),
        "source_row": index + 1,
        "reason": "note",
        "label": sentence[:60],
        "text": " ".join(str(value) for value in row if _clean(value))[:120],
        "value": None,
    }


def _note_rows(
    rows: Sequence[Sequence[Any]],
    table: HeaderProposal,
    columns: dict[str, int],
    sheet: dict[str, Any] | None = None,
) -> list[dict[str, Any]]:
    """Legend lines printed inside a table's span, named instead of misread.

    A workbook often explains itself in the middle of the schedule — "1) Lengths
    are not all in the same unit." Those lines must not become bars with three
    empty fields, and they must not vanish either: the operator is told which
    lines were left out and why.
    """
    found: list[dict[str, Any]] = []
    first = table.row_index + table.span
    last = table.last_data_row if table.last_data_row else len(rows) - 1
    for index in range(first, min(len(rows), last + 1)):
        row = rows[index]
        if _blank(row) or _is_footer(row):
            continue
        sentence = _note_row(row, columns)
        if sentence:
            found.append(_note_entry(index, row, sentence, sheet))
    return found


def _gap_notes(
    rows: Sequence[Sequence[Any]],
    tables: Sequence[HeaderProposal],
    sheet: dict[str, Any] | None = None,
) -> list[dict[str, Any]]:
    """Commentary that sits *between* tables: a legend printed under a block.

    ``_note_rows`` reads the lines inside a table's own span. A legend printed one
    blank row below the last bar is outside every table, so it needs its own pass —
    otherwise the same file reports "4 note lines skipped" in one layout and says
    nothing at all in another, which is exactly the kind of silence this reader is
    not allowed.
    """
    if not tables:
        return []
    covered: set[int] = set()
    first = min(table.row_index for table in tables)
    for table in tables:
        last = table.last_data_row if table.last_data_row is not None else table.row_index
        covered.update(range(table.row_index, last + 1))
    found: list[dict[str, Any]] = []
    for index in range(first, len(rows)):
        if index in covered:
            continue
        row = rows[index]
        if _blank(row) or _is_footer(row):
            continue
        sentence = _note_row(row, {})
        if sentence:
            found.append(_note_entry(index, row, sentence, sheet))
    return found


def _summary_rows(
    rows: Sequence[Sequence[Any]],
    start: int = 0,
    sheet: dict[str, Any] | None = None,
) -> list[dict[str, Any]]:
    """Subtotal rows anywhere in the sheet — arithmetic, not bars.

    The preview lists them as skipped so "SUB TOTAL 76" is accounted for instead
    of being reported as unreadable data.
    """
    found: list[dict[str, Any]] = []
    for index in range(max(0, start), len(rows)):
        row = rows[index]
        if _blank(row) or not _is_footer(row):
            continue
        found.append(
            {
                "sheet_index": int((sheet or {}).get("index", 0)),
                "sheet": str((sheet or {}).get("name", "")),
                "source_row": index + 1,
                "reason": "summary",
                "label": footer_label(row),
                "text": " ".join(str(value) for value in row if _clean(value))[:120],
                "value": _trailing_number(row),
            }
        )
    return found


# What a column is, said plainly, for the question the operator reads.
FIELD_NOUNS = {
    "diameter_mm": "bar diameter",
    "length_mm": "cutting length",
    "quantity": "number of bars",
    "bar_mark": "bar mark",
    "member_ref": "member name",
    "spacing_mm": "spacing",
}


def _column_options(
    info: dict[str, Any],
    chosen: Mapping[str, Any] | None,
) -> list[dict[str, Any]]:
    """The answers an operator can give to "which column holds this?"."""
    options: list[dict[str, Any]] = []
    seen: set[int] = set()
    if isinstance(chosen, dict) and isinstance(chosen.get("column"), int):
        column = int(chosen["column"])
        header = str(chosen.get("header", ""))
    else:
        # Contested, so nothing was merged for it — but the reader did read the
        # field from somewhere, and that reading is the first thing to offer.
        column = int(info["column"])
        header = str(info.get("header", ""))
    seen.add(column)
    options.append(
        {
            "column": column,
            "header": header,
            "samples": list(info.get("samples") or [])[:4],
            "evidence": round(float(info.get("evidence", 0.0) or 0.0), 2),
            "chosen": True,
        }
    )
    for entry in info.get("alternatives") or []:
        column = int(entry["column"])
        if column in seen:
            continue
        seen.add(column)
        options.append(
            {
                "column": column,
                "header": (
                    info["headers"][column] if column < len(info.get("headers") or []) else ""
                ),
                "samples": list(entry.get("samples") or [])[:4],
                "evidence": round(float(entry.get("evidence") or 0.0), 2),
                "chosen": False,
            }
        )
    return options


def _column_questions(
    readable: Sequence[HeaderProposal],
    overridden: set[str],
    merged: dict[str, tuple[int, HeaderProposal]],
) -> list[dict[str, Any]]:
    """One question per required field the reader is not sure of.

    High confidence is silent. Everything else — an inferred column with modest
    evidence, a column that would pass as two different fields, two columns that
    would serve the same field — is asked, because a schedule column of
    ``12, 16, 20`` really can be a diameter, a spacing or a count, and the wrong
    answer multiplies every bar.
    """
    worst: dict[str, dict[str, Any]] = {}
    severity = {"high": 0, "medium": 1, "low": 2}
    for table in readable:
        for field_name, entry in table.evidence.items():
            if field_name in overridden:
                continue
            column = int(entry["column"])
            info = dict(entry)
            info["header"] = (
                table.headers[column] if column < len(table.headers) else ""
            )
            info["table_row"] = table.row_index + 1
            info["headers"] = list(table.headers)
            if table.segment is not None:
                info["segment"] = list(table.segment)
            held = worst.get(field_name)
            if held is None or severity[str(info["confidence"])] > severity[str(held["confidence"])]:
                worst[field_name] = info

    def heading_at(column: int) -> str:
        """A heading for this column from any table on the sheet.

        The block a question came from may be the one that lost its heading; the
        block above often still has it, and a person answering "which column?"
        needs the name, not "column B".
        """
        for table in readable:
            if column < len(table.headers) and _clean(table.headers[column]):
                return table.headers[column]
        return ""

    questions: list[dict[str, Any]] = []
    for field_name in REQUIRED_FIELDS:
        info = worst.get(field_name)
        if info is None or info["confidence"] == "high":
            continue
        conflict = bool(info.get("rivals")) or bool(info.get("contested"))
        if not info["header"]:
            info["header"] = heading_at(int(info["column"]))
        held = merged.get(field_name)
        alternatives = []
        for entry in info["alternatives"]:
            richer = dict(entry)
            column = int(entry["column"])
            richer["header"] = (
                info["headers"][column] if column < len(info["headers"]) else ""
            )
            alternatives.append(richer)
        questions.append(
            {
                "kind": "columns",
                "code": "column_conflict" if conflict else "column_uncertain",
                "severity": "action",
                "field": field_name,
                "confidence": info["confidence"],
                "match": info["match"],
                "column": info["column"],
                "header": info["header"] or heading_at(int(info["column"])),
                # Whether the heading itself says the field; the sentence the
                # operator reads depends on it.
                "heading_known": heading_names_field(
                    field_name, info["header"] or heading_at(int(info["column"]))
                ),
                "samples": info["samples"],
                # The question in words: the payload should be answerable by a
                # person reading the JSON, not only by the screen that renders it.
                "question": f"Which column holds the {FIELD_NOUNS[field_name]}?",
                # The columns that would also do, the chosen one first: a question
                # only a PHP screen can answer is a question the CLI cannot.
                "options": _column_options(info, merged.get(field_name)),
                "alternatives": alternatives,
                "rivals": info["rivals"],
                "table_row": info["table_row"],
                # What the reader would do if nobody answered: the plan waits.
                "suggested": info["column"],
                "candidates": sorted(
                    {int(info["column"])}
                    | {int(entry["column"]) for entry in info["alternatives"]}
                ),
                "tables": len(readable),
                "merged_column": held[0] if held else None,
            }
        )
    return questions


def heading_names_field(field_name: str, header: str) -> bool:
    """Does this heading say this field, in words the reader knows?

    "Dia (mm)" does; "Col 3" does not; "Bar dia" does. The answer changes the
    sentence the operator reads: a column read from its values under a heading the
    reader *did* recognise is a doubt about the values, and saying otherwise would
    be a false statement about the operator's own sheet.
    """
    cell = _normalise_header(header)
    if not cell:
        return False
    for alias in FIELD_ALIASES.get(field_name, ()):
        normalised = _normalise_header(alias)
        if not normalised:
            continue
        if (
            cell == normalised
            or cell.startswith(normalised + " ")
            or cell.startswith(normalised + "(")
            or cell.startswith(normalised + " (")
            or cell.startswith(normalised + "/")
        ):
            return True
    return False


def _inferred_fields(table: HeaderProposal) -> list[str]:
    """Fields this table read from its values rather than from a heading."""
    return [name for name, quality in table.quality.items() if quality == "inferred"]


def _table_columns(table: HeaderProposal) -> dict[str, dict[str, Any]]:
    detail: dict[str, dict[str, Any]] = {}
    for field_name, column in sorted(table.columns.items(), key=lambda item: item[1]):
        detail[field_name] = {
            "column": column,
            "header": table.headers[column] if column < len(table.headers) else "",
            "match": table.quality.get(field_name, "none"),
        }
    return detail


def _attention(
    units: dict[str, Any],
    duplicates: dict[str, Any],
    rows: Sequence[ParsedRow],
    tables: Sequence[HeaderProposal],
    sheet_count: int = 1,
    skipped: Sequence[dict[str, Any]] = (),
    incomplete: Sequence[dict[str, Any]] = (),
    questions: Sequence[dict[str, Any]] = (),
    sheet_repeats: dict[str, Any] | None = None,
    kept_repeats: dict[str, Any] | None = None,
    borrowed: Sequence[dict[str, Any]] = (),
    incomplete_answer: str | None = None,
    totals: dict[str, Any] | None = None,
) -> list[dict[str, Any]]:
    """Everything the preview has to ask about, in the order it matters."""
    attention: list[dict[str, Any]] = []
    if units.get("ambiguous"):
        attention.append(
            {
                "kind": "unit",
                "code": "length_unit_ambiguous",
                "severity": "action",
                "field": "length_mm",
                "unit": units["unit"],
                "candidates": units.get("candidates", []),
                "samples": units.get("samples", []),
                "header": units.get("header", ""),
            }
        )
    attention.extend(questions)
    if sheet_repeats:
        attention.append(
            {
                "kind": "sheets",
                "code": "duplicate_across_sheets",
                "severity": "action",
                "rows": sheet_repeats["rows"],
                "pieces": sheet_repeats["pieces"],
                "details": sheet_repeats["details"],
                "sheets": sheet_repeats["sheets"],
            }
        )
    if kept_repeats:
        attention.append(
            {
                "kind": "sheets",
                "code": "repeats_kept",
                "severity": "info",
                "rows": kept_repeats["rows"],
                "pieces": kept_repeats["pieces"],
                "details": kept_repeats["details"],
                "sheets": kept_repeats["sheets"],
            }
        )
    if duplicates["rows"]:
        attention.append(
            {
                "kind": "duplicate",
                "code": "duplicate_rows",
                "severity": "action",
                "rows": duplicates["rows"],
                "pieces": duplicates["pieces"],
                "details": duplicates["details"],
            }
        )
    flagged = sum(1 for row in rows if row.problems)
    if flagged:
        attention.append(
            {
                "kind": "rows",
                "code": "rows_need_attention",
                "severity": "action",
                "rows": flagged,
                "pieces": sum(row.quantity or 0 for row in rows if row.problems),
            }
        )
    if len(tables) > 1:
        attention.append(
            {
                "kind": "tables",
                "code": "several_tables",
                "severity": "info",
                "tables": len(tables),
                "sheets": sheet_count,
                # Rows actually read, not the span the tables cover: a table's span
                # includes its subtotals and its notes.
                "rows": len(rows),
            }
        )
    if incomplete:
        # A block that could not be read is a question, not a warning. The rest of
        # the schedule is plannable — but a plan that quietly leaves 76 pieces out
        # of a 104-piece workbook is worse than no plan, because it still says
        # "optimal". So the operator says, once, that the rest may be planned.
        answered = incomplete_answer == "include_rest"
        attention.append(
            {
                "kind": "tables",
                "code": "table_incomplete",
                "severity": "warn" if answered else "action",
                "tables": list(incomplete),
                "answerable": not answered,
                **(
                    {}
                    if answered
                    else {
                        "question": (
                            "Nothing can be planned from a block that could not be read. "
                            "Plan the rest of the schedule without it?"
                        ),
                        "options": [
                            {
                                "value": "include_rest",
                                "label": "Plan the rest of the schedule",
                                "sample": "",
                            }
                        ],
                    }
                ),
            }
        )
    if borrowed:
        attention.append(
            {
                "kind": "columns",
                "code": "columns_borrowed",
                "severity": "info",
                "fields": sorted({str(entry["field"]) for entry in borrowed}),
                "borrowed": list(borrowed)[:6],
                "rows": len(borrowed),
            }
        )
    summary_lines = [entry for entry in skipped if entry.get("reason") != "note"]
    note_lines = [entry for entry in skipped if entry.get("reason") == "note"]
    if summary_lines:
        attention.append(
            {
                "kind": "skipped",
                "code": "summary_rows_skipped",
                "severity": "info",
                "rows": len(summary_lines),
                "details": summary_lines,
            }
        )
    if note_lines:
        attention.append(
            {
                "kind": "skipped",
                "code": "note_rows_skipped",
                "severity": "info",
                "rows": len(note_lines),
                "details": note_lines,
            }
        )
    # A heading borrowed from the block above is not a reading of the values, and
    # it has its own note; saying both would be two stories about one column.
    if totals:
        mismatches = totals.get("mismatches") or []
        if mismatches:
            attention.append(
                {
                    "kind": "totals",
                    "code": "totals_disagree",
                    "severity": "warn",
                    "figures": mismatches,
                    "flagged_rows": flagged,
                    "unread_blocks": len(incomplete),
                }
            )
        elif totals.get("checked"):
            attention.append(
                {
                    "kind": "totals",
                    "code": "totals_agree",
                    "severity": "info",
                    "checked": int(totals.get("checked", 0)),
                    "figures": [figure for figure in totals.get("figures", []) if figure["state"] == "agree"],
                    "flagged_rows": flagged,
                    "unread_blocks": len(incomplete),
                }
            )

    borrowed_fields = {str(entry["field"]) for entry in borrowed}
    # A field with an open question is not decided either: "Columns read from the
    # values … the diameter came from X" beside "Check the diameter column" is
    # the preview contradicting its own question.
    asked = {str(question["field"]) for question in questions}
    guessed = sorted(
        {
            field_name
            for table in tables
            for field_name, quality in table.quality.items()
            if quality != "exact" and field_name not in borrowed_fields and field_name not in asked
        }
    )
    if guessed:
        attention.append(
            {
                "kind": "columns",
                "code": "columns_interpreted",
                "severity": "info",
                "fields": guessed,
                "inferred": sorted(
                    {
                        field_name
                        for table in tables
                        for field_name in _inferred_fields(table)
                    }
                ),
            }
        )
    return attention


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
        # Bytes, not text: PHP decodes the stream as UTF-8, and Windows gives a
        # piped stdout the console code page (cp1252), where "Ø" becomes a lone
        # 0xD8 and the JSON stops being UTF-8 at all.
        data = text.encode("utf-8", "replace")
        buffer = getattr(sys.stdout, "buffer", None)
        if buffer is not None:
            buffer.write(data)
            buffer.flush()
        else:  # pragma: no cover - a replaced stdout in a test
            sys.stdout.write(data.decode("utf-8"))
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
    parse_cmd.add_argument(
        "--sheet", type=int, default=None, help="sheet index; omit to pick the best sheet"
    )
    parse_cmd.add_argument("--map", dest="mapping", default=None, help="field=column,...")
    parse_cmd.add_argument("--grade", default="", help="grade applied where the sheet has none")
    parse_cmd.add_argument(
        "--length-unit",
        default=None,
        choices=("mm", "cm", "m"),
        help="answer the unit question for the cutting-length column",
    )
    parse_cmd.add_argument(
        "--dedupe",
        default="ask",
        choices=("ask", "drop", "keep"),
        help="same bar on two worksheets: ask (default), drop the repeat, or keep both",
    )
    parse_cmd.add_argument(
        "--incomplete",
        dest="incomplete",
        default=None,
        choices=("include_rest",),
        help="answer to a block that could not be read: plan the rest without it",
    )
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
            length_unit=args.length_unit or "mm",
            unit_answered=args.length_unit is not None,
            mapping_override=_parse_map(args.mapping),
            dedupe=args.dedupe,
            incomplete_answer=args.incomplete,
        )
        emit(payload, args.out)
        return 0
    except BbsError as error:
        emit(
            {
                "ok": False,
                "error": {
                    "code": error.code,
                    "message": error.message,
                    "detail": error.detail,
                },
            },
            args.out,
        )
        return 2
    except Exception as exc:  # pragma: no cover - unexpected
        emit(
            {"ok": False, "error": {"code": "internal", "message": str(exc)[:300], "detail": {}}},
            args.out,
        )
        return 2


if __name__ == "__main__":
    sys.exit(main())
