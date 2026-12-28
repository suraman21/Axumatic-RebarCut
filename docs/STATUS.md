# Project status

**Updated:** 2026-12-28 · **Phase:** 0 — hosting verification (blocked) · **Next action:** run the probe on the cPanel account

This is the only file that answers "where are we?". If it disagrees with another
document, this one wins until corrected.

---

## 1. Phase

| Phase | State | Gate to leave it |
|---|---|---|
| 0 — hosting verification | **in progress, blocked on server access** | GO/NO-GO recorded from real probe output |
| 1 — spreadsheet ingestion | not started | ≥ 95% auto-mapping on real files; 2,000 rows parsed within budget |
| 2 — optimiser integration | not started | 20 schedules end-to-end, zero failed jobs, all labels verified |
| 3 — results and exports | not started | export reproducible from stored results |
| 4 — hardening and release | not started | security pass + deployment runbook |

Application code has **not** started. That is deliberate: the `proc_open`
question changes the shape of Phase 2, and it costs an hour to answer.

---

## 2. Hosting gates (Phase 0)

All gates are `NOT RUN` — no probe has been executed against the real account
yet. They flip only with output stored in `docs/hosting-evidence/`.

| # | Gate | Status |
|---|---|---|
| G1 | PHP may spawn a child (`proc_open` family) | NOT RUN |
| G2 | Python 3.11–3.13 executable from the web process | NOT RUN |
| G3 | OR-Tools imports; GLOP + SCIP available | NOT RUN |
| G4 | `memory_limit ≥ 256M` | NOT RUN |
| G5 | Request survives ≥ 120 s or limit raisable | NOT RUN |
| G6 | Upload ≥ 10 MB / POST ≥ 12 MB | NOT RUN |
| G7 | Subprocess memory headroom ≥ 768 MB | NOT RUN |
| G8 | 5,000-piece single-group solve ≤ 30 s | NOT RUN |
| G9 | 45 s child survives the web request | NOT RUN |
| G10 | End-to-end PHP→CLI→JSON works | NOT RUN |

---

## 3. Done

| What | Evidence |
|---|---|
| Architecture analysis and decisions (rev 2 proposal) | `docs/TECHNICAL-PROPOSAL.md` |
| Pattern-based solver: CG, exact pricing DP, near-optimal enumeration, integer master, repair, fallback | `optimizer/solver.py` |
| PHP-callable CLI contract with atomic writes and exit codes | `optimizer/cli.py`, `docs/API.md` §4 |
| Unit tests: 8 passing (optimality vs exact MIP, accounting, validation) | `tests/test_solver.py` |
| Randomised cross-validation: 616 trials, 0 failures, 0 false optimality claims | `tools/validate.py`, `docs/BENCHMARKS.md` §6 |
| Benchmarks: 10,000 pieces in one group in 2.85 s median, proven optimal | `docs/benchmarks/*.json` |
| Naive-MIP baseline reproduced (148 pieces unproven after 10 s) | `docs/benchmarks/baseline-vs-mip.json` |
| Hosting probe (PHP + Python), ten gates, token-guarded | `tools/hosting_check.php`, `tools/hosting_check.py` |
| Documentation scaffold: design, structure, data model, API, testing, ADRs, tracking, folder skeleton | `docs/README.md` |
| Documentation checker (links, required docs, diagram blocks, task ids) | `tools/check_docs.py` |
| Two production-class solver bugs found and fixed (over-production; degenerate price-and-branch) | `docs/BENCHMARKS.md` §6 |

Commit: `711bea9` (engine, benchmarks, proposal) plus this documentation scaffold.

---

## 4. Next (in order)

| ID | Task | Why now |
|---|---|---|
| P0-01 | Upload probe to the account, set token | unblocks everything |
| P0-02 | Run probe (`?bench=1&long=1`), store JSON in `docs/hosting-evidence/` | produces the GO/NO-GO facts |
| P0-03 | Create venv on the account, install `ortools==9.15.6755` with prebuilt wheel, record disk delta | proves G3 and the 267 MB footprint |
| P0-04 | Record GO/NO-GO, write ADR if conditional | the decision this phase exists for |
| P1-01 | PHP skeleton: `composer.json`, autoload, config, error handler | first application code |
| P1-02 | Migrations `0001`–`0002` (uploads/sheets/mappings, bbs_rows) | schema before endpoints |

---

## 5. Blocked

| Item | Blocked by | Owner |
|---|---|---|
| All of Phase 0 | server access to upload and run the probe | user |
| P0-05 fixtures | 3–5 real BBS files | user |
| P0-06 report decisions | page-per-bar vs page-per-pattern, kg columns, language | user |
| Phase 1 ingestion tests | fixtures (can start with generated files, cannot finish) | user + dev |

---

## 6. Baseline metrics (the numbers future work must not regress)

Measured on a 2-vCPU sandbox, CPython 3.11.2, OR-Tools 9.15.6755 — see
`docs/BENCHMARKS.md` for the full tables.

| Metric | Baseline | Budget | Hard limit |
|---|---|---|---|
| Solve, 5,001 pieces / 1 group / 12 lengths | 1.24 s median | ≤ 10 s | 30 s |
| Solve, 9,998 pieces / 1 group | 2.85 s median | ≤ 10 s | 30 s |
| Solve, 4,999 pieces / 30 lengths | 3.66 s | ≤ 15 s | 30 s |
| Solve, realistic multi-group 9,998 pieces | 1.96 s median | ≤ 3 s | 30 s |
| Python peak RSS (worst observed) | 112 MB | ≤ 200 MB | 512 MB |
| Unit test suite runtime | 0.18 s | < 5 s | 30 s |
| Validation suite (200 trials) | ~7 s | < 60 s | — |
| Optimality claims verified against exact MIP | 616/616 | 100% | 100% |

Server numbers will differ; the probe records them, and then they replace this
table as the reference (with the sandbox column kept for comparison).

---

## 7. Open questions (affect design, not blocking Phase 0)

1. Report layout: page per bar or page per pattern type? (Dompdf memory on 2,000-bar jobs)
2. Show weights in kg alongside mm (`d²/162`)?
3. Multiple sheets per optimisation (one job across structure levels)?
4. Offcut threshold: per account, per diameter, or per saw?
5. Largest realistic BBS in pieces — is `max_rows = 20000` generous or tight?
6. Single-tenant per installation, or several companies on one install?

---

## 8. Session log

Newest first. One entry per session; two to six lines; facts and file paths.

### 2026-12-28 — agent — documentation scaffold
- Did: `docs/README.md`, `SYSTEM-DESIGN.md`, `STRUCTURE.md`, `DATA-MODEL.md`,
  `API.md`, `TESTING.md`, `CONTRIBUTING.md`, `AGENTS.md`, `STATUS.md`,
  `TASKS.md`, eight ADRs, folder skeleton with `.gitkeep`, `.editorconfig`,
  `pyproject.toml`, `tools/check_docs.py`.
- Note: no application code written — Phase 0 gate still open by design.
- Next: P0-01 … P0-04, then P1-01.
- Blocked: server access (P0-01), real BBS fixtures (P0-05).

### 2026-12-28 — agent — engine, benchmarks, proposal revision 2
- Did: `optimizer/{solver,cli}.py`, `tests/test_solver.py`,
  `tools/{benchmark,benchmark_baseline,validate}.py`,
  `tools/hosting_check.{php,py}`, `docs/{TECHNICAL-PROPOSAL,BENCHMARKS}.md`,
  `docs/benchmarks/*.json`. Commit `711bea9`.
- Found: over-production bug (fixed with equality coverage); degenerate
  price-and-branch gap (fixed with near-optimal enumeration + repair).
- Result: 616/616 validation trials match exact MIP; 10k pieces in 2.85 s.
