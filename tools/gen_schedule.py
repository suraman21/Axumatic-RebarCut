#!/usr/bin/env python3
"""Generate a large but plausible Bar Bending Schedule.

The importer has only ever been measured on the customer's 8-row footing
schedule, which says nothing about a schedule from a real building: 2 000 rows,
several diameters, a footer row and the same title/note band the customer uses.

    python tools/gen_schedule.py --rows 2000 --out /tmp/site-a.csv
    python tools/gen_schedule.py --rows 2000 --out /tmp/site-a.xlsx
    python tools/gen_schedule.py --rows 2000 --out /tmp/site-a.csv --seed 11

Deterministic for a given `--seed`, so a timing recorded here can be reproduced
on another machine and compared. The layout deliberately copies the customer's
workbook (two title rows, header on row 3, `Dia (mm)` / `No. of Bars` /
`Cutting Length (mm)`, a `TOTAL` footer) so the reader does the same work it does
in production rather than an easier synthetic case.
"""

from __future__ import annotations

import argparse
import csv
import random
import sys

# A fixed ladder of lengths, as a schedule would have: a small set of bar shapes
# reused across many members, not 2 000 unrelated numbers.
LENGTHS = (
    885,
    1060,
    1235,
    1445,
    1650,
    1830,
    2015,
    2130,
    2350,
    2440,
    2560,
    2745,
    2950,
    3035,
    3180,
    3340,
    3520,
    3675,
    3890,
    4020,
    4185,
    4330,
    4560,
    4785,
    5020,
    5265,
    5510,
    5740,
)
DIAMETERS = (12, 16, 20)
GRADES = ("B500BWR",)
TITLES = (
    "AXUMATIC — FOOTING REINFORCEMENT SCHEDULE",
    "ALL REINFORCEMENT QUANTITIES ARE PER ONE FOOTING",
)
HEADER = (
    "Footing ID",
    "Mat",
    "Direction",
    "Dia (mm)",
    "Spacing (mm)",
    "No. of Bars",
    "Cutting Length (mm)",
    "Total Length (m)",
    "Weight (kg)",
)
MIN_ROWS = 4


def rows(count: int, seed: int = 7) -> list[list[object]]:
    """`count` data rows in the customer's layout, plus titles, header and footer.

    Four rows per footing (bottom X/Y, top X/Y), which is what the customer's
    schedule does and what makes a row count look like a real building.
    """
    if count < MIN_ROWS:
        raise ValueError(f"need at least {MIN_ROWS} rows")
    if count % 4 != 0:
        raise ValueError("row count must be a multiple of 4 (four bars per footing)")

    rng = random.Random(seed)
    # One cell per row, not one cell per character: `list("AXUMATIC")` would make
    # a title row of 30 single-letter cells and quietly measure the wrong input.
    grid: list[list[object]] = [[TITLES[0]], [TITLES[1]], list(HEADER)]

    total_mm = 0.0
    for index in range(count):
        footing = index // 4 + 1
        row_in_footing = index % 4
        mat = "Bottom" if row_in_footing < 2 else "Top"
        direction = "X" if row_in_footing % 2 == 0 else "Y"
        diameter = DIAMETERS[rng.randrange(len(DIAMETERS))]
        length = LENGTHS[rng.randrange(len(LENGTHS))]
        quantity = rng.randrange(4, 25)
        spacing = 150 if diameter <= 12 else 200
        metres = quantity * length / 1000
        total_mm += metres * 1000
        grid.append(
            [
                f"F{footing}",
                mat,
                direction,
                diameter,
                spacing,
                quantity,
                length,
                round(metres, 2),
                round(metres * diameter * diameter / 162, 2),
            ]
        )

    # The reader must stop at the footer rather than import it as a bar.
    grid.append(["TOTAL", None, None, None, None, None, None, round(total_mm / 1000, 2), None])
    return grid


def write_csv(grid: list[list[object]], path: str) -> str:
    with open(path, "w", encoding="utf-8", newline="") as handle:
        writer = csv.writer(handle, delimiter=",")
        for row in grid:
            writer.writerow(["" if cell is None else cell for cell in row])
    return path


def write_xlsx(grid: list[list[object]], path: str) -> str:
    try:
        import openpyxl
    except ImportError as exc:  # pragma: no cover - depends on the environment
        raise SystemExit("openpyxl is not installed: python -m pip install openpyxl") from exc

    workbook = openpyxl.Workbook()
    worksheet = workbook.active
    worksheet.title = "Reinforcement Schedule"
    for row in grid:
        worksheet.append(list(row))
    workbook.save(path)
    return path


def main(argv: list[str] | None = None) -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--rows", type=int, default=2000, help="data rows (multiple of 4)")
    parser.add_argument("--out", required=True, help="output path; .csv or .xlsx")
    parser.add_argument("--seed", type=int, default=7, help="random seed; same seed, same file")
    options = parser.parse_args(argv)

    grid = rows(options.rows, options.seed)
    if options.out.lower().endswith((".xlsx", ".xlsm")):
        write_xlsx(grid, options.out)
    else:
        write_csv(grid, options.out)

    pieces = sum(int(row[5]) for row in grid[3:-1])
    print(
        f"wrote {options.out}: {options.rows} rows, {pieces} pieces, "
        f"{len(LENGTHS)} distinct lengths, {len(DIAMETERS)} diameters"
    )
    return 0


if __name__ == "__main__":
    sys.exit(main())
