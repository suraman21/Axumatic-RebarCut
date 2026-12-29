# ADR-0028: A step replaces the step before it

**Status:** accepted
**Date:** 2026-12-29
**Affects:** `resources/pages/{Workspace,Schedules}.tsx`, `resources/components/{RunForm,MappingForm,SchedulePreview}.tsx`, `resources/styles/app.css`, `app/Import/{PythonBbsReader,ImportAttention}.php`
**Follows:** [ADR-0027](0027-one-job-one-screen.md)

## Context

ADR-0027 collapsed five sections into one flow and the operator used it, then
sent seven notes back. Six of them were about the same screen and one — the
seventh — about the workbook:

> 1. advanced column mapping have to set the current automatically mapped columns
> instead of making the user start from scratch
> 2. when the upload finished in check tab these are a little confusing … they
> take a lot of space and also they confuse the user
> 3. the sidebar now feels empty … instead of making a sidebar for only 1 tab
> 4. when a user click a button the next thing have to be a pop up/modal or a
> screen instead of being expanded in the bottom … easy to miss
> 5. in the 4th tab in the download one the name itself is not good … it repeats
> two informations
> 6. some action buttons can be in the side or somewhere they can be visible and
> easily accessable always instead of making them in the bottom

Read together they are one defect: **the flow knew where it was and did not say
so.** The step header was a row of pills, the next step rendered *below* the
current one (so "Confirm and optimise" appeared to do nothing), the history lived
under everything, and the only thing in the sidebar was a single link.

## Decision

**One step on screen, a rail that shows the route, and a bar that holds the
action.**

* **The rail is the job.** Brand → *New job* → the four steps (*Schedule, Check,
  Plan, Cutting list*) → status and *System status*. A sidebar with one tab is a
  menu with nothing in it; a vertical stepper is a map with one route on it, and
  it answers "where am I?" without being read on every screen. Finished steps are
  ticked and clickable, so going back is a click, not a lost place.
* **The next step replaces this one.** `stage` is a single value; the content
  area renders exactly one step. Clicking *Continue to the steel* cannot open
  something underneath, because there is nowhere underneath.
* **One action bar, always visible** (`.work-bar`, sticky at the foot of the
  workspace): back one step on the left of the actions, the step's own primary
  button on the right — *Continue to the steel*, *Plan 12 m bars*, *New job*. The
  run form's action is registered into it (`RunForm::onAction`) rather than drawn
  twice, so there is exactly one button that starts a plan.
* **The check screen is a readout, not a wall.** Six tall green cards became one
  strip — rows · pieces · metres · tables · *the sheet's totals add up* — and the
  statements that needed no decision moved into a collapsed list. Only a warning
  or a question keeps a card. A fact you glance at is not a paragraph you read.
* **Step 4 is called *Cutting list***, because that is the artefact the operator
  takes away. The plan screen no longer prints the same summary twice: the band
  above `PlanView` is gone and the plan's own answer box is the one that stays.
* **Advanced mapping starts from what was read.** The dropdowns open pre-set from
  the columns the reader recognised (plus any answers already given), marked, so
  changing one column is one change.

### The bug the sixth note found

The check screen said **"0 totals checked against the sheet — the rows in this
import add up to the totals the sheet prints."** Both halves cannot be true. The
reader emitted `checked: 3` and three figures; `PythonBbsReader::attention()`
sanitises every attention item against a whitelist of keys and `checked` and
`figures` were not on it, so PHP received neither and `ImportAttention` counted
zero figures while keeping the sentence that assumes agreement.

Fixed on both sides: the pass-through carries the count and the figures, and a
totals note with nothing checked says *"No total on this sheet could be checked"*
— a note may only claim what it can show.

## Consequences

* The workspace has one navigation entry, four steps, one action bar, and no
  presentation of the same fact twice on one screen.
* `SchedulePreview` no longer draws a confirm button (the bar does); `Schedules`
  no longer owns history (the job list does); `MappingForm` takes an
  `initialMapping`; `RunForm` takes `inlineAction` / `onAction`.
* The rail is the only chrome that repeats between steps, and it is four short
  lines.

## Evidence

`tsc --noEmit`, `npm run build`, `tools/check_frontend.py` (0 problems);
`PythonBbsReaderTest` (the count and the figures survive the pass-through) and
`ImportAttentionTest` (a note with no count claims nothing) for the bug; PHP
suite 273 tests / 1 916 assertions, 0 failures.
