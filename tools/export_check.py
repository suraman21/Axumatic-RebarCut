#!/usr/bin/env python3
"""Open the exported workbook with a real spreadsheet library.

The PHP suite proves the XML *we* wrote is well-formed and internally consistent.
It cannot prove Excel or LibreOffice will open it. This script hands the file to
openpyxl — an independent implementation — and asserts the numbers a foreman
would look for.

    python tools/export_check.py                     # builds via tools/export.php
    python tools/export_check.php — not a thing; see below
    python tools/export_check.py --file plan.xlsx    # check an existing export

Exit code 0 = readable and correct, 1 = a check failed, 2 = openpyxl missing.

Generating the file needs PHP (`php tools/export.php --out plan.xlsx`). This
script will run that itself when `--file` is not given.
"""

from __future__ import annotations

import argparse
import subprocess
import sys
import tempfile
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent


def fail(message: str) -> None:
    print(f"FAIL  {message}")
    raise SystemExit(1)


def build(out: Path, stock: str) -> None:
    php = Path("php")
    try:
        result = subprocess.run(
            [str(php), str(ROOT / "tools" / "export.php"), "--out", str(out), "--stock", stock],
            capture_output=True,
            text=True,
            timeout=120,
        )
    except FileNotFoundError:
        print("PHP is not on PATH: pass --file with an export you already made.")
        raise SystemExit(2)
    if result.returncode != 0:
        print(result.stdout)
        print(result.stderr)
        fail("tools/export.php did not produce a workbook")
    print(result.stdout.strip())


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--file", type=Path, help="an .xlsx produced by the app")
    parser.add_argument("--stock", default="12m", choices=["6m", "12m"], help="fixture to build")
    options = parser.parse_args()

    try:
        from openpyxl import load_workbook
    except ImportError:
        print("openpyxl is not installed: python -m pip install openpyxl")
        return 2

    path = options.file
    temporary = None
    if path is None:
        temporary = tempfile.NamedTemporaryFile(suffix=".xlsx", delete=False)
        temporary.close()
        path = Path(temporary.name)
        build(path, options.stock)

    print(f"checking {path} ({path.stat().st_size} bytes)")

    if zipfile.ZipFile(path).testzip() is not None:
        fail("the file is not a readable zip archive")

    book = load_workbook(path)
    expected_sheets = ["Summary", "Cutting plan", "Offcuts"]
    if book.sheetnames != expected_sheets:
        fail(f"sheets are {book.sheetnames}, expected {expected_sheets}")

    summary = book["Summary"]
    facts = {}
    for row in summary.iter_rows(min_row=1, max_row=20, max_col=2, values_only=True):
        if row[0] and row[1] is not None:
            facts[str(row[0])] = row[1]

    for label in ("Schedule", "Bars to buy", "Pieces", "Steel utilisation", "Optimality"):
        if label not in facts:
            fail(f"the summary is missing '{label}'")

    plan = book["Cutting plan"]
    bars = 0
    strip_cells = 0
    for row in plan.iter_rows(min_row=1, max_row=plan.max_row, min_col=1, max_col=54):
        if isinstance(row[0].value, int) and isinstance(row[1].value, str) and " + " in row[1].value:
            bars += 1
            strip_cells += sum(1 for cell in row[6:54] if cell.fill and cell.fill.fgColor.rgb not in (None, "00000000"))

    if bars == 0:
        fail("no bar rows recognised in the cutting plan")
    if strip_cells < bars * 10:
        fail("the drawn bar strips are missing or empty")

    offcuts = book["Offcuts"]
    if "Offcuts and scrap" != str(offcuts["A1"].value):
        fail("the offcut sheet has lost its title")

    print(f"ok    {len(book.sheetnames)} sheets, {bars} stock bars drawn, {strip_cells} coloured strip cells")
    print(f"ok    summary: {facts.get('Answer', facts.get('Schedule'))}")
    print(f"ok    bars to buy: {facts.get('Bars to buy')} · utilisation {facts.get('Steel utilisation')}")

    if temporary is not None:
        Path(temporary.name).unlink(missing_ok=True)
    return 0


if __name__ == "__main__":
    sys.exit(main())
