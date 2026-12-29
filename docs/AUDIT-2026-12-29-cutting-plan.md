# Response to the Ø16 cutting-plan audit

**Date:** 2026-12-29 · **Reviewed:** the PDF for plan `47799f` (Ø16: 7 bars, 28
pieces, 89.7 % used) · **Status:** answered; three defects found and fixed, four
items accepted into the backlog, three claims corrected

An external audit reconstructed the Ø16 schedule by hand and concluded that the
plan is mathematically sound but that the *software around it* has gaps. Most of
that reading is right, one central number is wrong, and the screenshot the audit
used exposed three real bugs. This note records each finding with its evidence,
so the next reviewer does not have to re-derive it.

---

## 1. Verdict at a glance

| Audit finding | Verdict | Where it stands |
|---|---|---|
| 7 bars is the mathematically proven minimum | **Confirmed** | Certificate is `PROVEN_OPTIMAL`; independently re-derived: **10** plans reach 7 bars, none reaches 6 |
| Utilisation 89.738 %, `75 380 + 8 340 + 280 = 84 000` balances | **Confirmed** | The report prints exactly this as the *Balance* line |
| "The optimizer allows 40 mm per bar — apparently 10 mm per piece" | **Corrected** — it is **20 mm end trim + 5 mm kerf × 4 cuts** | Both are per-plan settings, printed in the *Rules* line |
| Ours is not the only two-pattern solution; three exist | **Confirmed** — exactly three of the ten | `tools/plan_alternatives.py`; ours is the one with no 420 mm remnants |
| Offcut value should be classified in bands, not binary | **Accepted** — product gap, not a solver bug | P4-09 |
| Minimising pattern count / maximising offcut value should be objectives | **Accepted, as a tie-break** | P2-13; the enumeration tool is the evidence base |
| Kerf must be configurable per machine | **Already possible** — `kerf_mm` per plan; named profiles are UI work | P4-10 |
| Utilisation should separate efficiency, recoverable material and true waste | **Already done** — per-group reusable vs scrap, plus the balance line | PDF page 1, workbook *Summary* |
| Multiple stock lengths | **Declined for the MVP** by [ADR-0006](ADR/0006-group-by-diameter-and-grade-one-stock.md); a V1 feature | P4-11 |
| Offcut inventory reuse before buying new steel | **Accepted** — V2 (needs remnants across jobs) | P5-02 |
| Grade must be a hard constraint, never silently mixed | **Already hard** (group key is diameter + grade) — but the *reporting* let it down; fixed | [ADR-0017](ADR/0017-a-plan-names-what-the-schedule-did-not.md) |
| Bent bars: the optimiser must take developed lengths, never reinterpret | **Agreed and already the design** | [ADR-0007](ADR/0007-no-cad-dxf-in-mvp.md), [ADR-0009](ADR/0009-python-reads-the-workbook.md) |

---

## 2. The one number that is wrong: the kerf model

The audit infers a cutting allowance from `12 000 − 9 740 − 2 220 = 40` and
concludes "apparently 10 mm per piece". A 4-piece bar in this product is charged:

| Component | Per bar | Where it comes from |
|---|---|---|
| End trim | 20 mm, once at the head | `params.trim_mm` — one squared end to measure from |
| Saw kerf | 5 mm × 4 cuts = 20 mm | `params.kerf_mm`, charged per piece because freeing each piece costs a cut |
| **Total** | **40 mm** | coincidence: 20 + 4 × 5 = 4 × 10 |

So the plan is not assuming a 10 mm blade. It is assuming a 5 mm blade and a
20 mm trim, both of which the customer set, both of which are printed on the
page: *"Rules 20 mm end trim · 5 mm saw kerf · under 1 000 mm is scrap"*, and
both of which appear in the stored plan as `params.kerf_mm` / `params.trim_mm`.
Change the kerf to 5 mm per *cut* or 2 mm for a shear and every offcut in the
audit's table moves, exactly as it says it should.

The audit's other point in this area is fair and is **not** modelled: a workshop
that does not cut the last piece free (because the remainder is scrap) saves one
kerf. We charge it, because a plan that assumes a saving which may not happen is
one piece longer than the steel. Recorded as P4-10 (kerf models per machine).

## 3. The audit's strongest point: what the plan does not say

The most useful sentence in the audit is not about offcuts:

> "Your screenshot says *Ø16 grade not given*. This is an important data-quality
> warning. Even if the cutting plan is mathematically correct, the application
> should not silently mix reinforcement with different grades."

The constraint was already hard — the engine groups by (diameter, grade), so an
empty grade is its own group and can never be paired with a graded one. But the
reporting was poor, and the audit's own PDF proves it:

| Defect the audit's file exposed | Fix |
|---|---|
| The PDF's `BARS BY DIAMETER` table had **six columns of values and five headings** — the bar counts sat under a heading meant for the grade | `Grade` header added; `tests/php/PlanPdfTest.php` asserts every heading |
| A missing grade was printed `grade not given` in the table but **left blank** in the workbook, the CSV and the screen | One wording, `App\Job\PlanText`, used by all four ([ADR-0017](ADR/0017-a-plan-names-what-the-schedule-did-not.md)) |
| Nothing warned that the plan was built without a grade | A sentence on PDF page 1, in the workbook *Summary*, and a banner on the plan screen — and nothing at all when grades are present |
| The PDF's metadata title read *"Axumatic RebarCut Š cutting plan"* | `/Title` was written in WinAnsi but read as PDFDocEncoding (0x97 = `Š`); metadata is now UTF-16BE |
| The offcut register printed `2 560 mm × 1 2.56 reusable` — a bare number with no unit or heading | `Length / Qty / Total / Class` headings, and `2.56 m` |

None of these changed a number. All of them changed what a reader can conclude
from the page, which is the audit's actual subject.

**At the source.** If the workbook *does* carry a grade column that was left
unmapped, the fix is in the import step: map that column, or set **Default
grade** on the mapping form (it is used only where the grade cell is empty).
The warning then disappears because the plan finally knows the grade — it is not
dismissed by a setting.

## 4. The audit's offcut argument, quantified

The audit claims three different two-pattern plans exist and that ours avoids the
420 mm remnants. That is exactly right, and now reproducible:

```text
$ python tools/plan_alternatives.py --stock 12m --diameter 16

Ø16  B500BWR  ·  7 bars  ·  10 plans at that bar count  ·  13 feasible patterns
  A  4 × 2435 mm                           2220 mm left
  B  1 × 3035 mm + 3 × 2435 mm             1620 mm left
  C  2 × 3035 mm + 2 × 2435 mm             1020 mm left
  D  3 × 3035 mm + 1 × 2435 mm              420 mm left

  plan                    offcuts                    largest  smallest  scrap
  1.  3×A + 4×D           3 × 2,220, 4 × 420            2,220       420      4
  2.  2×A + 1×B + 1×C + 3×D  2 × 2,220, 1 × 1,620, 1 × 1,020, 3 × 420  2,220  420  3
  …
  7.  1×A + 6×C           1 × 2,220, 6 × 1,020          2,220     1,020      0  ← current plan
  …
  10. 2×B + 5×C           2 × 1,620, 5 × 1,020          1,620     1,020      0
```

Facts this establishes, without trusting any of our own code in the loop:

- **Ten** distinct minimum-bar plans, not one. The audit's "there are other valid
  combinations" is correct.
- **Three** of them use only two patterns — the audit's Options 1–3, exactly.
- Ours (`1×A + 6×C`) is the one that **maximises the smallest offcut** (1 020 mm)
  among those three and leaves **zero** pieces under the 1 000 mm reusable
  threshold. The audit reached the same conclusion by hand.
- All ten buy 84 000 mm of steel and yield 75 380 mm of pieces; they differ only
  in where 8 340 mm of reusable steel ends up. That is a rack decision, which is
  why it is a product setting (P2-13, P4-09) and not a solver default.

The tool is also the answer to the audit's fifth "feature to prioritise"
(*optimisation proof: show why the selected solution is optimal and what
alternatives exist*): it is the alternatives half, as evidence first.

## 5. Where the audit is beside the point

- **"I would formulate the problem using integer programming."** We do:
  pattern-based column generation with an LP master, an integer master over the
  generated patterns, and a certificate (`PROVEN_OPTIMAL` when the bound is
  reached, honest gap labels otherwise) — [ADR-0001](ADR/0001-pattern-based-column-generation.md),
  [ADR-0005](ADR/0005-optimality-certification-and-labels.md). The enumeration in
  §4 is a *separate*, OR-Tools-free check that agrees.
- **"Utilisation should distinguish cutting efficiency, recoverable material and
  true waste."** Already the case: four figures on page 1 (bars, % used, reusable
  metres, kg bought), reusable vs scrap per diameter, and the balance line
  `276.00 = 261.18 + 10.90 + 2.94 + 0.52 + 0.46` (cut + reusable + scrap + kerf +
  trim). The audit re-derived exactly this and called it balanced.
- **"Five pieces of 2 435 cannot fit in 12 m."** Correct, and it is why every bar
  in the plan holds four or five pieces — not a constraint the solver discovered
  late, but one that shapes the pattern pool.
- **Bent bars / stirrups / hooks.** The optimiser takes cut lengths as given and
  never reinterprets them ([ADR-0009](ADR/0009-python-reads-the-workbook.md)). It
  is not a BBS *calculator* and does not claim to be; the audit is right that the
  developed length must come from whoever produced the schedule, which is where
  it already comes from.

## 6. Accepted into the backlog

| Task | What it is | Why not now |
|---|---|---|
| P2-13 | Tie-break among minimum-bar plans: largest smallest-offcut, fewest patterns, then fewest pattern changes | Changing the tie-break changes every stored plan and its exports; needs the comparison UI to be honest about "same steel, different rack" |
| P4-09 | Named offcut classes (high value / reusable / conditional / low / scrap) as plan settings, instead of the single 1 000 mm threshold | Product decision about the workshop's rack, not a solver change |
| P4-10 | Machine kerf profiles (saw / shear / blade width) and the "skip the last cut" variant | Needs the customer's actual machines |
| P4-11 | More than one stock length per optimisation | [ADR-0006](ADR/0006-group-by-diameter-and-grade-one-stock.md) chose one stock length per plan; needs a UI and a solver mode |
| P5-02 | Offcut inventory: record remnants and reuse them before buying | Cross-job storage; belongs to the multi-tenant decision (§8 Q6) |

## 7. Reproduce

```bash
php tools/export_pdf.php --stock 12m --out plan.pdf        # the graded plan
php tools/export_pdf.php --no-grade --out plan-nograde.pdf # the customer's case
python tools/pdf_check.py --file plan.pdf                  # pypdf re-reads it
python tools/plan_alternatives.py --stock 12m              # §4
python tools/plan_alternatives.py --stock 12m --diameter 16 --json
```

`docs/images/pdf-summary.png` (graded), `pdf-cutting-plan.png` (bars) and
`pdf-grade-warning.png` (no grade) are the rendered pages this note refers to.
