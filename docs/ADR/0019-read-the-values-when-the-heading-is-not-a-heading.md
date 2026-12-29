# ADR-0019: Read the values when the heading is not a heading

**Status:** accepted
**Date:** 2026-12-28
**Affects:** `optimizer/bbs.py`, `app/Import/{PythonBbsReader,ImportPreview,ImportAttention,RowValidator}.php`, `resources/api/client.ts`, `resources/components/SchedulePreview.tsx`

## Context

A workbook came back from the engineer who owns it with a written verdict: the
import was "partially correct". His sheet held two tables. The first table was
headed

```
Item | Mark | Cutting Length | Remarks
Ø12  | A1   | 2 350 mm       | 64
D12  | A2   | 2 950 mm       | 12
SUB TOTAL                    76
```

and the import read the cutting lengths, threw away the diameters and the
quantities, counted the `SUB TOTAL` row as an error, and reported 28 pieces and
75.38 m where the sheet says **104 pieces and 261.18 m**. Table two — with real
headings — imported fine.

The cause was structural, not a missing alias. `_match_columns()` matches
**headings against a dictionary of names**. `Item` was in the dictionary (as a
member reference), `Remarks` was in the dictionary (as notes), and nothing in the
dictionary could know that the cells under them are bar diameters and counts. Even
a perfect alias list would only move the boundary: the next workbook writes
`Size`, `Col 3`, `بر`, `Ø12/Dia`, or a merged heading over three columns. Aliases
enumerate the past; the user asked for **"any kind of excel, not some of them
only"**.

Two further faults were found while reproducing the verdict:

- A worksheet with **two tables side by side** maps the left block's headings and
  merges the right block's cells into the same rows — the same class of bug at a
  different axis.
- Rows that are not bars at all — a caption inside the table, a subtotal — were
  read as data and then reported as "3 fields empty", which is where the
  reported "attention count" noise came from.

## Decision

**A schedule column says what it is twice: once in its heading, and once in the
values below it. When the heading is not a heading the reader knows, read the
values — and say that it did.**

Concretely:

1. **Evidence functions, not words.** `_diameter_evidence`, `_length_evidence`
   and `_quantity_evidence` each judge a column of cells and return a score from
   0 to ~2.5. `Ø12`/`D12`/`T16` score higher than bare `12`; a column of stock
   sizes scores higher than a column of arbitrary numbers; a **constant** column
   (a spacing of `150`) and a column of grades (`B500BWR`) score zero, because a
   count is never the same in every row and `500` inside `B500BWR` is not a
   count. A stated unit (`2 350 mm`, `1.80 m`) beats a bare number.
2. **Only for the three fields an import cannot do without** — diameter, cutting
   length, quantity — and only from a column with **at least two** supporting
   values and a score above a per-field threshold.
3. **The values may contradict a heading.** A `Qty` column full of `2 350 mm`
   loses the mapping (most cells disagree), and the field is looked for
   elsewhere. One stray note under a column is not a contradiction.
4. **A required field may take a column from an optional one** (`Item` →
   member_ref, `Remarks` → notes) when the optional field has no positive
   evidence of its own. A required column the workbook obviously contains beats
   an optional label the reader merely recognised.
5. **Inference completes a heading, it never invents a table.** A row must have
   at least one required field recognised *by a heading* to be a header at all,
   which is what stops a title row ("ALL QUANTITIES PER FOOTING") from becoming
   one — its cells sit above data too.
6. **Every inference is announced.** `columns[field].match = "inferred"` and an
   `attention` note (`columns_interpreted`, `severity: "info"`) say which heading
   the reading came from and why. The preview prints "Read from the values, not
   the heading “Item”" against the field, and the advanced mapping form still
   overrides it.
7. **Each table is judged on its own headings.** A worksheet may hold a complete
   schedule and a half-written block. Every complete table is imported; an
   incomplete one is *named* (`tables_incomplete`, `table_incomplete` note) and
   skipped, never guessed at and never turned into error rows.
8. **Tables side by side are split, not merged.** A repeated required heading on
   one row starts a new block (`segment`); rows that carry nothing for a block are
   not that block's rows.
9. **Subtotal rows are skipped arithmetic, and are named as skipped** (`skipped`
   with `label`, `source_row`, `value`; `summary_rows_skipped`, `severity:
   "info"`). Attention items now carry a **severity**: `info` explains how the
   file was read, `action` is something a human must resolve, and
   `stats.questions` counts only the latter.

## Alternatives considered

- **Extend the alias list** (`item`, `size`, `col 3`, …). Rejected: unbounded,
  and wrong in principle — an alias is a claim about a word, while the evidence
  is a claim about the data.
- **Refuse the file and open the mapping form.** Rejected by the standing
  instruction (*automatic import first*), and it does not answer the verdict:
  the reader read the lengths and silently lost the rest, so the operator had no
  reason to open the form.
- **Accept any column with any number in it.** Rejected: it would import totals
  as cutting lengths and spacings as quantities, which is worse than refusing.
  The thresholds and the constant/stock-size rules are what keep it honest.
- **Treat a heading-less block as a table.** Not done. A worksheet whose first
  data row is above every heading is still refused with `no_header`, because
  there is no row to anchor the table to.

## Consequences

- The reported workbook now imports **4 rows, 104 pieces, 261 180 mm**, with
  **0 questions**; Ø12 76 pcs / 185.80 m and Ø16 28 pcs / 75.38 m, which is the
  owner's own arithmetic. The two `TOTAL` rows are listed as skipped, not as
  errors.
- The reader is more forgiving, so it must also be more explicit: anything it
  inferred is visible in the payload, in the preview chips and in the notes. A
  wrong inference is correctable in one click rather than hidden inside a total.
- New failure surface: a column that is genuinely ambiguous can now be claimed by
  the wrong required field. The evidence thresholds are deliberately conservative
  (a count must be small and vary; a diameter must be a stock size or carry a
  prefix), and `tests/test_bbs.py::ValueReadingTests` pins both directions —
  what must be read, and what must not be.
- The reader still has one table-level `length_unit` decision; per-cell units
  continue to win over it (ADR-0018).
