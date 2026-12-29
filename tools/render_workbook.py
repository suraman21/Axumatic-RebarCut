#!/usr/bin/env python3
"""Rough visual renderer for the generated workbook (design aid, not a test).

Reads the .xlsx with openpyxl and paints the first N rows of a sheet into a PNG:
fills, merges, column widths, row heights, alignment, bold and font size. It is
not Excel — no text wrapping of long strings, kerning is approximate — but it is
close enough to judge hierarchy, spacing and colour.

Two things openpyxl cannot show are read straight out of the package: the
gridlines (the sheet's own view flag) and the drawn bar layout, which lives in
`xl/drawings/drawingN.xml` as one anchored rectangle per cut. Without the second
the cutting plan renders as a row of empty cells and looks like a bug.

    python tools/render_workbook.py plan.xlsx Summary out.png [--rows 40]
"""
from __future__ import annotations

import sys
from pathlib import Path

import re
import zipfile
from xml.etree import ElementTree

from PIL import Image, ImageDraw, ImageFont
from openpyxl import load_workbook
from openpyxl.utils import get_column_letter

DRAWING_NS = {
    "xdr": "http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing",
    "a": "http://schemas.openxmlformats.org/drawingml/2006/main",
}
EMU_PER_PX = 9525

FONT_DIR = Path("/usr/share/fonts/truetype/dejavu")
SCALE = 1.0
PT_TO_PX = 96 / 72


def font(size: float, bold: bool) -> ImageFont.FreeTypeFont:
    name = "DejaVuSans-Bold.ttf" if bold else "DejaVuSans.ttf"
    return ImageFont.truetype(str(FONT_DIR / name), max(6, int(round(size * PT_TO_PX))))


def col_px(width: float | None) -> int:
    """Excel column width (characters) → pixels, the way Excel does it."""
    if width is None:
        width = 8.43
    return int(round(width * 7 + 5))


def row_px(height: float | None) -> int:
    return int(round((height if height else 15) * PT_TO_PX * 1.02))


def fmt(value, number_format) -> str:
    """Apply just enough of an Excel number format to judge a layout."""
    if value is None:
        return ""
    if isinstance(value, str):
        return value
    code = number_format or "General"
    units = [part for part in code.split('"')[1::2]]
    core = "".join(code.split('"')[::2]) if '"' in code else code
    if not isinstance(value, (int, float)):
        return str(value)
    if "%" in core:
        digits = len(core.split(".")[1].rstrip("%")) if "." in core else 0
        text = f"{value * 100:.{digits}f}%"
    elif core.strip() in ("General", "@", ""):
        text = f"{value:,}" if isinstance(value, int) else f"{value:g}"
    else:
        digits = len(core.split(".")[1]) if "." in core else 0
        thousands = "," in core
        text = f"{value:,.{digits}f}" if thousands else f"{value:.{digits}f}"
    return text + "".join(units)


def wrap(draw, text, f, width) -> list[str]:
    if width <= 10:
        return [text]
    words, lines, current = text.split(" "), [], ""
    for word in words:
        candidate = word if not current else current + " " + word
        if draw.textlength(candidate, font=f) <= width:
            current = candidate
        else:
            if current:
                lines.append(current)
            current = word
    if current:
        lines.append(current)
    return lines or [text]


def sheet_drawing(path: Path, index: int) -> str | None:
    """The drawing part a sheet displays, found through its relationship file."""
    try:
        with zipfile.ZipFile(path) as archive:
            rels = archive.read(f"xl/worksheets/_rels/sheet{index}.xml.rels").decode()
            target = re.search(r'Target="\.\./(drawings/drawing\d+\.xml)"', rels)
            return archive.read("xl/" + target.group(1)).decode() if target else None
    except KeyError:
        return None


def paint_shapes(draw, xml: str, xs: dict, ys: dict, widths: dict, heights: dict) -> int:
    """Paint the anchored rectangles a sheet draws over its cells."""
    painted = 0
    for anchor in ElementTree.fromstring(xml).findall("xdr:oneCellAnchor", DRAWING_NS):
        column = int(anchor.find("xdr:from/xdr:col", DRAWING_NS).text) + 1
        row = int(anchor.find("xdr:from/xdr:row", DRAWING_NS).text) + 1
        if column not in xs or row not in ys:
            continue
        dx = int(anchor.find("xdr:from/xdr:colOff", DRAWING_NS).text) / EMU_PER_PX
        dy = int(anchor.find("xdr:from/xdr:rowOff", DRAWING_NS).text) / EMU_PER_PX
        ext = anchor.find("xdr:ext", DRAWING_NS)
        cx, cy = int(ext.get("cx")) / EMU_PER_PX, int(ext.get("cy")) / EMU_PER_PX
        colour = anchor.find(".//a:solidFill/a:srgbClr", DRAWING_NS)
        if colour is None:
            continue
        x0, y0 = xs[column] + dx, ys[row] + dy
        draw.rectangle(
            [round(x0), round(y0), round(x0 + cx), round(y0 + cy)],
            fill="#" + colour.get("val"),
            outline="white",
            width=1,
        )
        painted += 1
    return painted


def argb(color) -> str | None:
    value = getattr(color, "rgb", None)
    if not isinstance(value, str) or len(value) != 8:
        return None
    if value == "00000000":
        return None
    return "#" + value[2:]


def main() -> int:
    if len(sys.argv) < 4:
        print(__doc__)
        return 2
    path, sheet_name, out = Path(sys.argv[1]), sys.argv[2], Path(sys.argv[3])
    max_rows = 60
    if "--rows" in sys.argv:
        max_rows = int(sys.argv[sys.argv.index("--rows") + 1])

    book = load_workbook(path)
    sheet = book[sheet_name]

    widths = {}
    for index in range(1, sheet.max_column + 1):
        dimension = sheet.column_dimensions.get(get_column_letter(index))
        widths[index] = col_px(dimension.width if dimension else None)

    heights = {}
    for index in range(1, min(sheet.max_row, max_rows) + 1):
        dimension = sheet.row_dimensions.get(index)
        heights[index] = row_px(dimension.height if dimension else None)

    margin_x, margin_y = 24, 20
    width = margin_x * 2 + sum(widths.values())
    height = margin_y * 2 + sum(heights.values()) + 30
    image = Image.new("RGB", (width, height), "#F3F4F7")
    draw = ImageDraw.Draw(image)

    # sheet body
    draw.rectangle([margin_x, margin_y, width - margin_x, height - margin_y], fill="white")

    merges = {}
    covered = set()
    for merged in sheet.merged_cells.ranges:
        merges[(merged.min_row, merged.min_col)] = (merged.max_row, merged.max_col)
        for r in range(merged.min_row, merged.max_row + 1):
            for c in range(merged.min_col, merged.max_col + 1):
                if (r, c) != (merged.min_row, merged.min_col):
                    covered.add((r, c))

    xs, x = {}, margin_x
    for index in sorted(widths):
        xs[index] = x
        x += widths[index]

    ys, y = {}, margin_y
    for index in sorted(heights):
        ys[index] = y
        y += heights[index]

    # The gridlines Excel would print: one hairline per cell boundary, across the
    # used range. A sheet with them turned off is deliberately flat, so respect
    # the flag rather than always drawing a grid.
    if sheet.sheet_view.showGridLines is not False:
        bottom = ys[max(ys)] + heights[max(ys)]
        right = xs[max(xs)] + widths[max(xs)]
        for index in sorted(xs):
            draw.line([xs[index], margin_y, xs[index], bottom], fill="#E6EAE6", width=1)
        for index in sorted(ys):
            draw.line([margin_x, ys[index], right, ys[index]], fill="#E6EAE6", width=1)

    for row in range(1, min(sheet.max_row, max_rows) + 1):
        for column in range(1, sheet.max_column + 1):
            if (row, column) in covered:
                continue
            cell = sheet.cell(row=row, column=column)
            span_rows, span_cols = merges.get((row, column), (row, column))
            x0, y0 = xs[column], ys[row]
            x1 = xs.get(span_cols, xs[column] + widths[column]) + widths.get(span_cols, 0)
            y1 = ys.get(span_rows, ys[row] + heights[row]) + heights.get(span_rows, 0)

            fill = argb(cell.fill.fgColor) if cell.fill and cell.fill.patternType == "solid" else None
            if fill:
                draw.rectangle([x0, y0, x1 - 1, y1 - 1], fill=fill)

            border = cell.border
            if border.bottom and border.bottom.style:
                draw.line([x0, y1 - 1, x1 - 1, y1 - 1], fill="#D3D8E6", width=1)
            if border.top and border.top.style:
                draw.line([x0, y0, x1 - 1, y0], fill="#D3D8E6", width=1)
            if border.right and border.right.style:
                edge = argb(border.right.color) or "#D3D8E6"
                draw.line([x1 - 1, y0, x1 - 1, y1 - 1], fill=edge, width=2)

            value = cell.value
            text = fmt(value, cell.number_format)
            if not text:
                continue

            weight = "bold" if (cell.font and cell.font.bold) else "normal"
            size = (cell.font.sz if cell.font and cell.font.sz else 11)
            colour = argb(cell.font.color) or "#0A1020"
            f = font(size, weight == "bold")

            align = cell.alignment.horizontal if cell.alignment else None
            ty = y0 + ((y1 - y0) - (size * PT_TO_PX)) / 2 - 1
            if cell.alignment and cell.alignment.vertical == "top":
                ty = y0 + 3

            wrapped = bool(cell.alignment and cell.alignment.wrap_text)
            lines = wrap(draw, text, f, (x1 - x0) - 8) if wrapped else [text]
            for index, line in enumerate(lines):
                text_width = draw.textlength(line, font=f)
                if align == "right":
                    tx = x1 - 6 - text_width
                elif align == "center":
                    tx = x0 + ((x1 - x0) - text_width) / 2
                else:
                    tx = x0 + 5
                draw.text((tx, ty + index * size * PT_TO_PX * 1.25), line, font=f, fill=colour)

    drawing = sheet_drawing(path, book.sheetnames.index(sheet_name) + 1)
    if drawing:
        painted = paint_shapes(draw, drawing, xs, ys, widths, heights)
        if painted:
            print(f"  drew {painted} shapes from the drawing part")

    image.save(out)
    print(f"rendered {sheet_name} → {out} ({image.size[0]}×{image.size[1]})")
    return 0


if __name__ == "__main__":
    sys.exit(main())
