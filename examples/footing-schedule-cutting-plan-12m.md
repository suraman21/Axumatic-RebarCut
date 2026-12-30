# Cutting plan — footing schedule, 12 m stock

Generated from the customer's own Bar Bending Schedule
(`tests/fixtures/bbs/footing-schedule.xlsx`) through the real pipeline:
`optimizer/bbs.py` → `app/Import/RowValidator` → `app/Job/JobBuilder` →
`optimizer/cli.py` → `app/Job/ResultValidator`.

Stock **12 000 mm** · kerf 5 mm · end trim 20 mm · minimum reusable offcut 1 000 mm (integer millimetres, ADR-0003)

**Answer: 23 bars of 12 000 mm** for 104 pieces (94.63 % used, 10.90 m reusable, 2.94 m scrap).


## Ø12 B500BWR — 16 bars, 76 pieces

Demand: 2 950 mm × 12, 2 350 mm × 64

| Bar | Cuts (mm) | Sum | Remainder | Offcut |
|---|---|---|---|---|
| 1 | 2 350 + 2 350 + 2 350 + 2 350 | 9 400 | 2 560 | reusable |
| 2 | 2 950 + 2 950 + 2 950 + 2 950 | 11 800 | 160 | scrap |
| 3 | 2 950 + 2 950 + 2 950 + 2 950 | 11 800 | 160 | scrap |
| 4 | 2 950 + 2 950 + 2 950 + 2 950 | 11 800 | 160 | scrap |
| 5 | 2 350 + 2 350 + 2 350 + 2 350 + 2 350 | 11 750 | 205 | scrap |
| 6 | 2 350 + 2 350 + 2 350 + 2 350 + 2 350 | 11 750 | 205 | scrap |
| 7 | 2 350 + 2 350 + 2 350 + 2 350 + 2 350 | 11 750 | 205 | scrap |
| 8 | 2 350 + 2 350 + 2 350 + 2 350 + 2 350 | 11 750 | 205 | scrap |
| 9 | 2 350 + 2 350 + 2 350 + 2 350 + 2 350 | 11 750 | 205 | scrap |
| 10 | 2 350 + 2 350 + 2 350 + 2 350 + 2 350 | 11 750 | 205 | scrap |
| 11 | 2 350 + 2 350 + 2 350 + 2 350 + 2 350 | 11 750 | 205 | scrap |
| 12 | 2 350 + 2 350 + 2 350 + 2 350 + 2 350 | 11 750 | 205 | scrap |
| 13 | 2 350 + 2 350 + 2 350 + 2 350 + 2 350 | 11 750 | 205 | scrap |
| 14 | 2 350 + 2 350 + 2 350 + 2 350 + 2 350 | 11 750 | 205 | scrap |
| 15 | 2 350 + 2 350 + 2 350 + 2 350 + 2 350 | 11 750 | 205 | scrap |
| 16 | 2 350 + 2 350 + 2 350 + 2 350 + 2 350 | 11 750 | 205 | scrap |

16 bars · useful 185 800 mm · kerf 380 mm · trim 320 mm · reusable 2 560 mm · scrap 2 940 mm = 192 000 mm (16 × 12 000). 96.77 % used, `PROVEN_OPTIMAL` (lower bound 16 bars), nominal mass ≈ 165.2 kg.


## Ø16 B500BWR — 7 bars, 28 pieces

Demand: 3 035 mm × 12, 2 435 mm × 16

| Bar | Cuts (mm) | Sum | Remainder | Offcut |
|---|---|---|---|---|
| 1 | 2 435 + 2 435 + 2 435 + 2 435 | 9 740 | 2 220 | reusable |
| 2 | 3 035 + 3 035 + 2 435 + 2 435 | 10 940 | 1 020 | reusable |
| 3 | 3 035 + 3 035 + 2 435 + 2 435 | 10 940 | 1 020 | reusable |
| 4 | 3 035 + 3 035 + 2 435 + 2 435 | 10 940 | 1 020 | reusable |
| 5 | 3 035 + 3 035 + 2 435 + 2 435 | 10 940 | 1 020 | reusable |
| 6 | 3 035 + 3 035 + 2 435 + 2 435 | 10 940 | 1 020 | reusable |
| 7 | 3 035 + 3 035 + 2 435 + 2 435 | 10 940 | 1 020 | reusable |

7 bars · useful 75 380 mm · kerf 140 mm · trim 140 mm · reusable 8 340 mm · scrap 0 mm = 84 000 mm (7 × 12 000). 89.74 % used, `PROVEN_OPTIMAL` (lower bound 7 bars), nominal mass ≈ 119.1 kg.


## How this plan is checked

`app/Job/ResultValidator` rebuilds every number above from `pieces_mm` and
refuses the plan (`E3004`) unless the waste budget balances to the
millimetre, every demanded length is cut and no other, and the
`PROVEN_OPTIMAL` claim matches `bars_used == lower_bound_bars`.
Nominal mass for the whole job (d²/162 kg per metre of Ø): ≈ 284.3 kg.


Other stock lengths for the same schedule: 6 000 mm → 52 bars (83.71 %),
9 000 mm → 36 bars (80.61 %), 15 000 mm → 19 bars (91.64 %). All proven optimal.


Regenerate with `php tools/pipeline.php --file tests/fixtures/bbs/footing-schedule.xlsx --json`.
