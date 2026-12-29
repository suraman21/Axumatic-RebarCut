# ADR-0027: One job, one screen

**Status:** accepted
**Date:** 2026-12-28
**Affects:** `resources/pages/Workspace.tsx`, `resources/pages/Schedules.tsx`, `resources/styles/app.css`, `resources/api/client.ts`; removes `resources/pages/{Optimisations,Plans}.tsx`

## Context

The workspace had five sections in one sidebar — Overview, Schedules,
Optimisations, Cutting plans, Settings — and the operator's verdict on it was
blunt and correct:

> the dashboard is confusing: it has 5 sidebars and some of them are confusing,
> especially the middle 3 are very confusing for new users … the job is only 1, so
> we don't have to make things complicated and fancy — make the final goal come
> first instead of confusing users

An audit of the built product agreed, item by item:

* **Three of the five sections were the same job split into three.** Upload,
  choose a stock length, read the plan: one intention, three pages, each with its
  own empty state telling the operator to go to another page.
* **Two of them were dead ends.** `/app/optimisations` and `/app/plans` rendered
  near-identical placeholders whose primary buttons were disabled and labelled
  "— in build".
* **The Overview answered a question nobody asked.** Four KPI tiles, a
  four-line engine checklist and a "How a run works" explainer — a good page for
  whoever operates the service, on the screen of the person who wants to cut bars.
* **An error had no next step.** `E1003` rendered as a red banner with the code
  and no action, which is the exact failure the standing instruction names: state
  handling must always offer the button that moves you on.

The UX research is unambiguous about why this hurts. *Hick's law*: decision time
grows with the number and complexity of choices. *Choice overload*: more options
make people slower and less satisfied, not better informed. *Occam's razor* and
*progressive disclosure*: the fewest parts that work, with the rest behind a
click. *Serial position*: people remember the first and the last item and lose the
middle — so a five-item sidebar loses exactly the three items that matter.
*Paradox of the active user*: nobody reads the explainer; they click.

## Decision

**One section, one flow, four steps.** The sidebar has a single item, *Cutting
plan*. Under it, the whole job:

| Step | The screen says | The one action |
|---|---|---|
| 1 Schedule | "Where is your schedule?" | the drop zone / *Choose a file* |
| 2 Check | what was read: pieces, metres, tables, the sheet's own totals, and any question with its options | *Confirm and optimise* |
| 3 Plan | "How is the steel bought?" — stock length, kerf, trim, reusable offcut | *Plan 12 m bars* |
| 4 Download | the bar-by-bar plan with its labels and warnings | *Excel*, *PDF*, *CSV*, *Print* |

Rules that keep it honest:

* **The progress line is always visible** (`Schedule · Check · Plan · Download`),
  with the current step marked, so the operator never wonders where they are —
  the failure mode the five-item sidebar created.
* **Every state ends in an action.** The plan state ends in a bar that says the
  plan is stored and offers *New schedule*; an error banner carries the button
  that resolves it (*Try again*, *Back to the check*).
* **The final goal comes first**: the first screen is the drop zone, not a
  dashboard; the last screen is the cutting list and its downloads, not a summary
  of the application's own health.
* **History is a way back, not a competing job**, and it is **one list**, not two.
  *Past schedules* and *Past plans* asked the operator to hold a distinction the
  tool should hold — a schedule is the input, a plan is the output, and a plan
  belongs to exactly one schedule — and two lists of the same jobs read as two
  sets of jobs. The first question they produced was *"what is the difference
  between past schedules and plans?"*, which is the answer: there should not be
  two. **Recent jobs** is one row per schedule — the file, when it arrived, and
  the plan cut from it (*23 bars · 94.6 %*, or *no plan yet → plan this*) — with
  a plan whose schedule has since been cleaned out kept as its own row rather
  than hidden. It is closed by default: a way back, not the job.
* **Nothing was deleted that someone needs.** The engine probe, DSN, limits and
  runtime versions moved to *System status* (`/app/settings`), reached from the
  sidebar foot — for whoever operates the service, not on the path of the job.
* **Old links still work.** `/app/uploads`, `/app/optimisations` and `/app/plans`
  open the flow, because a bookmark to "the plans" means the plans, and the plans
  are here.

## Consequences

* Five navigation items become one. Three placeholder pages become none:
  `Optimisations.tsx` and `Plans.tsx` are deleted, not hidden.
* The progress line, the step headings and the flow action bar are the only new
  markup; `SchedulePreview`, `RunForm`, `PlanView` and `UploadCard` are reused
  unchanged, so no number on any screen is produced by a different code path.
* `check_frontend.py` still proves every class in the markup has a rule; the
  stylesheet gained one section (`21. The one flow`).

## Evidence

`npm run build` (tsc + vite), `python3 tools/check_frontend.py` (0 problems),
`python3 tools/check_docs.py`. The behaviour is the same API calls in the same
order; what changed is which screen asks for them.
