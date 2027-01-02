# ADR-0011: Three verification levels, never one "verified" badge

**Status:** accepted — CSV export references superseded by [ADR-0032](0032-the-ingestion-and-export-contract.md)
**Date:** 2026-12-28
**Affects:** `app/Job/{ResultValidator,PlanSummary}.php`, `app/Http/SchedulesApi.php`, `app/Spreadsheet/CuttingPlanWorkbook.php`, `resources/components/PlanView.tsx`, `docs/API.md` §2.5/§2.6

## Context

The plan for the customer's own schedule is arithmetically perfect: 104 pieces
into 23 bars of 12 m, every bar re-derived, the waste budget closing to the
millimetre, and both diameters at their certified lower bound (16 Ø12, 7 Ø16).
A review of the exported workbook accepted all of that and then asked the
awkward question:

> "We should not yet label the entire process engineering-verified until we
> validate the original rebar schedule and bending calculations."

That is right, and the product was drifting towards a single word. "Verified"
was being used for three very different claims:

1. **The arithmetic closes.** Provable here, on every plan, by re-deriving each
   bar from its cut list.
2. **The bar count is minimal.** Provable here when the engine certifies a lower
   bound for every diameter.
3. **The cut lengths are the right lengths.** *Not* provable here at all: they
   come from a Bar Bending Schedule produced elsewhere, and a bar's cut length
   depends on shape, cover, anchorage and bending allowances that this tool
   never sees.

The same review exposed a second, smaller dishonesty: the summary showed
**284.3 kg** and called it "nominal mass". That is the mass of the pieces cut out
of the bar. A customer *buys* 23 bars of 12 m — **303.4 kg** — and the 19.1 kg
difference is real money sitting in the offcut rack.

## Decision

**Keep the three claims apart, everywhere they are shown.**

* The plan payload carries `verification: { calculation: "checked",
  optimisation: "proven" | "best_found", engineering_input: "not_checked" }`,
  computed in `SchedulesApi` from the validated groups — `proven` only when every
  diameter carries `PROVEN_OPTIMAL`.
* The workbook Summary ends with a ledger section, `WHAT IS VERIFIED — AND WHAT
  IS NOT`, with one row per level: `Calculation / CHECKED`,
  `Optimisation / PROVEN` (or `BEST FOUND`), `Engineering input / YOUR CHECK`.
  The third row is deliberately not a tick.
* The plan screen shows the same ledger, using the existing checklist component
  and an alert mark on the third row.
* Status wording follows the same rule in `docs/STATUS.md`: the matrix may claim
  a plan's arithmetic and its optimality; it may never claim the schedule or the
  bending.

**Show both masses, and say what the difference is.**

* `ResultValidator` now records `stock_weight_kg` per group and in the totals:
  bars × stock length × d²/162 kg/m — the mass of what is bought.
* `weight_kg` keeps its meaning: the mass of the pieces (it is what the engine
  computes and what the CSV has always carried).
* The Summary's `MATERIAL MASS` section reconciles them per diameter —
  `kg/m`, pieces, bought, left over — with a total row and one sentence naming
  the difference as the offcut and scrap already listed above it.
* The fourth KPI card became **Steel bought** (303.4 kg), because that is the
  number that gets ordered; the piece mass is in the card's hint and in the
  reconciliation table.

## Consequences

* No single word can be read as "the whole chain is verified". A plan can be
  `checked` + `proven` + `your check`, which is the honest state of the world
  today.
* `stock_weight_kg` is derived in PHP, not in the engine, so plans stored before
  this change still report the right mass: both `SchedulesApi::stockWeightKg()`
  and the workbook fall back to d²/162 per group when the field is missing.
  Verified by a test that strips the field and re-projects the plan.
* The nominal-mass disclaimer stays visible (`d²/162 kg per metre, the figure
  steel is sold on`): this is a commercial estimate, not a weighbridge ticket.
* Cost accepted: three more numbers and a table on the Summary. They earn their
  space — the review asked for exactly them, and the alternative is a report
  that quotes a heavier number than it explains.
* A future "engineering input" check (bar shapes, bending allowances, stock
  list validation against a drawing) would upgrade the third row from
  `not_checked` to a real state; the schema has room for it and no code pretends
  it exists today.

## Alternatives rejected

* **One "verified" badge with a footnote.** The footnote is what got ignored.
* **Only showing the bought mass.** It overstates what the cutting achieves and
  hides the 19.1 kg the customer paid for and cannot use.
* **Only showing the piece mass.** That is the bug the review found: it reads as
  a delivery weight.
* **Computing the masses in the engine and regenerating the fixtures.** The mass
  is a pure function of the verified plan; recomputing it in PHP keeps the
  golden JSON honest and covers already-stored plans.
