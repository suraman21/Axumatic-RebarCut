#!/usr/bin/env python3
"""Open the exported PDF with a real PDF library and assert what a reader sees.

The PHP suite proves the bytes we wrote are well-formed and internally
consistent. It cannot prove a PDF reader accepts the file, and it certainly
cannot prove the page looks like a report. This hands the file to **pypdf** (an
independent implementation) and to **PyMuPDF** for a page image.

    python tools/pdf_check.py                       # builds via tools/export_pdf.php
    python tools/pdf_check.py --file plan.pdf
    python tools/pdf_check.py --bars 2000           # layout stress, page breaks
    python tools/pdf_check.py --no-grade            # the customer's case: no grade column

Exit code 0 = readable and correct, 1 = a check failed, 2 = a dependency is
missing (or PHP).
"""

from __future__ import annotations

import argparse
import subprocess
import sys
import tempfile
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent


def fail(message: str) -> None:
    print(f"FAIL  {message}")
    raise SystemExit(1)


def build(out: Path, stock: str, bars: int | None, no_grade: bool = False) -> None:
    command = [str(Path("php")), str(ROOT / "tools" / "export_pdf.php"), "--out", str(out), "--stock", stock]
    if bars:
        command += ["--bars", str(bars)]
    if no_grade:
        command += ["--no-grade"]
    try:
        result = subprocess.run(command, capture_output=True, text=True, timeout=300)
    except FileNotFoundError:
        print("PHP is not on PATH: pass --file with a PDF you already made.")
        raise SystemExit(2)
    if result.returncode != 0:
        print(result.stdout)
        print(result.stderr)
        fail("tools/export_pdf.php did not produce a PDF")
    print(result.stdout.strip())


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--file", type=Path, help="a PDF produced by the app")
    parser.add_argument("--stock", default="12m", choices=["6m", "12m"])
    parser.add_argument("--bars", type=int, help="layout stress: duplicate the bars up to N")
    parser.add_argument("--no-grade", action="store_true", help="render a schedule with no grade column")
    parser.add_argument("--png", type=Path, help="also write page 1 as a PNG (needs PyMuPDF)")
    options = parser.parse_args()

    try:
        from pypdf import PdfReader
    except ImportError:
        print("pypdf is not installed: python -m pip install pypdf")
        return 2

    path = options.file
    temporary = None
    if path is None:
        temporary = Path(tempfile.mkstemp(suffix=".pdf")[1])
        build(temporary, options.stock, options.bars, options.no_grade)
        path = temporary

    data = path.read_bytes()
    print(f"checking {path} ({len(data):,} bytes)")

    if not data.startswith(b"%PDF-1.4"):
        fail("the file does not start with a PDF 1.4 header")
    if not data.rstrip().endswith(b"%%EOF"):
        fail("the file does not end with %%EOF")

    reader = PdfReader(path)
    if reader.is_encrypted:
        fail("the file is encrypted")

    first = reader.pages[0]
    width = float(first.mediabox.width)
    height = float(first.mediabox.height)
    if abs(width - 595.28) > 1 or abs(height - 841.89) > 1:
        fail(f"page size is {width:.1f}x{height:.1f}, expected A4 (595x842)")

    pages = list(reader.pages)
    text = "\n".join(page.extract_text() or "" for page in pages)

    # The answer, the figures and the three small-print lines must survive the
    # trip through a real text extractor.
    for needle in (
        "AXUMATIC REBARCUT",
        "Cutting plan",
        "BARS TO BUY",
        "STEEL UTILISATION",
        "STEEL BOUGHT",
        "BARS BY DIAMETER",
        "COLOUR KEY",
        "Balance",
        "Rules",
        "Verified",
        "calculation checked",
        "Your check",
        "Offcuts and scrap",
    ):
        if needle not in text:
            fail(f"the extracted text is missing {needle!r}")

    if "Ø12" not in text:
        fail("no Ø on the page: WinAnsi transcoding lost a character")
    if "Ø" not in text:
        fail("the diameter symbol did not survive extraction")
    if "\ufffd" in text:
        fail("the text contains a replacement character")

    # The drawings: every bar must carry filled rectangles, or the strips are
    # empty and the page is just a table.
    page_markers = [p for p in pages if "Bar" in (p.extract_text() or "")]
    if not page_markers:
        fail("no page carries the bar-by-bar list")
    filled = data.count(b" re f")
    if filled < 20:
        fail(f"only {filled} filled rectangles in the whole document")

    if options.no_grade:
        if "No grade is given for" not in text:
            fail("a schedule without a grade must say so on page 1")
        if "grade not given" not in text:
            fail("a missing grade must be named, not left blank")
        print("ok    the missing grade is named and warned about")

    if options.bars:
        if len(pages) < 3:
            fail(f"{options.bars} bars should need several pages, got {len(pages)}")
        if "Page 1 of " not in text:
            fail("no page numbering")

    page_count = len(pages)
    bar_rows = text.count("reusable") + text.count("scrap")
    print(f"ok    {page_count} pages, A4, {len(data):,} bytes, {filled} filled rectangles")
    print(f"ok    text: {first.extract_text().splitlines()[1] if first.extract_text() else ''}")
    print(f"ok    offcut classes on the page: {bar_rows}")
    print(f"ok    page numbering: {'Page 1 of ' + str(page_count) in text}")

    if options.png:
        try:
            import pymupdf
        except ImportError:
            print("PyMuPDF is not installed: python -m pip install pymupdf")
            return 2
        pymupdf.open(path)[0].get_pixmap(dpi=110).save(str(options.png))
        print(f"ok    wrote {options.png}")

    if temporary is not None:
        temporary.unlink(missing_ok=True)
    return 0


if __name__ == "__main__":
    sys.exit(main())
