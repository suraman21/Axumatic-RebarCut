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
import hashlib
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
    # Reading order: the answer, the bars, the runs, then what is left over.
    expected_sheets = ["Summary", "Cutting plan", "Patterns", "Offcuts"]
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

    # Mass on one line: what is bought and what comes off the saw. The line sits
    # in the soft panel under the cards; where exactly is the design's business,
    # that it exists is this check's.
    mass = ""
    for row in summary.iter_rows(min_col=1, max_col=1):
        if "kg bought" in str(row[0].value or ""):
            mass = str(row[0].value)
            break
    if not mass:
        fail("the mass line is missing from the Summary")

    # The house style, checked where it is easiest to lose it in a refactor: the
    # banner, the KPI tiles, the header band above a table, and the key's swatches.
    def fill(cell):
        return cell.fill.fgColor.rgb if cell.fill and cell.fill.patternType else None

    if fill(summary["A1"]) != "FF075B4B" or fill(summary["A2"]) != "FF075B4B":
        fail(f"the banner is not the brand green (A1 {fill(summary['A1'])}, A2 {fill(summary['A2'])})")
    if fill(summary["A7"]) != "FFE6F3ED":
        fail(f"the KPI tiles are not mint (A7 {fill(summary['A7'])})")

    heading_row = next(
        (row[0].row for row in summary.iter_rows(min_col=1, max_col=1) if row[0].value == "BARS BY DIAMETER"),
        None,
    )
    if heading_row is None:
        fail("the summary is missing the BARS BY DIAMETER block")
    if fill(summary.cell(row=heading_row + 1, column=2)) != "FF0F806A":
        fail("the table header is not the mid-green band")

    key_row = next(
        (row[0].row for row in summary.iter_rows(min_col=1, max_col=1) if row[0].value == "COLOUR KEY"),
        None,
    )
    if key_row is None:
        fail("the summary is missing the COLOUR KEY block")
    swatch = fill(summary.cell(row=key_row + 1, column=1))
    if not swatch or swatch in ("00000000", "FFFFFFFF"):
        fail(f"the colour key has no swatch beside its first length ({swatch!r})")

    # Three blocks, and nothing else: a cutting report, not a database dump.
    headings = {str(cell.value or "") for row in summary.iter_rows(min_row=1, max_row=summary.max_row, max_col=1) for cell in row}
    for heading in ("BARS BY DIAMETER", "COLOUR KEY"):
        if heading not in headings:
            fail(f"the summary is missing the '{heading}' block")
    if summary.max_row > 26:
        fail(f"the Summary grew to {summary.max_row} rows; it is meant to be one screen")

    # The small print must still carry the balance, the rules and the honest
    # three-level verification statement.
    tail = " ".join(str(summary.cell(row=row, column=1).value or "") for row in range(summary.max_row - 3, summary.max_row + 1))
    for needle in ("Balance", "bought =", "Rules", "Verified", "calculation checked", "Your check"):
        if needle not in tail:
            fail(f"the small print is missing '{needle}'")

    # A spreadsheet, not a poster: no filter arrows, but the gridlines stay. A
    # reader who sees a white page cannot tell a table from a margin.
    for sheet in book:
        if sheet.auto_filter.ref:
            fail(f"{sheet.title} carries an autofilter, which is what made the old export unreadable")
        # None means "attribute absent", which is how Excel writes "on".
        if sheet.sheet_view.showGridLines is False:
            fail(f"{sheet.title} hides its gridlines; the sheet must read as an Excel sheet")

    plan = book["Cutting plan"]
    if plan.page_setup.orientation != "landscape":
        fail(f"the cutting plan prints {plan.page_setup.orientation}, expected landscape")

    bars = 0
    pieces = 0
    for row in plan.iter_rows(min_row=1, max_row=plan.max_row, min_col=1, max_col=7):
        if isinstance(row[0].value, int) and isinstance(row[1].value, str) and " + " in row[1].value:
            bars += 1
            pieces += len(row[1].value.split(" + "))

    if bars == 0:
        fail("no bar rows recognised in the cutting plan")

    # The bar layout is a drawing, not a run of fills: openpyxl cannot see it, so
    # the shape count comes out of the part itself. One rectangle per cut, plus a
    # tail for every bar, all anchored in column G with a white hairline outline.
    with zipfile.ZipFile(path) as archive:
        names = archive.namelist()
        if "xl/drawings/drawing1.xml" not in names:
            fail("the cutting plan has no drawing part; the bars are not drawn at all")
        drawing = archive.read("xl/drawings/drawing1.xml").decode()
        if "xl/worksheets/_rels/sheet2.xml.rels" not in names:
            fail("the cutting plan does not reach its drawing: no sheet2 rels")
        sheet_two = archive.read("xl/worksheets/sheet2.xml").decode()
        content_types = archive.read("[Content_Types].xml").decode()

    shapes = drawing.count("<xdr:oneCellAnchor>")
    straight = drawing.count('<xdr:col>6</xdr:col>')
    outlined = drawing.count('<a:ln w="13335">')
    if shapes != pieces + bars:
        fail(f"the drawing has {shapes} rectangles for {pieces} cuts in {bars} bars")
    if straight != shapes:
        fail(f"{shapes - straight} of {shapes} bars are not anchored in column G")
    if outlined != shapes:
        fail("a bar without a white outline lets equal pieces merge into one block")
    if '<drawing r:id=' not in sheet_two:
        fail("the cutting plan does not display its drawing")
    if "officedocument.drawing+xml" not in content_types:
        fail("the package does not declare the drawing part")

    # The patterns sheet is the same 23 bars grouped by run: its multiplicities
    # must add up to the bar count the cutting sheet draws, or the two disagree
    # in front of the foreman.
    patterns = book["Patterns"]
    if patterns["A2"].value != "Cutting patterns":
        fail(f"the patterns sheet has lost its title (A2 = {patterns['A2'].value!r})")
    pattern_rows = [
        row for row in patterns.iter_rows(min_row=7, min_col=1, max_col=5)
        if isinstance(row[0].value, str) and row[0].value.startswith("Ø")
    ]
    if not pattern_rows:
        fail("no pattern rows recognised")
    if sum(int(row[3].value or 0) for row in pattern_rows) != bars:
        fail(
            "the patterns sheet accounts for "
            f"{sum(int(row[3].value or 0) for row in pattern_rows)} bars but the cutting plan draws {bars}"
        )
    if len(pattern_rows) > bars:
        fail("there are more patterns than bars; the grouping is not grouping")

    offcuts = book["Offcuts"]
    if offcuts["A2"].value != "Offcuts and scrap":
        fail(f"the offcut sheet has lost its title (A2 = {offcuts['A2'].value!r})")

    print(f"ok    {len(book.sheetnames)} sheets, {bars} stock bars drawn as {shapes} shapes ({pieces} cuts)")
    print(f"ok    answer: {answer}")
    print(f"ok    bars to buy: {cards['Bars to buy']} · utilisation {cards['Steel utilisation']:.1%}")
    print(f"ok    reusable offcut: {cards['Reusable offcut']} m")
    print(f"ok    mass: {mass}")
    print(f"ok    summary: {summary.max_row} rows, {sum(1 for _ in summary.merged_cells.ranges)} merges")
    print(f"ok    patterns: {len(pattern_rows)} distinct runs cover {bars} bars")

    # Reproducibility: the same plan exported twice must be the same bytes, or a
    # workbook emailed to a client cannot be diffed against the one on the server.
    if temporary is not None:
        again = path.with_name(path.stem + "-again.xlsx")
        build(again, options.stock)
        first_hash = hashlib.sha256(path.read_bytes()).hexdigest()
        second_hash = hashlib.sha256(again.read_bytes()).hexdigest()
        if first_hash != second_hash:
            fail(f"two exports of the same plan differ: {first_hash[:12]} vs {second_hash[:12]}")
        print(f"ok    reproducible: two builds, sha256 {first_hash[:12]}…, {path.stat().st_size} bytes")
        again.unlink(missing_ok=True)

    if temporary is not None:
        Path(temporary.name).unlink(missing_ok=True)
    return 0


if __name__ == "__main__":
    sys.exit(main())
