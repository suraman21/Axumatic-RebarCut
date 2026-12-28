# Working agreement for AI agents (and humans who work like them)

This file exists so any agent — Claude, GPT, Copilot, a future teammate — can
pick up this repository without re-litigating decisions or breaking the
properties that make the product trustworthy.

**Read in this order before touching anything:**

1. `README.md` (what and why)
2. `docs/STATUS.md` (where we are, what is blocked)
3. this file (rules)
4. `docs/TASKS.md` (pick work by ID)
5. the specific design doc for your area (`SYSTEM-DESIGN.md`, `API.md`, `DATA-MODEL.md`)

If a decision you need is not in an ADR, **stop and ask** — do not invent
architecture in code.

---

## 1. Hard invariants (never break, never argue with)

Full definitions: `SYSTEM-DESIGN.md` §14. Summary of what will get a change
rejected:

| # | Invariant | Test that guards it |
|---|---|---|
| I1 | Waste accounting reconciles exactly to stock consumed | `test_solver.TestAccounting` |
| I2 | No over- or under-production of any scheduled length | `test_solver.TestAccounting.test_demand_exactly_satisfied` |
| I3 | Reusable offcut, scrap, kerf, trim stay four separate figures | report tests (Phase 3) |
| I4 | `PROVEN_OPTIMAL` only with a certificate | `tools/validate.py` |
| I5 | Gap = `(bars − ceil(lp)) / bars` | solver + API validation |
| I6 | Imported lengths are never recalculated | import path review |
| I7 | Every cut traces to a source row and bar mark | DB integrity queries |
| I8 | Diameters and grades never mixed in a group or bar | group key review |
| I9 | Integer millimetres everywhere | schema + payload validation |
| I10 | Stored optimisations are immutable | no UPDATE path |
| I11 | No optimisation logic in the browser | code review |
| I12 | No resident service, daemon, Cron or listening port in MVP | ADR-0002 |

Violating I4 or I2 is a correctness bug that reaches a customer's cutting list.
Treat both as severity-1.

---

## 1b. Environment rules (non-negotiable)

Development and testing happen on the **user's Windows PC**. The agent cannot
reach it. That produces three hard rules:

1. **Never claim a test passed that you did not execute.** The verification
   matrix in `docs/LOCAL-SETUP.md` §8 and `docs/STATUS.md` §4 says what the
   sandbox can and cannot run. PhpSpreadsheet, MySQL, Composer, npm and
   PowerShell are *not* runnable there — write "implemented, unverified here;
   run `scripts\test.ps1`", never "tests pass".
2. **No Docker, no WSL requirement, no daemon, no service** to make local
   development "easier" (ADR-0002). The local stack is: native PHP, a Python
   venv, Node, MariaDB/MySQL. Anything else is scope creep.
3. **The PC is not a server.** Local runs prove the code works; they never prove
   cPanel compatibility (`disable_functions`, LVE limits, request timeouts).
   Hosting gates stay deferred until a server exists.

Every new PHP file whose logic allows it gets an assertion in
`tests/php/run.php` (no extensions required), so the agent can actually execute
it in the wasm PHP harness and the user can re-run the same file natively.

## 2. Commands you will actually run

```bash
# Python engine (the only thing that needs a venv today)
python3 -m venv .venv
.venv/bin/pip install --only-binary=:all: -r requirements.txt
.venv/bin/python -m unittest discover -s tests -v      # must be green
.venv/bin/python tools/validate.py --trials 200 --seed 11   # must be 0 failures
.venv/bin/python tools/benchmark.py --instances M,L --repeat 1

# the contract PHP will call
.venv/bin/python -m optimizer.cli --job examples/job-example.json --out /tmp/r.json

# PHP logic tests — no Composer, no extensions
php tests/php/run.php

# Front end: strict TypeScript + Vite bundle into public/assets/
npm install
npm run typecheck      # tsc --noEmit, strict, noUncheckedIndexedAccess
npm run build          # what scripts\test.ps1 runs

# documentation sanity (broken links, missing required docs, unclosed diagrams)
python3 tools/check_docs.py

# hosting probe (on the server only)
#   upload tools/hosting_check.{php,py}, open ?token=…&bench=1&long=1, delete after
```

Python-only work needs no PHP, no Node, no database. Keep it that way: it is the
fastest feedback loop in the project.

---

## 3. Definition of done

A task is done when **all** of these are true, not when the code runs:

- [ ] Behaviour matches the task's acceptance criteria, verifiably.
- [ ] Tests added or updated; the full suite passes.
- [ ] If the solver changed: `tools/validate.py` shows 0 failures and the
      benchmark numbers are recorded in `docs/benchmarks/` and summarised in
      `docs/BENCHMARKS.md`.
- [ ] If a contract changed: `docs/API.md` or `docs/DATA-MODEL.md` updated in the
      same change.
- [ ] If a decision changed: a new ADR written, superseding the old one.
- [ ] `docs/TASKS.md` task marked done with the commit reference.
- [ ] `docs/STATUS.md` session log appended (one or two lines) and the
      done/next/blocked lists updated.
- [ ] No secrets, no `storage/` contents, no generated assets in the diff.

---

## 4. Forbidden actions

1. **Do not claim optimality without a certificate.** No UI text, export line, or
   log message may say "optimal" for a `BEST_FOUND` or `FEASIBLE` result.
2. **Do not add a worker, daemon, queue, Cron job, Passenger app or Flask server**
   to the MVP (ADR-0002). If a solve cannot fit a request, the answer is a
   measured constraint plus an escalation proposal — not silent infrastructure.
3. **Do not use piece-to-bin assignment as the primary optimiser** (ADR-0001).
   Benchmark evidence is in `docs/benchmarks/baseline-vs-mip.json`.
4. **Do not merge the four waste categories** into one percentage (I3).
5. **Do not recalculate lengths** from shape dimensions (I6).
6. **Do not edit an applied migration** or an existing ADR — append instead.
7. **Do not shell out with a string.** `proc_open` with an argv array only.
8. **Do not put user-supplied text into a path**, command, or SQL string.
9. **Do not introduce a dependency** without checking: free licence, mature,
   prebuilt for shared hosting (no compiler), small.
10. **Do not restate the research** in new documents. Link to
    `TECHNICAL-PROPOSAL.md` and `BENCHMARKS.md`; numbers live in JSON files.
11. **Do not invent product data in the UI.** No fake customers, testimonials,
    metrics or plan usage. Empty states say "no data yet" and name the missing
    feature; numbers shown to a user come from an API response or from
    `docs/benchmarks/*.json`, and a benchmark must say which run it came from.
12. **Do not add a front-end framework on top of React, or a second styling
    system.** One bundle, one stylesheet with design tokens
    (`resources/styles/app.css`), no CSS-in-JS, no CDN fonts or icons. Marketing
    claims must be sentences the repository can support: "proven optimal" only
    for results labelled `PROVEN_OPTIMAL`, hosting compatibility never claimed
    before the target server is probed.

---

## 5. Progress protocol (how to leave the repo legible)

Two files carry state; nothing else does.

**`docs/STATUS.md`** — update at the end of every session:

```markdown
### 2026-12-28 — <agent/human> — <2–6 word summary>
- Did: P2-03 PythonRunner wrapper (commit abc1234)
- Found: FPM kills children after 45 s on this account (probe)
- Next: P2-04, P2-05
- Blocked: P0-02 (awaiting server access)
```

Rules: newest entry at the top; facts with numbers, not adjectives; if you
measured something, say where the measurement lives.

**`docs/TASKS.md`** — the single backlog. Move a task between
`todo → doing → done`, note the commit, and never create a parallel list.
Statuses: `todo`, `doing`, `done`, `blocked`, `dropped`.

---

## 6. File ownership map

| Area | Owner files | Touch carefully |
|---|---|---|
| Solver | `optimizer/solver.py` | any change needs validation + benchmarks |
| CLI contract | `optimizer/cli.py`, `docs/API.md` §4 | both sides change together |
| Process supervision | `app/Process/` | the only place Python is started |
| Import | `app/Spreadsheet/` | errors here mean wrong steel is cut |
| Schema | `database/migrations/` | additive and forward-only |
| Design docs | `docs/*.md` | keep `docs/README.md` index in sync |
| Decisions | `docs/ADR/` | append-only |

---

## 7. When to stop and ask instead of guessing

Ask (via a task or a direct question) when:

* the hosting gate outcome is unknown and your task depends on it;
* a report/export layout decision would be costly to change (page per bar vs
  per pattern; kg columns; language);
* you are tempted to relax an invariant to make a test pass — that is the
  signal that the invariant or the test is wrong, and a human must decide;
* a "small" schema change would be destructive;
* you cannot express acceptance criteria for a task in one sentence.

Do **not** ask about: naming, formatting, file placement — `STRUCTURE.md` covers
those; pick according to the table and move on.

---

## 8. Context hygiene (for agents especially)

* Trust the repository over your memory of a conversation: `STATUS.md` and the
  code are the truth.
* Do not re-research settled questions. `proc_open` availability on *this
  account* is the only open hosting question; everything else about shared
  hosting is answered in `TECHNICAL-PROPOSAL.md`.
* Quote numbers with their source file. "Fast" is not a measurement.
* When a task reveals a design gap, write the gap into `TASKS.md` before fixing
  it silently — undocumented fixes are how designs rot.
