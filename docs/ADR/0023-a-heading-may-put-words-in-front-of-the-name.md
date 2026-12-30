# ADR-0023: A heading may put words in front of the name

**Status:** accepted
**Date:** 2026-12-28
**Affects:** `optimizer/bbs.py`, `app/Import/{ImportAttention,PythonBbsReader}.php`, `tests/test_bbs.py`, `tests/php/{RowValidatorTest,ImportAttentionTest,PythonBbsReaderTest}.php`, `tests/fixtures/bbs/{messy-import-test.xlsx,messy-parsed.json}`

## Context

The workbook behind [ADR-0022](0022-a-plan-says-what-it-covers.md) arrived, and
it was not the shape the report had been reconstructed from. The real file reads:

```
Mark / Ref | Rebar Dia. | Cut Length / Required Length | Required Qty | UOM | Remarks
...
Bar mark   | Bar dia    | Length                       | Quantity     | Unit | Site note
SUB TOTAL  | Ø12        | ...                          | 76 pcs
GRAND TOTAL                        ...                  | 104 pcs
```

The automatic import read **28 pieces of 104** from it — and this time no block
had lost a heading. The reader knew `dia`, `length` and `qty`, but only as the
*first* word of a heading:

- `Rebar Dia.` — "dia" with a qualifier in front: not matched
- `Required Qty` — "qty" with a qualifier in front: not matched

so the first block was judged to have a diameter and a length but **no quantity**,
put aside as unreadable, and the second block — which happens to word its headings
plainly — was planned as if it were the schedule. 104 pieces of steel, 185.8 m of
it Ø12, quietly outside the plan. `table_incomplete` had done its job (it raised a
question rather than lying), which is exactly how the defect was found, but a
question about a heading the reader *should* have understood is a question the
operator should never have been asked.

The operator's framing of the requirement is the one that matters here:

> this is just one file from thousands of users and more thousands of messy files

So the fix cannot be two more aliases. It has to be the rule that headings are
written in prose, by people, in a hurry, in a second language: the field's name
appears **somewhere** in the heading, with words around it.

## Decision

A heading is recognised at three strengths, strongest first.

| Strength | Meaning | Example |
|---|---|---|
| `exact` | the heading *is* the field's name | `Quantity`, `Dia (mm)` |
| `prefix` | it starts with the name | `Quantity (nos)`, `Cut Length / Required Length` |
| `contains` | the name appears as whole words inside it | `Required Qty`, `Rebar Dia.`, `Total Cutting Length`, `Cumulative No. of Bars` |

The new tier is deliberately narrow, because the same allowance that reads
`Required Qty` can turn a bar into a heading:

1. **Whole words only.** ` qty ` inside ` required qty ` — never `qty` inside
   `qtybook`.
2. **At least three letters.** One- and two-letter aliases (`l` for length, `no`
   for a count) stay out of this tier: inside another word's neighbourhood they
   mean nothing.
3. **No digits in the cell.** `Ø12 … 6 nos` names a diameter and a count, and it
   is a bar. A heading does not carry an amount.
4. **Never in a glued heading.** Where a merged band sits over the column titles
   (`FOUNDATION WORKS` over `Bar Mark | Dia | …`), forward-filling the band
   produces `foundation works bar mark`. That is a group title, not a column name,
   so in the glued reading only `exact` and `prefix` count. The band is still
   read, from the sub-heading alone, which is the reading
   [ADR-0019](0019-read-the-values-when-the-heading-is-not-a-heading.md) already
   established.
5. **The values still have to agree.** `contains` is `stated`, so its column is
   judged on its own values as a named column is — but a column whose values
   contradict the heading keeps `medium` confidence and stays a question
   ([ADR-0020](0020-confidence-questions-and-what-may-not-reach-a-plan.md)).

Two smaller decisions came with it, both about the same file:

- **A row that only fits the values below it may not take a table from the
  heading printed under it.** The title line "ALL REINFORCEMENT QUANTITIES ARE PER
  ONE FOOTING" now matches `member_ref` ("footing") and had its diameter and
  length inferred, which was enough to make it a *table start* — ahead of the real
  heading two rows below, which it then swallowed as data. `detect_tables` keeps
  looking up to four rows past a candidate that names no required column, and
  takes the strongest one it finds.
- **A sentence about subtotals is a note, not a subtotal.** The legend line
  "Subtotal and grand-total lines are included." began with "Subtotal", was under
  the six-word and 48-character limits, and so the sheet's own explanation was
  listed as the sheet's arithmetic. A label now ends with a number, a unit or a
  bracket; a clause has a verb in it (or a full stop) and is prose.

## Alternatives rejected

- **Two more aliases (`required qty`, `rebar dia`).** Rejected: it fixes this file
  and leaves `Total Qty`, `Steel Bar Diameter`, `Cumulative No. of Bars`, `Quant.`
  and the next thousand files exactly where they were. It also adds an alias per
  phrasing, forever.
- **Substring matching anywhere.** Rejected: `qty` inside `qtybook`, `size` inside
  `oversize`, `no` inside `note` — the tiers above exist to keep the allowance
  from becoming a licence.
- **Read the whole heading row with fuzzy matching (edit distance).** Rejected
  for now: a distance threshold has to be tuned per language, and a wrong silent
  match is worse than a question. The three tiers plus value agreement cover the
  wording; fuzzy matching is a later step if the questions show it is needed.
- **Let `contains` mean "guess, then ask".** Rejected: the sheet named the
  column. Asking the operator to confirm their own heading — "is `Required Qty`
  your quantity?" — teaches them to click through questions, which is how the
  104-vs-28 defect survived in the first place.
- **Count `contains` as weaker than `prefix` for the plan.** Rejected: strength is
  a ranking for which column wins when two compete; every tier that is `stated`
  is judged by its own values, and a contradictory column is a question whatever
  tier it came from.

## Consequences

- `match` gains `contains`, which is a wire value: `PythonBbsReader` validates
  against a list, `ImportAttention` counts it as a *named* heading ("The heading
  ‘Required Qty’ says this is the quantity") rather than a guess, and the fallback
  wording for an unknown heading is unchanged. A missing entry in either PHP list
  degrades silently — one to `assumed`, the other to "not a name the reader knew"
  — so both are pinned by tests.
- The preview's `columns_interpreted` note now says the headings *"name the
  columns, with words around the name the reader had to see past"* when nothing
  was inferred from values, instead of the older "not spelled the usual way, but
  the values fit", which was no longer true.
- A skipped-rows sentence that lists four note lines out of five now says "and 1
  more": the count in the title is every line, so the detail may not silently stop
  at four.
- The operator's workbook is committed as
  `tests/fixtures/bbs/messy-import-test.xlsx` with the reader's output beside it
  (`messy-parsed.json`). `RealMessyWorkbookTests` pins **4 rows / 104 pieces /
  261 180 mm / 0 questions / 0 blocks unread**, Ø12 76 (185.8 m) and Ø16 28
  (75.38 m), three units in one column (`2.35 m`, `2,950 mm`, `243.5 cm`), counts
  written with their unit (`12 pcs`, `16 No.`), and the plan at **23 bars, 94.63 %,
  every group `PROVEN_OPTIMAL`** — the operator's own take-off, from the automatic
  path. `RowValidatorTest` does the same through PHP on the recorded payload.
- `HeadingWordingTests` pins the allowance in both directions: the phrasings that
  must be understood, and the bar of values and the merged band that must not.
- Still open, deliberately: a heading that is only an abbreviation the list does
  not carry (`Quant.` is now an alias, `Qnt` is not), and a values-only sheet whose
  diameter alternative can name the quantity column (TASKS P4). Both end in a
  question, which is the outcome this ADR is allowed to leave on the table.
