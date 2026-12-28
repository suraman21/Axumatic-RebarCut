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

    # The Summary is a report, so the checks read it like one: banner, answer,
    # four KPI cards, then the fact block under them.
    summary = book["Summary"]
    if summary["A1"].value != "AXUMATIC REBARCUT":
        fail(f"the summary is missing its banner kicker (A1 = {summary['A1'].value!r})")
    if summary["A2"].value != "Cutting plan":
        fail(f"the summary title is {summary['A2'].value!r}, expected 'Cutting plan'")
    answer = str(summary["A4"].value or "")
    if "bars of" not in answer:
        fail(f"the answer line is missing or unreadable: {answer!r}")

    cards = {}
    for label_column, value_column in (("A", "A"), ("C", "C"), ("E", "E"), ("G", "G")):
        label = summary[f"{label_column}6"].value
        value = summary[f"{value_column}7"].value
        if not label or value is None:
            fail(f"the KPI card at {label_column}6 is empty")
        cards[str(label)] = value

    for label in ("Bars to buy", "Steel utilisation", "Reusable offcut", "Steel bought"):
        if label not in cards:
            fail(f"the summary is missing the '{label}' card")
    if not isinstance(cards["Bars to buy"], int) or cards["Bars to buy"] < 1:
        fail(f"bars to buy is {cards['Bars to buy']!r}, expected a positive integer")
    if not 0 < float(cards["Steel utilisation"]) <= 1:
        fail(f"utilisation is {cards['Steel utilisation']!r}, expected a share between 0 and 1")
    if float(cards["Steel bought"]) <= 0:
        fail("the mass card must show the steel bought, not zero")

    facts = {}
    for row in summary.iter_rows(min_row=11, max_row=16, min_col=2, max_col=3, values_only=True):
        if row[0]:
            facts[str(row[0])] = row[1]
    for label in ("Schedule file", "Plan id", "Cutting rules", "Optimality"):
        if label not in facts:
            fail(f"the summary is missing '{label}'")

    # A report, not a spreadsheet: no filter arrows, no gridlines, named sections.
    headings = {str(cell.value or "") for row in summary.iter_rows(min_row=1, max_row=summary.max_row, max_col=1) for cell in row}
    for heading in ("THE ORDER", "BY DIAMETER", "WHERE THE STEEL GOES", "MATERIAL MASS", "COLOUR KEY", "WHAT IS VERIFIED"):
        if not any(heading in heading_text for heading_text in headings):
            fail(f"the summary is missing the '{heading}' section")
    for sheet in book:
        if sheet.auto_filter.ref:
            fail(f"{sheet.title} carries an autofilter, which is what made the old export unreadable")
        if sheet.sheet_view.showGridLines:
            fail(f"{sheet.title} shows gridlines")

    plan = book["Cutting plan"]
    if plan.page_setup.orientation != "landscape":
        fail(f"the cutting plan prints {plan.page_setup.orientation}, expected landscape")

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

    # Both masses, and the difference between them, must be on the sheet: the
    # mass of the pieces is not the mass of the order.
    mass_rows = {
        str(row[0].value).strip(): row
        for row in summary.iter_rows(min_row=1, max_row=summary.max_row, min_col=2, max_col=6)
        if row[0].value
    }
    if "Total" not in mass_rows:
        fail("the mass table has no total row")
    figures = [cell.value for cell in mass_rows["Total"][1:] if isinstance(cell.value, (int, float))]
    if len(figures) < 3:
        fail(f"the mass total row is short: {figures}")
    cut, bought, left = figures[-3], figures[-2], figures[-1]
    if bought <= cut:
        fail(f"bought mass {bought} must exceed cut mass {cut}")
    if abs((bought - cut) - left) > 0.2:
        fail(f"bought − cut = {bought - cut:.1f} does not match the {left} kg left over")
    statuses = {str(cell.value) for row in summary.iter_rows(min_row=1, max_row=summary.max_row, min_col=3, max_col=3) for cell in row}
    for status in ("CHECKED", "PROVEN", "YOUR CHECK"):
        if status not in statuses:
            fail(f"the verification ledger is missing the '{status}' line")

    offcuts = book["Offcuts"]
    if offcuts["A2"].value != "Offcuts and scrap":
        fail(f"the offcut sheet has lost its title (A2 = {offcuts['A2'].value!r})")

    print(f"ok    {len(book.sheetnames)} sheets, {bars} stock bars drawn, {strip_cells} coloured strip cells")
    print(f"ok    answer: {answer}")
    print(f"ok    bars to buy: {cards['Bars to buy']} · utilisation {cards['Steel utilisation']:.1%}")
    print(f"ok    reusable offcut: {cards['Reusable offcut']} m")
    print(f"ok    mass: {cut} kg cut out of {bought} kg bought ({left} kg left over)")

    if temporary is not None:
        Path(temporary.name).unlink(missing_ok=True)
    return 0


if __name__ == "__main__":
    sys.exit(main())
