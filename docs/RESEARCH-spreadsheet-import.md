# Research: reading thousands of messy schedules

**Status:** findings, and what was adopted
**Date:** 2026-12-28
**Related:** [ADR-0018](ADR/0018-automatic-import-first.md) (automatic import first),
[ADR-0019](ADR/0019-read-the-values-when-the-heading-is-not-a-heading.md),
[ADR-0023](ADR/0023-a-heading-may-put-words-in-front-of-the-name.md),
[ADR-0024](ADR/0024-a-misspelt-heading-is-still-a-heading.md),
[ADR-0025](ADR/0025-the-sheets-own-total-is-a-checksum.md),
[ADR-0026](ADR/0026-the-app-recognises-its-own-plan.md)

## Why this document exists

The requirement is not "read this workbook". It is:

> this is just one file from thousands of users and more thousands of messy files

Two workbooks passing is not evidence of anything. So the question this document
answers is: **what is known, outside this repository, about reading arbitrary
spreadsheets, and which of it should change the reader?** Every claim below ends
in either *adopted* (with the code and the test that prove it), *not adopted*
(with the reason), or *watched* (a real idea we are not ready to carry).

## 1. What the problem actually is

A bar bending schedule is a **hand-maintained table**, typed by a quantity
surveyor or a detailer, in Excel, in a hurry, usually in a second language. The
literature on this calls the resulting artefacts *non-relational spreadsheets*:
the table is implied by layout — blank rows, merged title bands, blocks that
repeat their headings, subtotals inside the data, notes printed under the table,
numbers stored as text. Nobody declares where the table is. That is exactly the
situation, and it is why reading cannot be "parse the sheet", only "find the
table, then read it".

Three independent research directions have looked at this, and all three converge
on the same decomposition:

1. **Detect regions** (which cells are one table, which are a title, which are
   junk) — hedgehog's "connected cells", `messytables`' islands, Docling /
   Livathinos *et al.* 2025 segmentation.
2. **Label cells** (header, header depth 1-3, data, group, total, note, junk) —
   hedgehog, and the cell-role annotation paper (arXiv 2609.20732, 13 classes).
3. **Reconcile arithmetic** (do the rows add up to the totals the sheet prints?) —
   hedgehog's totals verification; 668 029 totals checked across 365 real files,
   4 132 of which did not add up.

That decomposition matches what `optimizer/bbs.py` already does (`detect_tables`,
`table_bounds`, `_is_label`/`_note_rows`/`_summary_rows`), which is reassuring:
the reader was rebuilt the way the research says it should be. The gap was in
step 3 — nothing checked the totals — and in the *tolerance* of step 1, which
knew a heading only if it was spelled the way the code spells it.

## 2. The libraries, evaluated

| Candidate | Language | What it does well | Verdict |
|---|---|---|---|
| [hedgehog](https://github.com/05vukasin/hedgehog) (`hedgehog-sheets`) | Rust | Cell-role labelling (title / header / data / group / total / note), merged-cell filling, multi-row header flattening, "connected cells" region detection, **and totals re-verification with a report**. Baseline F1 17.3 on DECO's table-span task from structure alone (17.3 → 75.1 with a learned model). | **Watched.** Best-in-class philosophy match, but not on PyPI (needs `--find-links`), Rust toolchain per platform, and our deployment is `python -m optimizer.bbs` with stdlib + openpyxl only (ADR-0009). Adopted its two strongest ideas (see §3) in Python. |
| [tidysheet](https://github.com/Yalakala-Naveen/tidysheet) (`tidyexcel`) | Python | Deterministic heuristics: header search in the first 50 rows, ≤3-row header blocks, merged-cell fill, totals/footnote detection, numbers-stored-as-text, and a **report object listing every fix with the original row numbers**. | **Watched**, idea adopted. Too new and too heuristic-fragile to depend on, but its *report* is precisely our "nothing changed silently" rule: every fix carries the row it happened on. Our `skipped[]`, `duplicates` and `notes[]` already carry `source_row`; the totals figures now do too. |
| [fuzzytable](https://github.com/chukinas/fuzzytable) | Python | Fuzzy header matching by field name. | **Not adopted.** Python 3.6-era, last release 2019, and its matcher is the wrong shape: it scores whole headings against names, without the guard that makes a guess safe (a near-tie must be a question, not a choice). We implemented the idea with `difflib` and a contest rule. |
| [messytables](https://github.com/okfn/messytables) | Python | CSV/XLS "islands": detect data regions, type inference per column. | **Not adopted.** Superseded by its authors in favour of `tabulator`; no xlsx reading of consequence; its type guessing is the opposite of our "a wrong number is worse than a question". |
| [tabularix](https://github.com/pcasteran/tabularix), [xlclean](https://github.com/Blkphxenix/xlclean), [u077-excel-normalizer](https://github.com/Trysac/u077-excel-normalizer) | Python | Merged-range flattening, island detection, zip-bomb limits, CSV-injection escaping on write. | **Not adopted**, but the security notes are recorded: we already cap upload size (10 MB, `E1002`) and we must never write a cell that starts with `=`, `+`, `-`, `@` from imported text (`app/Spreadsheet/CuttingPlanWorkbook` writes plan data, not imported text — checked). |
| [SpreadsheetLLM / SheetCompressor](https://arxiv.org/abs/2407.09025) | research | Structural-anchor compression: keeps ~97 % of table boundaries while dropping ~75 % of cells; inverted-index encoding of formats; fine-tuned GPT-4 reaches 78.9 F1 on table detection vs 66.6 for TableSense-CNN. | **Watched.** Only relevant if a model is ever put in the loop. The compression technique is the useful half: it is how you would send a big sheet to a model without sending the sheet. |
| Quantiphi sheet-representation study (DECO) | research | Same model, different serialisations: **HTML beats Markdown, and both beat PDF**, for table-span detection (Claude single-table P/R ≈ 0.84; multi-table collapses to ≈ 0.5); rendered PDF is near-useless (0.15). | **Adopted as a rule, not as code:** if an LLM fallback is ever added, it receives an annotated HTML grid with source coordinates — never a rendered page, never a flattened blob. |
| [LlamaIndex spreadsheet agent](https://docs.llamaindex.ai) | blog | RL-based structure parsing + tool use: 96.1 % (GPT-4.1) / 95.1 % (GPT-4o) vs 75.3 / 66.8 for a code-interpreter baseline; human ≈ 90 %. No OSS release. | **Watched.** Directional proof that structure-first parsing is the win — not that a model is required. Note the human ceiling: a model at 96 % is still below "always right", which for a cutting list is not enough on its own. |
| Unsiloed (parsing Excel for LLMs) | blog | A *structure map* (tables, headings, notes with source rectangles) beats a single flattened table for downstream use. | **Adopted as design:** our payload keeps `tables[]`, `skipped[]`, `tables_incomplete[]` and per-row `source_row`, so every object points back at the cells it came from. |

## 3. What was adopted, and the evidence it holds

### 3.1 The sheet's own totals are a checksum (ADR-0025)

The single highest-value idea in the research, and the one the reader was
missing. Every row can validate perfectly while a *block was never read*: there
is no bad row, only a missing one. The sheet usually prints its own total, so it
can be compared with what we counted.

Adopted with three deliberate limits:

* only **counts and lengths** are compared (±0.5 % or ±0.51 mm). A total in
  kilograms, money or square metres is `unchecked`, never `disagree` — a weight
  is not a wrong count, and accusing the operator of one is worse than silence.
* a figure that cannot be a count of these pieces (more than 5× the pieces read,
  or not whole) is `unchecked`.
* when the same bar is read from two worksheets, the check is suppressed
  (`agree: null` + a `note`): a de-duplicated import legitimately holds fewer
  pieces than the sheets add up to.

`agree: null` (nothing checkable) is kept distinct from `false` everywhere —
payload, preview card, plan `coverage`, and the sentence the PDF prints.

Evidence: `TotalsChecksumTests` (agree / disagree-by-count / weight-is-not-a-wrong-count /
stale-number-is-not-a-mistake / fixture-level), `PythonBbsReaderTest`, `ImportAttentionTest`,
`PlanTextTest`, `SchedulesApiTest`, and the real workbook: Ø12 76 + Ø16 28 = 104 pcs,
3 totals checked, all agree.

### 3.2 A misspelt heading is still a heading (ADR-0024)

"Quanity", "Daimeter", "Lenght", "Bar Da", "Cutng Lenth" — this is how schedules
are typed. A tier below `contains` scores the heading against the field's names
and accepts at ratio ≥ 0.86 when the name has ≥ 4 letters, with two rules that
make it safe rather than clever:

* **a contest skips the column.** If a second field fits within 0.03 of the best,
  the column stays unmapped and becomes a question. A guess between two columns
  is a wrong plan; a question costs ten seconds.
* **the typo test never runs on a cell with a number in it.** "Ø12 · 6 nos" is a
  bar, not a heading.

Evidence: `FuzzyHeadingTests` (misspelt headings read; a near-tie is not a guess;
numbers stay out of the typo test), plus the pass-through tests in PHP (a match
word the wire does not know becomes `assumed`, never silently "exact").

### 3.3 The app recognises its own output (ADR-0026)

A cutting plan we exported lands in the same download folder as the schedules it
came from, with the same extension. Reading one as a schedule produced "could not
find a header row" — true, useless, and frightening. Two sheets of
`Summary`/`Cutting plan`/`Offcuts`, or two telltales in the first lines, is enough
to answer with the sentence the operator needs: *this is a cutting plan, upload the
schedule it was made from* (`E1010`).

## 4. What was not adopted, and why

* **A model in the loop as the primary reader.** Cutting a schedule wrongly is a
  structural failure with a real cost; a reader that is right 96 % of the time
  and *confident* about it is worse than a reader that is right 90 % and asks.
  It is also unauditable: "the model said so" is not a review finding.
* **A drop-in library** (hedgehog, tidysheet, fuzzytable, messytables). Each would
  add a toolchain or a maintenance liability for a fraction of what we already
  have, and our constraints are unusually tight on purpose: stdlib + openpyxl, no
  Composer, no resident worker (ADR-0002, ADR-0009). The *ideas* were portable;
  the *dependencies* are not worth their cost.
* **Lowering the confidence rules to reduce questions.** Tempting, since every
  question looks like friction. It is the one trade this project must not make
  (ADR-0020): a silently chosen unit or column produces a plausible-looking wrong
  cutting list, which is the worst artefact this tool can produce.

## 5. What is next (watched, in priority order)

1. **Connected-cell region detection.** hedgehog's baseline is the cleanest
   description of "this block of cells is one table" that exists. Our
   `detect_tables` uses heading-led windows (`WEAK_WINDOW = 4`); a denser method
   would help schedules that have no repeated heading row at all — the shape most
   likely to defeat us next.
2. **Multi-row header flattening with depth.** We handle a two-row merged band
   ("Bar | Cutting" over "Mark | Dia | Length"); a three-deep header (storey /
   member / bars) is not modelled. Cell-role work (header depth 1-3) is the
   reference.
3. **Group rows as a column.** A schedule that prints "FOOTING F2" once and then
   bars underneath belongs to F2 — reading the group row as a value (not just as
   a heading) would recover the member reference for every bar under it.
4. **Numbers stored as text with locale.** `1.850,50` and `1,850.50` both exist.
   We coerce the common forms; a locale-aware pass (with the value shown as read)
   is the honest next step.
5. **A fix report in the UI.** The research is unanimous: the report of what was
   repaired, row by row, is what makes a reader trustworthy. Our `skipped[]`,
   `skipped.note`, `totals.figures` and `duplicates` already carry `source_row`;
   the preview shows them in lists, not yet as a single "what we changed" ledger.

## 6. How to keep this honest

* The fixtures in `tests/fixtures/bbs/` are two workbooks. Two is not thousands.
  Every real file that breaks the reader gets a minimal reproduction added there
  (P1-13), and the reader is changed only when the reproduction is in the suite.
* The invariants that must not move: nothing changed silently, a question instead
  of a guess, a partial plan is never called optimal, and every number points at
  the cell it came from.
