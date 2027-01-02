# Documentation index

One map so documentation does not sprawl. Every file below has a single job;
if a new document does not fit a row here, decide where it belongs before
creating it.

## Reading order for a new contributor (human or AI)

1. `README.md` — what the product is, why the approach was chosen
2. `docs/STATUS.md` — **where the project is right now** (always current)
3. `docs/AGENTS.md` — working agreement, invariants, definition of done
4. `docs/TASKS.md` — the only backlog; pick work from here
5. `docs/SYSTEM-DESIGN.md` — how the system works end to end
6. `docs/STRUCTURE.md` — where files go
7. `docs/DATA-MODEL.md`, `docs/API.md` — contracts
8. `docs/TESTING.md` — how to prove it works
9. `docs/ADR/` — why things are the way they are (read before proposing changes)

## The documents

| File | Purpose | Owner / when updated |
|---|---|---|
| `docs/TECHNICAL-PROPOSAL.md` | Why the architecture is what it is: hosting analysis, solver evaluation, go/no-go plan. Revision 6, decision-level document. | Change only when a decision changes; record the change as an ADR first |
| `docs/LARAVEL-UPGRADE.md` | PC-independent Laravel upgrade, small-VPS checks, staging validation and rollback runbook | With P7 runtime, dependency and deployment changes |
| `docs/SYSTEM-DESIGN.md` | How the system works: components, flows, error taxonomy, security, NFRs, invariants | Whenever a component or flow changes |
| `docs/STRUCTURE.md` | Canonical file/folder tree, naming rules, where new code goes | When a directory is added or moved |
| `docs/DATA-MODEL.md` | MariaDB schema, ownership, immutability and provenance rules | With every migration |
| `docs/API.md` | HTTP contract between React/Flutter and PHP; the job/result contract between PHP and Python | With every endpoint or payload change |
| `mobile/README.md` | Online Flutter setup, scope and verification limits | With the mobile client |
| `docs/AGENTS.md` | Working agreement for AI agents: invariants, commands, definition of done, forbidden actions | Rarely; when a hard rule is added |
| `docs/STATUS.md` | Live progress: phase, gate states, done, next, blockers, metrics, session log | **Every work session** |
| `docs/TASKS.md` | Backlog with IDs, acceptance criteria, dependencies | Every session; the only place work is tracked |
| `docs/TESTING.md` | Test strategy, fixtures, performance regression thresholds | When test approach changes |
| `CONTRIBUTING.md` (root) | Setup, standards, commit and PR rules | When tooling or process changes |
| `docs/AUDIT-2026-12-29-cutting-plan.md` | Response to an external audit of the Ø16 plan: what was confirmed, what was corrected, what was fixed and what was deferred | When a review of the output lands |
| `docs/BENCHMARKS.md` | Measured solver results and how to reproduce them | When the solver or instances change |
| `docs/ADR/NNNN-*.md` | Decision records: context, decision, consequences | Append-only; supersede, never edit history |
| `docs/hosting-evidence/` | Raw output of the Phase 0 probe, dated | Once per server change |
| `docs/RESEARCH.md` | Revision 1 background research (market, theory, hosting) | Frozen; superseded for decisions |
| `docs/RESEARCH-spreadsheet-import.md` | Reading thousands of messy schedules: the libraries evaluated (hedgehog, tidysheet, fuzzytable, messytables, SpreadsheetLLM, …), what was adopted and what was deliberately not | Live; updated when a primitive is adopted or rejected |
| `docs/benchmarks/` | Machine-readable benchmark results | When benchmarks are re-run |

### Decision records

| ADR | Decision |
|---|---|
| [0001](ADR/0001-pattern-based-column-generation.md) | Pattern-based column generation as the primary optimiser |
| [0002](ADR/0002-on-demand-cli-no-resident-worker.md) | On-demand Python CLI; no resident worker, queue or Cron |
| [0003](ADR/0003-integer-millimetres.md) | Integer millimetres everywhere |
| [0004](ADR/0004-equality-coverage.md) | Equality coverage — never over-produce a length |
| [0005](ADR/0005-optimality-certification-and-labels.md) | Optimality certified, labelled in three states |
| [0006](ADR/0006-group-by-diameter-and-grade-one-stock.md) | Group by (diameter, grade); one stock length per optimisation |
| [0007](ADR/0007-no-cad-dxf-in-mvp.md) | No CAD/DXF in the MVP |
| [0008](ADR/0008-php-parses-once-python-solves-only.md) | ~~PHP parses once; Python only solves~~ (superseded by 0009) |
| [0009](ADR/0009-python-reads-the-workbook.md) | The Python side reads the workbook; PHP still decides what is true |
| [0010](ADR/0010-workbook-is-a-report.md) | The Excel export is a designed report, not a printed grid |
| [0011](ADR/0011-three-verification-levels.md) | Three verification levels, never one "verified" badge; two masses, two meanings |
| [0012](ADR/0012-cut-the-report-back-to-one-screen.md) | Cut the workbook back to one screen: three blocks and three lines |
| [0013](ADR/0013-one-click-one-solve.md) | One click, one solve: per-schedule lock, 10-minute repeat window |
| [0014](ADR/0014-engine-failures-report-what-failed.md) | Engine failures report what actually failed: `E3001`/`E3003`/`E3004`/`E3005` |
| [0015](ADR/0015-the-printed-plan.md) | The printed plan: one sheet, millimetres first, kilograms alongside, a PDF per plan |
| [0016](ADR/0016-a-pdf-without-dependencies.md) | The app writes the PDF itself — no Dompdf, no Composer |
| [0017](ADR/0017-a-plan-names-what-the-schedule-did-not.md) | A plan names what the schedule did not: no blank grades, one wording, a warning when it matters |
| [0018](ADR/0018-automatic-import-first.md) | Automatic import first: the reader picks the sheet, the tables and the units; uncertainty is a question in the preview, not a mapping form |
| [0019](ADR/0019-read-the-values-when-the-heading-is-not-a-heading.md) | Read the values when the heading is not a heading: a schedule column says what it is twice; inference is announced, subtotals are skipped and named, tables side by side are split |
| [0020](ADR/0020-confidence-questions-and-what-may-not-reach-a-plan.md) | Confidence, questions, and what may not reach a plan: evidence from headings, values, neighbours and structure; anything below high becomes a question; the plan waits; missing values exclude their row; every worksheet is read; repeated bars across sheets are asked about |
| [0022](ADR/0022-a-plan-says-what-it-covers.md) | A plan says what it covers: a block that cannot be read is a question, not a warning; the answer travels; the plan records `coverage`; "proven optimal" is scoped to the pieces read on screen, in the PDF, the workbook and the CSV; a stated heading is judged on its own column |
| [0021](ADR/0021-a-sheet-that-explains-itself.md) | A sheet that explains itself: a sentence with no measurement is a note line, not a bar; a totals row is never a heading; a heading lost by a repeated block is taken from the block above and announced; a question is written about the column, in the sheet's words; one file is one row in history |
| [0023](ADR/0023-a-heading-may-put-words-in-front-of-the-name.md) | A heading may put words in front of the name: "Required Qty" and "Rebar Dia." are the quantity and the diameter, as whole words and never out of a bar of values, a merged band or a number; a value-only row may not take a table from the heading under it; a sentence about subtotals is a note, not a subtotal |
| [0024](ADR/0024-a-misspelt-heading-is-still-a-heading.md) | A misspelt heading is still a heading: a `fuzzy` tier below `contains` reads "Quanity", "Daimeter", "Lenght"; a near-tie between two fields leaves the column unmapped and asks; the typo test never runs on a cell with a number in it |
| [0025](ADR/0025-the-sheets-own-total-is-a-checksum.md) | The sheet's own total is a checksum: counts and lengths are reconciled against the rows read (±0.5 % or ±0.51); weights and prices are `unchecked`, never `disagree`; a mismatch is a warning, not a question, and every export says what the plan covers |
| [0026](ADR/0026-the-app-recognises-its-own-plan.md) | The app recognises its own plan: a workbook with our `Summary`/`Cutting plan`/`Offcuts` sheets is refused by name (`E1010`) instead of being read as a schedule |
| [0027](ADR/0027-one-job-one-screen.md) | One job, one screen: five sidebar sections become one flow of four steps with a progress line and one action per state; the dead placeholder pages are deleted; system status moves off the path of the job |
| [0028](ADR/0028-a-step-replaces-the-step-before-it.md) | A step replaces the step before it: one step on screen, a rail that shows the route, one sticky action bar; the check screen is a readout, not six green cards; advanced mapping starts from what was read; step 4 is *Cutting list* and prints nothing twice |
| [0029](ADR/0029-the-workbook-is-a-dashboard.md) | The workbook is a dashboard: the verdict in the banner, tiles for sections, ink header bands, a stacked *where the steel goes* bar and a bar beside every percentage — drawn with fills and block characters, never with chart parts |
| [0031](ADR/0031-the-bars-are-drawn-and-the-grid-stays-on.md) | The bars are drawn, and the grid stays on: the bar layout is a drawing part with one rectangle per cut (127 shapes, white 1.4 px outlines, 8 px left padding, 15 px bars), not a run of filled cells; gridlines on every sheet because a workbook is a spreadsheet before it is a report. Supersedes ADR-0030 in part |
| [0030](ADR/0030-the-workbook-wears-the-operators-design.md) | The workbook wears the operator's design: one house style read cell by cell from their styled file — four-band header on every sheet, brand tiles and ink header bands, zebra rows inside hairlines, mint KPI tiles, a solid swatch per key line; two typefaces, one palette, no chart parts |

| [0032](ADR/0032-online-flutter-client-before-offline-solving.md) | Online-first Flutter Android API client; no on-device solver or offline cache in the first slice |
| [0033](ADR/0033-shared-account-profile-and-settings.md) | ~~Clerk profile surfaces~~ — historical; current clients are superseded by ADR-0040 |
| [0034](ADR/0034-laravel-13-session-and-passport-authentication.md) | ~~Account-required Fortify/Passport client architecture~~ — historical compatibility context; current guest flows are in ADR-0040 |
| [0035](ADR/0035-email-google-and-recovery-policy.md) | ~~Email/Google account and recovery policy~~ — historical; not required for current guests |
| [0036](ADR/0036-email-signup-and-reset-otp.md) | ~~Email sign-up/reset OTP~~ — historical legacy recovery policy; current guests do not use it |
| [0037](ADR/0037-local-first-deployment-neutral-laravel.md) | ~~Local PC development/testing now~~ — superseded by ADR-0038; retained as history |
| [0038](ADR/0038-pc-independent-hosted-targets.md) | No local-PC prerequisite and hosted-target readiness; its runtime target is superseded by ADR-0041 |
| [0039](ADR/0039-self-contained-composer-small-vps.md) | Commit the real Composer lockfile/vendor tree; Actions prepares dependencies; small VPS starts at 2 vCPU / 2 GB RAM; ADR-0041 sets the current PHP 8.2 runtime |
| [0040](ADR/0040-anonymous-private-workspaces.md) | No sign-in/sign-up/account requirement; private anonymous browser and installed-app workspaces with backend owner isolation |
| [0041](ADR/0041-php-8-2-laravel-12-rollback.md) | Restore the working PHP 8.2 runtime with Laravel 12 and Composer-generated dependencies while preserving later product changes |

Template for a new record: [`ADR/0000-template.md`](ADR/0000-template.md).

## Rules that keep this usable

1. **`STATUS.md` is the only "where are we" file.** No other document may claim
   progress. If a task is done, it moves in `TASKS.md` and is summarised in
   `STATUS.md` in the same session.
2. **`TASKS.md` is the only backlog.** Do not track work in prose documents,
   issues and a TODO list simultaneously.
3. **ADRs are append-only.** To change a decision, write a new ADR that
   supersedes the old one and update the pointer in the old file's header.
4. **Numbers come from files.** Any performance claim in a document must cite a
   JSON file in `docs/benchmarks/` or a line in `docs/hosting-evidence/`.
5. **No decision without a document.** If it changes how the system behaves, it
   gets an ADR; if it changes a contract, it updates `API.md` or `DATA-MODEL.md`
   in the same change.

## Deliberately absent

* A wiki, a Notion mirror, or duplicated docs in another system — one source of
  truth, in the repository, versioned with the code.
* Sprint boards or story points. Work is sized in hours and tracked by ID.
