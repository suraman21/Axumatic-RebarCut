# ADR-0024: A misspelt heading is still a heading

**Status:** accepted
**Date:** 2026-12-28
**Affects:** `optimizer/bbs.py`, `app/Import/{PythonBbsReader,ImportAttention}.php`, `tests/test_bbs.py`, `tests/php/{PythonBbsReaderTest,ImportAttentionTest}.php`

## Context

[ADR-0023](0023-a-heading-may-put-words-in-front-of-the-name.md) taught the reader
that a heading may put words *in front of* the name: "Required Qty" is the
quantity, "Rebar Dia." is the diameter. The next real workbook used the same
vocabulary with the letters in the wrong places:

```
Bar Mark | Daimeter | Cuting Length | Quanity
```

Every one of those columns is unambiguous to a person, and none of them was read.
The reader matched aliases as whole words, so a single transposed vowel dropped
the column — and a dropped required column turns a block into
`table_incomplete`, which is a question the operator should never have been asked
about their own sheet.

The requirement behind the fix is the general one: *thousands of messy files*, in
a second language, typed by hand, by people who are thinking about reinforcement
and not about spelling.

## Decision

A fourth match strength, `fuzzy`, sits below `contains`. A heading the reader does
not know is scored against every field's aliases with `difflib.SequenceMatcher`,
on three readings of the cell:

* the whole heading (`Quanity` → quantity 0.933),
* its longest word of five letters or more (`Rebar Daimeter` → diameter 0.857),
* its letters sorted, which is a transposition test (`Lenght` → length 0.950).

An alias is only a candidate if it has at least four letters (four-letter names
collide with ordinary words), the best ratio must reach **0.86**, and it must beat
the runner-up field by **0.03**.

Two rules make the allowance safe rather than clever:

1. **A contest skips the column.** Two fields fitting the heading about equally
   well means no match at all — the column is left unmapped and becomes a
   question. A guess between two columns is a wrong cutting list; a question costs
   ten seconds. This is the rule that stops "Bar Da" from becoming `bar_mark`
   while it is also `diameter`.
2. **The typo test never runs on a cell that carries a number.** "Ø12" and "6 nos"
   are one letter from nothing; they are bars, and no row of bars is a heading.

A fuzzy heading is *stated* (like `exact`, `prefix` and `contains`): the sheet
named the column, so its own values only have to not contradict it. It is
deliberately **not** treated as more than that — it ranks below `contains` when
columns are chosen, and the preview says which way the reader read the word
("“Daimeter” was read as the diameter, because it is a letter or two from the
name and its values agree"), rather than quietly correcting the operator's sheet.

## Consequences

* `Quanity`, `Quntity`, `Daimeter`, `Bar Da`, `Lenght`, `Cuting Length` are read.
  `Weigth (kg)`, `Unit`, `UOM`, `Supplier`, `Cost` stay unmapped — which matters
  more than the positive cases: a fuzzy tier that accepts everything is worse than
  no tier.
* The wire carries `match: "fuzzy"`; `PythonBbsReader` must know the word, or a
  heading the reader understood arrives at the screen as `assumed` (a lie in the
  other direction).
* A misspelt heading no longer produces a question, so the preview needs no new
  interaction: the note says what happened and the plan proceeds.

## Evidence

`FuzzyHeadingTests` in `tests/test_bbs.py` (misspelt headings read with no
questions; a near-tie does not invent a column; a row of numbers is never a
heading), `PythonBbsReaderTest` (the word survives the pass-through; an unknown
match word becomes `assumed`), `ImportAttentionTest` (the note says "misspelt",
and a column question says which way the word was read).
