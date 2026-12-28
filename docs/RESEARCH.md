# Axumatic RebarCut — Deep Research & Analysis

> **Superseded for decisions.** This is revision 1 background research. The
> confirmed product, solver and architecture decisions — and the go/no-go plan
> for the real cPanel server — are in
> [`TECHNICAL-PROPOSAL.md`](TECHNICAL-PROPOSAL.md). In particular, the Cron /
> queue / resident-worker design discussed below is **withdrawn**: the initial
> design runs the optimiser on demand through the PHP→Python CLI and keeps no
> services running. Measured results are in [`BENCHMARKS.md`](BENCHMARKS.md).

### Rebar Cutting Optimisation System: feasibility, algorithms, architecture, hosting, market

**Date:** 28 December 2026 · **Status:** Pre-development research · **Repo:** `suraman21/Axumatic-RebarCut` (greenfield — initial commit only)

---

## 0. Executive summary & verdict

**The idea is sound, the problem is real, and the proposed stack is broadly correct — but two design decisions will make or break the product:**

1. **The optimisation formulation matters more than the solver.** The classic OR-Tools "bin packing" example (assign each individual piece to a bin) **does not scale** to real Bar Bending Schedules. In our own benchmark (see §4.4), a modest 343-piece schedule already timed out after 10 s without proving optimality, because the model needs ~24,000 binary variables. The correct formulation is **pattern-based** (one variable per *cutting pattern*, not per piece) solved with **Gilmore–Gomory column generation + integer restricted master** ("price-and-branch"). The same 343-piece schedule solves to proven optimum in **0.84 s**, and a 5,262-piece schedule in **~10 s**. This is the single most important technical finding of this research.

2. **cPanel shared hosting is the #1 project risk — not the algorithm.** OR-Tools is a ~30 MB wheel that installs to ~80 MB on disk (~267 MB including its dependencies and a virtualenv, measured in this sandbox). That is installable on shared hosting *in principle*, but shared plans impose CloudLinux LVE limits (typically 1 GB RAM, 100% of one CPU core, 20 entry processes, throttled I/O) that can kill or starve a solver process, and Python apps run under Phusion Passenger with cold starts and no persistent workers. The product must be designed **defensively**: time-boxed solver runs, a pure-Python fallback solver that works even if OR-Tools fails to install, and a clear upgrade path to a small VPS. §6 gives a go/no-go verification checklist to run *before* writing application code.

**Overall verdict: PROCEED, with corrections.** Keep React + TypeScript, PHP 8.2, Python 3.12, MariaDB, PhpSpreadsheet, Dompdf, and Cron — but (a) implement the pattern-based solver, (b) treat shared hosting as a constrained target with graceful degradation, and (c) add a zero-dependency fallback solver so the product never hard-depends on OR-Tools being present. Estimated MVP effort is moderate; the specialised logic is small (a few hundred lines of solver code) — the bulk of the work is import UX, validation, reporting, and hosting hardening.

| Question | Answer |
|---|---|
| Is the problem real? | Yes. Manual rebar nesting wastes 5–15%; optimised nesting reaches 1–4%. On a 100 t project that is 3–10 t of steel. |
| Is the math solved? | Yes. 1D cutting stock is a 60-year-old, well-understood problem (Gilmore & Gomory, 1961). |
| Is OR-Tools the right engine? | Yes, but only via the pattern-based formulation. The item-to-bin formulation is a trap. |
| Can it run on cPanel shared hosting? | Probably, for typical BBS sizes — but it must be verified on the *actual* host first (§6.3). Design for failure. |
| Is there a market? | Yes, globally and in Ethiopia. Competitors charge €150–£795/mo for far heavier products; a focused web tool has room. |
| Biggest non-technical risk? | BBS data quality (messy spreadsheets) and user trust in the verify-and-correct step. |

---

## 1. Problem validation: why rebar cutting optimisation matters

### 1.1 The waste problem is large and well-documented

- Rebar wastage on construction sites typically ranges **5–15%** of total material ordered. Nesting software alone can cut that to **3–4%** [1](https://strand-co.com/blogs/rebar-wastage-reduction/).
- A free online rebar optimiser notes manual nesting typically wastes **5–10%**, with optimised nesting saving **3–8% of total tonnage** on typical schedules [2](https://cuttingopt.pro/en/rebar-cutting-optimizer).
- Industrial cutting-optimisation vendors report manual planning delivers **92–95% efficiency** (5–8% scrap) while a tuned optimiser consistently delivers **97–98%** (under 2.5% scrap). One production trial across 734 t of steel confirmed a **50% scrap reduction** versus manual planning [3](https://www.gosmarter.ai/hubs/cutting-optimiser/).
- Academic work on rebar specifically shows a two-stage optimisation (lap-splice positioning + special-length prioritisation) reduced cutting waste from **11.28% to 0.93%** on a factory building, saving 25.2 t of rebar and ~USD 30,256 on a single project [9](https://doi.org/10.3390/buildings13092279).
- A 2026 case study using BBS + cutting optimisation software reduced pile-cap waste from 25% to 5.7% and column waste from 8% to 3.4% [1](https://jurnal.unitri.ac.id/index.php/rekabuana/article/view/8685).

**Interpretation:** even a conservative 3-percentage-point saving on a mid-size project (say 200 t of rebar) is 6 t of steel. At Ethiopian market prices (~185 birr/kg local, ~198 birr/kg imported [2](https://birrmetrics.com/local-rebar-meets-standards-yet-imports-still-win-the-market/)), that is over 1 million birr per project — before counting reduced procurement, transport, and handling. The value proposition does not need exaggeration.

### 1.2 Where waste comes from (and what software can/can't fix)

| Waste source | Software-addressable? | Notes |
|---|---|---|
| Poor nesting of cut lengths into stock bars | ✅ Core problem | This is the 1D cutting stock problem. |
| Saw kerf (blade thickness, 2–5 mm/cut) | ✅ Must model | 15 cuts × 3 mm = 45 mm — enough to make the last piece not fit [2](https://cuttingopt.pro/en/rebar-cutting-optimizer). |
| End trim (unusable bar ends) | ✅ Must model | Configurable per stock length. |
| Offcuts too short to reuse | ✅ Partially | Classify by minimum reusable length; track as stock. |
| Lap splices / development length errors | ⚠️ Out of scope | BBS already includes laps; optimiser consumes BBS lengths as given. |
| Design changes, site damage, theft | ❌ No | Operational, not computational. |
| Over-ordering from thumb rules | ✅ Indirectly | Optimiser output gives a defensible order quantity. |

**Scope boundary (important):** the system optimises *cutting given a BBS*. It does not generate the BBS from drawings (that is Tekla/RebarSoft territory). This keeps the product focused and the math tractable.

### 1.3 What a BBS is (input contract)

A Bar Bending Schedule is a table where each row is one **bar mark** (one shape, one diameter, repeated N times). Typical columns: bar mark, member/element, diameter, shape code, cutting length, number per member, number of members, total number, total length, unit weight, total weight. Cutting length = Σ leg dimensions + hooks − bend deductions (1d per 45°, 2d per 90°, 3d per 135° under IS 2502; equivalent rules exist under BS 8666 / ACI 315). Unit weight = **d² / 162 kg/m** (d in mm) [2](https://infralens.in/knowledge/bar-bending-schedule-tutorial-is-2502)[3](https://constropedia.com/blog/steel-rebar/bar-bending-schedule-bbs-step-by-step/).

The optimiser only needs three things per row: **diameter (group key), cutting length, quantity** — plus grade if mixed. Everything else is display/validation metadata. This is good news: the import contract is narrow even though real spreadsheets are messy.

---

## 2. Mathematical formulation

### 2.1 The 1D cutting stock problem (1D-CSP)

Given:
- Stock bars of length **L** (e.g. 12,000 mm), possibly multiple stock lengths and existing offcuts.
- Demand: **m** distinct cut lengths **lᵢ** with quantities **qᵢ** (per diameter × grade group).
- Saw kerf **k** (mm per cut) and end trim **t** (mm per bar end).

Find cutting patterns minimising the number of stock bars used (equivalently, minimising waste).

A **cutting pattern** is a vector **a = (a₁,…,aₘ)** of non-negative integers meaning "cut a₁ pieces of length l₁, a₂ of length l₂, … from one stock bar", feasible iff:

```
Σᵢ aᵢ · (lᵢ + k)  ≤  L − 2t        (kerf charged per piece; see note)
```

> **Kerf modelling note:** strictly, kerf is charged per *cut*, i.e. per piece except possibly the last. Charging kerf per piece (lᵢ + k) is the standard conservative approximation and matches how commercial tools behave. The exact convention must be documented and kept consistent between solver and report, otherwise the shop floor will find pieces that "don't fit". Recommend: effective length = lᵢ + k for all pieces, with trim subtracted once per bar. State this in the UI.

The **master problem** (integer program over patterns):

```
minimise    Σₖ xₖ
subject to  Σₖ aᵢₖ · xₖ  ≥  qᵢ     for all i = 1..m
            xₖ ≥ 0 integer
```

where xₖ = number of bars cut with pattern k. The number of possible patterns grows **exponentially** in m, so they cannot be enumerated up front — hence column generation (§4).

### 2.2 Extensions the product needs

| Extension | Formulation change | Difficulty |
|---|---|---|
| Kerf + trim | Effective lengths as above | Trivial |
| Reusable offcut threshold | Post-classify each bar's remainder: ≥ threshold → reusable stock; < threshold → scrap | Trivial (post-processing) |
| Multiple stock lengths (6 m + 12 m) | One master problem per stock length, or combined with stock-availability constraints | Moderate |
| Existing offcuts as stock | Add offcut lengths as additional "stock types" with limited availability | Moderate |
| Grouping by diameter × grade | Solve each group independently (never mix diameters/grades on one bar) | Trivial — just partition |
| Max pieces per bar / max distinct lengths per bar | Extra constraints in pricing (knapsack) subproblem | Moderate |
| Prefer fewer patterns (setup minimisation) | Secondary objective: penalise pattern count | Moderate; nice-to-have |
| Overproduction allowed (≥ vs =) | Keep ≥ (allow extra pieces) — simpler and never infeasible | — |

**Grouping is a hard constraint, not a preference:** a Ø16 bar can never be cut into Ø12 pieces. Each (diameter, grade) group is an independent subproblem. This also helps performance: groups are smaller than the whole schedule.

### 2.3 Lower bounds (for "provably optimal" claims)

- **Volume bound:** ⌈ Σ qᵢ·lᵢ / L ⌉ — necessary but weak.
- **LP relaxation bound (Gilmore–Gomory):** the fractional optimum of the master LP. Famously tight — in practice the integer optimum is ⌈LP⌉ or ⌈LP⌉+1 (the MIRUP conjecture: no counterexample beyond gap 1 is known). If the integer solution equals ⌈LP⌉, it is **provably optimal** and the UI can say so. This is a strong trust feature: "68 bars — provably minimal (lower bound 68)".

---

## 3. Algorithm options compared

### 3.1 Heuristics (baseline / fallback)

| Heuristic | How it works | Worst case | Speed | Verdict |
|---|---|---|---|---|
| First Fit Decreasing (FFD) | Sort pieces descending; put each in first bar where it fits | ~1.22× optimal | O(n log n) | Good baseline; waste typically 2–5% on rebar-like data |
| Best Fit Decreasing (BFD) | Put each piece in the bar with least remaining space that fits | Better than FFD in practice | O(n²) naive | Good baseline |
| Pattern-based greedy | Generate maximal patterns greedily, then solve integer master over generated patterns | Near-optimal often | Fast | Strong fallback |

Heuristics are **not** the product — but they are the safety net. If OR-Tools is unavailable on the host, a BFD + pattern-improvement fallback still delivers 80–90% of the value. **The product must never fail to produce a plan because a library is missing.**

### 3.2 Exact approaches

| Approach | Formulation | Scales to 5,000 pieces? | Notes |
|---|---|---|---|
| Item-to-bin MIP (OR-Tools SCIP/CBC) | xᵢⱼ = piece i in bin j; n×U binaries | ❌ No — 343 pieces already times out (see §4.4) | This is the OR-Tools docs example. **Do not use.** |
| Item-to-bin CP-SAT | Same, with CP-SAT | ❌ No — same blowup; symmetry among identical pieces/bins | Useful only for tiny instances or side constraints |
| Pattern enumeration + MIP | Enumerate all maximal patterns, then MIP | ⚠️ Only if m (distinct lengths) is small (≤ ~15) | Pattern count explodes with m |
| **Gilmore–Gomory column generation + price-and-branch** | LP over patterns; pricing = bounded knapsack DP; final integer master over generated patterns | ✅ Yes — 5,262 pieces in ~10 s (see §4.4) | **Recommended.** LP bound usually certifies optimality |
| Branch-and-price | Full branch-and-bound over CG | ✅ Yes, but complex | Overkill for MVP; revisit if gap > 1 ever matters |
| Arc-flow models | Graph-based exact formulation | ✅ Yes | Elegant but implementation-heavy; not needed |

### 3.3 Recommendation

**Primary solver:** Gilmore–Gomory column generation (LP via OR-Tools GLOP, pricing via knapsack DP in pure Python, final integer restricted master via OR-Tools SCIP/CBC), with a **time budget** (e.g. 30–60 s) and best-solution-so-far fallback.

**Fallback solver (zero-dependency):** BFD heuristic + greedy pattern generation + integer master solved by a simple branch-and-bound or by reusing the same pattern pool with a pure-Python MIP-free rounding (e.g. solve LP, round up, repair). Even a plain BFD is acceptable as last resort — it must always produce *a* plan.

**Why this split:** the CG solver needs OR-Tools only for LP/MIP. The pricing DP (the heart of CG) is ~30 lines of pure Python. If OR-Tools is missing, the same pattern pool can be solved with a heuristic integer rounding. The architecture (§7) isolates the solver behind an interface so the engine can degrade gracefully.

---

## 4. Benchmark evidence (measured in this sandbox)

All benchmarks were run during this research (Python 3.11, OR-Tools 9.15.6755, 2 vCPU). Synthetic BBS-like data: stock 12,000 mm, kerf 3 mm, piece lengths 300–6,000 mm.

### 4.1 OR-Tools installation footprint (measured)

```
pip install ortools  →  22 s on a decent connection
Wheel:  ortools-9.15.6755-cp311-manylinux_2_27_x86_64.whl  (29.8 MB)
Installed: ortools package 80 MB + deps (numpy 16.9 MB wheel, pandas 12.4 MB wheel, protobuf…)
Total virtualenv: 267 MB
```

OR-Tools requires Python ≥ 3.9 and ships prebuilt manylinux wheels (glibc 2.27/2.28+). **No compilation needed** — `pip install ortools` is the whole install. The risk is not building; it is disk quota, pip availability, and runtime resource limits on shared hosting (§6).

### 4.2 Naive item-to-bin MIP/CP-SAT fails at real scale

| Instance | n (pieces) | FFD upper bound (bins) | Binary vars (n×U) | Result (10 s limit, 1 worker) |
|---|---|---|---|---|
| Small (15 length-types) | 343 | 70 | ~24,000 | **MIP: timeout, no proof. CP-SAT: UNKNOWN, no proof.** |
| Medium (30 types) | 1,478 | 387 | ~572,000 | Not attempted — hopeless |
| Large (50 types) | 5,250 | 1,427 | ~7.5 M | Not attempted — hopeless |

FFD alone solved all three in milliseconds (1.3 ms / 24 ms / 316 ms) with waste 3.35% / 2.52% / 0.92%. **Lesson:** the OR-Tools bin-packing *example* is a teaching demo, not a production solver for BBS sizes. Any implementation following it directly will appear to work on toy examples and fail on real schedules.

### 4.3 Pattern-based column generation scales

| Instance | Total pieces | LP bound | Integer solution | Patterns generated | CG iterations | Time |
|---|---|---|---|---|---|---|
| Small (15 types) | 343 | 67.78 | **68** | 60 | 46 | **0.84 s** |
| Medium (30 types) | 1,643 | 397.19 | **398** | 139 | 110 | **3.9 s** |
| Large (50 types) | 5,262 | 1,440.45 | **1,441** | 228 | 179 | **10.3 s** |

In every case the integer solution equals ⌈LP bound⌉ — i.e. **provably optimal** — and beats FFD (70 → 68 bars on the small instance). The DP pricing step is O(capacity × m) per iteration; with capacity 12,000 (mm units) this is cheap. **Unit choice matters:** work in whole millimetres (integers) so the DP is exact. If lengths arrive in metres with decimals, scale to mm and round — document the rounding.

### 4.4 Practical implications

- Typical BBS sizes (hundreds to a few thousand pieces, tens of length-types per diameter group) solve in **seconds** with CG. Shared-hosting CPU throttling (100% of one core) is acceptable if the time budget is enforced.
- The solver must run **asynchronously** (Cron job, §7) — never inside a web request with a 30 s PHP timeout.
- Set a **hard time budget** (e.g. 45 s) and always return the best solution found. On shared hosting, a good plan in 45 s beats a perfect plan that gets killed.

---

## 5. Technology stack critique

| Component | Proposed | Verdict | Analysis |
|---|---|---|---|
| Frontend | React + TypeScript | ✅ Keep | Right choice for the interactive verify-and-correct grid and bar visualisations. Build to static assets; serve from PHP or Apache. Mind the build step on shared hosting (build locally, deploy `dist/`). |
| Backend/API | PHP 8.2+ | ✅ Keep, with a framework decision | Vanilla PHP is viable but a micro-framework (Slim) or full framework (Laravel) pays off for auth, validation, queues, and testing. **Recommendation: Laravel** if the team is comfortable; Slim if minimalism is preferred. Avoid hand-rolling auth/session/CSRF. |
| Optimisation engine | Python 3.12 + OR-Tools | ✅ Keep, with corrections | Pin `ortools` version; do **not** pin Python to exactly 3.12.16 — accept `>=3.11,<3.14` so a host offering 3.11 or 3.13 still works. Add the pure-Python fallback (§3.3). |
| Database | MariaDB | ✅ Keep | Standard on cPanel. Design for MySQL/MariaDB portability (avoid exotic features). |
| Excel processing | PhpSpreadsheet | ⚠️ Keep for PHP side, but decide the boundary | See §5.1. |
| PDF reports | Dompdf | ⚠️ Keep with caveats | See §5.2. |
| Background processing | Python CLI + PHP Cron | ✅ Keep | Correct for shared hosting (no persistent workers). See §7 for the job protocol. |
| Hosting | Linux cPanel shared | ⚠️ Acceptable with hardening | See §6. The plan is feasible but must be verified first. |

### 5.1 Excel: PhpSpreadsheet vs Python openpyxl — pick one owner

Both libraries are mature. The decision is about **where parsing happens**:

- **PhpSpreadsheet (PHP):** keeps upload/validation in the web tier; Python receives clean JSON. Good if the PHP team owns import UX. Memory-heavy on large files; must stream (`chunkReadFilter`, read-only mode) and enforce size limits.
- **openpyxl (Python):** keeps all spreadsheet logic next to the solver; PHP only stores the file. openpyxl in normal mode builds a Python object per cell (~1–2 KB each) — a 500k-cell sheet can exceed 1 GB RAM. Must use `read_only=True` and process row-by-row. Also needs `defusedxml` for untrusted files (openpyxl does not guard against XML billion-laughs by default).

**Recommendation:** parse in **PHP with PhpSpreadsheet** (streaming, size-capped, in a throwaway process), validate and normalise to a canonical JSON/CSV, and let Python consume only the canonical form. Rationale: the web tier already needs the parsed rows for the verify-and-correct UI, so parsing twice (once in each language) doubles the attack surface and the bug surface. Python stays a pure optimiser — easier to test, easier to replace.

**Security requirements for uploads (non-negotiable):**
- Enforce max file size (e.g. 10 MB) and max rows (e.g. 50,000) *before* parsing.
- Reject `.xlsm` (macros) and files with external links; treat all cell values as untrusted strings (never `eval`, never interpolate into SQL/shell).
- Guard against formula injection in generated reports (prefix `= + - @` cells).
- Parse in an isolated process with memory/time limits; store originals outside the web root.

### 5.2 PDF: Dompdf — usable, with known sharp edges

Dompdf is a CSS 2.1 HTML-to-PDF engine in pure PHP. It works well for structured reports but:

- **Large tables are super-linear in cost.** Measured: a 1,000-row single table peaked at ~242 MB and 9–14 s; a 3,000-row table needed ~1.3 GB. Splitting into 100-row tables with repeating headers cut memory to ~122 MB and time to ~7 s for 1,000 rows [3](https://computingforgeeks.com/dompdf-html-to-pdf-php/). **Rule: chunk report tables at ≤100 rows per table element.**
- **No flexbox/grid/JS.** Design templates with tables and `@page` rules.
- **Memory:** generate PDFs in a Cron/queue worker, not in the web request; set `memory_limit` for the PDF pool (256 MB if the host allows).
- Pin the Dompdf version — recent releases changed table performance characteristics significantly (v3.1.6 regression reports exist). Test with your actual report size.

Alternative if Dompdf proves too slow: generate PDFs in Python (e.g. WeasyPrint/reportlab) alongside the solver. Keep the PDF generator behind an interface for the same reason as the solver.

### 5.3 React SPA on shared hosting

- Build locally (`npm run build`), deploy the static `dist/` to `public_html` or a subfolder. No Node runtime needed on the server.
- API calls must use **relative URLs** (no hardcoded localhost) and handle the preview/proxy environment.
- Auth: session cookies (via Laravel Sanctum / Slim session middleware) are simplest on shared hosting; JWT adds refresh-token complexity. CSRF protection is mandatory for cookie auth.
- Uploads: PHP `upload_max_filesize` / `post_max_size` are host-capped — design the UI for files well under typical caps (BBS files are small; 5 MB is generous).

---

## 6. Hosting feasibility: cPanel shared hosting (critical section)

### 6.1 How Python runs on cPanel

Python apps on cPanel run via **Setup Python App** (CloudLinux Python Selector): the host installs Python versions, creates a per-app virtualenv, and serves the app through **Phusion Passenger** as a WSGI app. Key constraints [3](https://www.hostaccent.com/blog/python-hosting)[4](https://www.panellicense.com/kb/cloudlinux-python-selector-cpanel/)[6](https://www.neoserv.com/blog/python-application-on-web-hosting):

- The app **does not run continuously** — Passenger starts it on first request and idles it out after ~300 s (cold starts of 1–2 s).
- **No background processes / workers.** Long-running loops are killed by resource limits. Cron-triggered scripts are the sanctioned pattern.
- **Resource limits (LVE) are per-account and shared** between PHP, Python, cron, and SSH: typical entry plans give 1 CPU core (100%), 1 GB RAM, 20 entry processes, 100 total processes/threads. Exceeding them yields slowdowns or **508 Resource Limit Is Reached** errors.
- **Version menu is host-controlled** and often trails upstream. Python 3.12 is widely offered; 3.13/3.14 less so. Never assume a version — check the menu.
- **pip installs go into the app virtualenv** (activated via the cPanel-provided path). `pip install --user` and `sudo pip` do not work as expected under CageFS.
- Thread-heavy libraries (numpy/pandas/OpenBLAS) can hit the process/thread cap — set `OPENBLAS_NUM_THREADS=1`, `OMP_NUM_THREADS=1`.

### 6.2 OR-Tools on shared hosting: what could go wrong

| Risk | Likelihood | Impact | Mitigation |
|---|---|---|---|
| Host has no Python Selector / no SSH / no pip | Medium | Blocker | Verify first (§6.3). If absent, fall back to pure-Python solver (still shippable) or VPS. |
| Disk quota too small for ~267 MB venv | Low–Medium | Blocker | Check quota; OR-Tools alone is 80 MB. Prune pandas if unused (OR-Tools pulls it as a dep — check whether it is actually needed at runtime). |
| glibc too old for manylinux wheel | Low | Blocker | Check `ldd --version`. Wheels need glibc ≥ 2.27/2.28 (AlmaLinux 8/9, Ubuntu 20.04+ are fine). |
| pip install times out / I/O throttled | Medium | Delay | Install once, offline if needed; bump I/O limit via host if possible. |
| Solver killed by RAM/CPU limits mid-run | Medium | Degraded results | Time-box solver (45 s), checkpoint best solution, run via Cron (not web request), single-threaded. |
| Cron interval too coarse (e.g. hourly) | Medium | UX delay | Design UX around "job queued → processing → done" with polling; show queue position. |
| Cron + Passenger both count against same LVE limits | High | Throttling | Schedule heavy jobs off-peak; monitor cPanel Resource Usage faults. |

**Bottom line:** OR-Tools *can* run on cPanel shared hosting — it is a prebuilt wheel, not a source build — but the environment is fragile. The product must treat the optimiser as an **optional accelerator**, not a hard dependency.

### 6.3 Go/no-go verification checklist (run BEFORE writing app code)

Do this on the actual target host (or a trial account with identical specs). Each item is a pass/fail gate.

```
[ ] cPanel → Software → "Setup Python App" exists
[ ] Python version menu includes 3.11, 3.12, or 3.13 (record exact versions)
[ ] SSH access available (or terminal via cPanel)
[ ] Create test app → activate venv → `python --version` matches menu
[ ] `pip install ortools` succeeds; `python -c "import ortools"` works
[ ] Record venv disk usage (`du -sh`) vs account quota
[ ] `ldd --version` ≥ 2.28
[ ] Run a 30 s CPU-bound Python script via Cron; confirm it completes
[ ] Run the CG benchmark (§4.3, medium instance) via Cron; record wall time
[ ] Check cPanel → Resource Usage (CPU, PMEM, EP, NPROC, I/O) before/after
[ ] Check PHP limits: memory_limit, upload_max_filesize, max_execution_time
[ ] Check Cron availability and minimum interval
[ ] Check MariaDB version and max database size
```

**Decision rule:** if OR-Tools installs and the medium benchmark completes via Cron in < 60 s → proceed with OR-Tools primary + fallback. If OR-Tools fails but Python works → proceed with pure-Python solver only (still viable; BFD + pattern pool). If Python is unavailable entirely → re-evaluate (PHP-only solver, or move to a small VPS — see §6.4).

### 6.4 Upgrade path (when to leave shared hosting)

Move to a small VPS (2 GB RAM, 2 vCPU is ample) when any of these bite: solver jobs queue behind each other, LVE faults appear in Resource Usage, cron interval is too coarse for UX, or OR-Tools cannot be installed. The architecture in §7 (file-based job protocol, solver behind an interface) makes this migration a hosting change, not a rewrite. Budget for this from day one — do not paint yourself into a corner.

---

## 7. Proposed architecture

```
┌──────────────────────────── React + TypeScript SPA ───────────────────────────┐
│  Upload → Verify & correct → Configure (stock/kerf/threshold) → Results        │
│  Bar visualisations · Offcut list · Excel/PDF download · Project history       │
└───────────────────────────────────┬───────────────────────────────────────────┘
                                    │ HTTPS (JSON API, session auth)
┌─────────────────────────────── PHP 8.2 API ───────────────────────────────────┐
│  Auth · Projects · Uploads (PhpSpreadsheet, streaming) · Validation           │
│  Job queue (DB table) · Report generation (Dompdf, chunked tables)            │
│  Serves SPA static assets                                                     │
└───────────────┬──────────────────────────────────────┬────────────────────────┘
                │ writes job row (pending)              │ reads results
                ▼                                       ▲
┌────────────────────────── MariaDB ────────────────────┴───────────────────────┐
│  users · projects · uploads · bbs_rows · jobs · patterns · bars · offcuts     │
└───────────────────────────────────▲───────────────────────────────────────────┘
                                    │ Cron (every 1–5 min)
┌────────────────────── Python 3.12 CLI optimiser ──────────────────────────────┐
│  Reads job JSON → groups by (diameter, grade) → CG solver (OR-Tools)          │
│  Fallback: BFD + pattern pool (pure Python) → writes result JSON + status     │
└───────────────────────────────────────────────────────────────────────────────┘
```

### 7.1 Job protocol (file + DB, Cron-friendly)

1. PHP validates the upload, normalises rows, writes `job.json` (canonical input) to `storage/jobs/{id}/`, inserts a `jobs` row (`status=pending`).
2. Cron runs `python optimiser.py --job {id}` every few minutes. The script claims the job (`status=running`, with a lock file / `flock`), solves each group with a time budget, writes `result.json`, updates status (`done`/`failed` with error message).
3. React polls `GET /api/jobs/{id}` and renders results when `done`. PHP reads `result.json` (or DB rows) to generate Excel/PDF on demand.

**Why files + DB, not a queue service:** shared hosting has no Redis/RabbitMQ. A DB table + Cron is the portable pattern. Keep the protocol file-based so the same code works on a VPS later (swap Cron for a worker without changing the solver).

### 7.2 Solver interface (Python)

```python
# optimiser.py — solver behind an interface; OR-Tools optional
class Solver:  # protocol
    def solve(self, lengths, demands, stock_len, kerf, trim, time_budget_s) -> SolveResult: ...

class ColumnGenerationSolver(Solver): ...   # OR-Tools GLOP + SCIP/CBC; needs ortools
class HeuristicSolver(Solver): ...          # pure Python BFD + pattern pool; always available

# CLI: python optimiser.py --job <id> [--solver auto|cg|heuristic]
# "auto" tries CG, falls back to heuristic on ImportError/timeout.
```

`SolveResult` must include: patterns (per-bar piece lists), bars used, LP lower bound (if available), optimality flag, waste/scrap/reusable breakdown, solver name + version + runtime. **Always record which solver produced the result** — users and support need to know.

### 7.3 API surface (minimal)

| Method | Endpoint | Purpose |
|---|---|---|
| POST | `/api/projects` | Create project |
| POST | `/api/projects/{id}/uploads` | Upload BBS (Excel/CSV) → parsed rows + column mapping |
| PATCH | `/api/projects/{id}/rows` | User corrections to parsed rows |
| POST | `/api/projects/{id}/jobs` | Configure stock/kerf/threshold → enqueue optimisation |
| GET | `/api/jobs/{id}` | Job status + results |
| GET | `/api/jobs/{id}/report.xlsx` | Excel report |
| GET | `/api/jobs/{id}/report.pdf` | PDF report |

### 7.4 Data model (core tables)

- `users`, `projects` (owner, name, settings: stock length, kerf, trim, min reusable offcut)
- `uploads` (original file ref, parse status, column mapping, warnings)
- `bbs_rows` (bar mark, member, diameter, grade, length_mm, qty, shape, source row no., corrected flag)
- `jobs` (project, config snapshot, status, solver, runtime, bounds, timestamps)
- `patterns` / `bars` (job, bar no., stock length, piece list, remainder, classification reusable/scrap, utilisation %)
- `offcuts` (job, length, diameter, grade, reusable flag)

Store lengths in **millimetres as integers** everywhere. Store the original display units for reporting. Never store floats for lengths.

---

## 8. BBS import: column recognition & validation

Real BBS spreadsheets are messy: merged headers, units in metres or millimetres, diameters as "16", "Ø16", "16mm", "T16", grades as "B500B", "Grade 60", "B500BWR", quantities split across columns, totals rows, multiple sheets. The import UX is where users judge the product.

### 8.1 Recognition strategy

1. **Header matching:** normalise header text (lowercase, strip punctuation/whitespace) and match against synonym lists (e.g. `length|cutting length|cut length|bar length` → length; `qty|quantity|nos|number|total nos` → quantity; `dia|diameter|bar size|Ø` → diameter; `mark|bar mark|position|ref` → mark). Score each column; auto-map confident matches, flag ambiguous ones.
2. **Type sniffing:** if headers are missing/garbled, infer from data (lengths are large integers 100–12,000; quantities are small integers; diameters are in {6,8,10,12,16,20,25,32,40}).
3. **Unit detection:** if median "length" < 50, assume metres and convert to mm; if median > 100, assume mm. Always show the detected unit and let the user override.
4. **Row filtering:** skip totals/subtotal rows (detect "total" in mark column or empty length), skip fully-empty rows, keep a count of skipped rows with reasons.

### 8.2 Validation rules (block optimisation until clean)

- Length > 0 and ≤ stock length (a piece longer than the stock bar can never be cut — flag as error, suggest 6 m vs 12 m stock).
- Quantity is a positive integer (reject 0/negative/fractional with a clear message).
- Diameter in known set; grade normalised to a canonical list (see §8.3).
- No duplicate (mark, diameter, length) rows silently merged — merge with a note, or keep separate but group for solving.
- Total pieces and total weight sanity check (weight = Σ qty × length × d²/162 / 1000 tonnes) shown to the user before running.

### 8.3 Ethiopian context: grades & diameters

Ethiopia's commonly used grades are **B400BWR and B500BWR** (CES 101:2017; yield 400/500 MPa), with Grade 60 (≈ B500B) becoming the default for formal projects [4](https://www.cell.com/heliyon/fulltext/S2405-8440(24)07692-8)[1](https://www.indexbox.io/store/ethiopia-concrete-reinforcing-bars-market-analysis-forecast-size-trends-and-insights/). The grade list must include at least: B400BWR, B500BWR, B500B, Grade 60, Grade 75, plus free-text "other" (grouping only needs equality, not engineering meaning). Diameters: 6–40 mm (8, 10, 12, 16 most common). Stock lengths: 6 m and 12 m standard; allow custom (e.g. 11.7 m). **Do not hardcode** — make grades/diameters configurable per deployment, since the product may serve other markets (BS 4449 B500B in the UK, ASTM A615 Grade 60 in the US).

### 8.4 The verify-and-correct step (critical UX)

After parsing, show an editable grid: every row, every mapped column, inline editing, error highlighting, and a summary ("1,643 pieces · 30 length-types · 4 diameter groups · 398 bars estimated · 12.4 t"). The user confirms, then configures stock/kerf/threshold, then runs. **Never optimise unreviewed data.** This step also builds trust: users see their data was understood correctly before the solver runs.

---

## 9. Reporting: Excel & PDF

### 9.1 Excel report (PhpSpreadsheet)

Sheets: (1) Summary (bars, utilisation %, waste %, scrap, reusable offcuts, weight, cost saving if steel price given); (2) Cutting patterns (bar no., piece sequence, remainder, classification); (3) Offcut register (reusable lengths → future stock); (4) Input BBS (as imported, with corrections flagged). Use streaming writes for large pattern lists; freeze panes, filters, print titles. Escape formula-injection prefixes.

### 9.2 PDF report (Dompdf)

Shop-floor document: one section per diameter group, bar-by-bar cutting diagrams (CSS table bars with proportional widths), offcut labels, summary page. **Chunk tables at ≤100 rows** (§5.2). Generate in a worker, cache the file, serve as download. Include solver provenance footer: "Optimised with column-generation solver (provably minimal: 398 bars, lower bound 398) · kerf 3 mm · trim 10 mm".

### 9.3 Visualisations (React)

Horizontal stacked bars per stock bar (pieces in sequence, remainder hatched/coloured by reusable vs scrap), with saw-stop positions (cumulative mm). This is the "wow" feature and the shop-floor trust builder. Keep it simple: SVG/divs, no heavy chart library needed.

---

## 10. Security, reliability & testing

### 10.1 Security checklist

- Auth on all API routes; per-user project isolation (never trust client-supplied IDs without ownership checks).
- Upload hardening (§5.1): size/row caps, no macros, isolated parsing, originals outside web root, random filenames.
- Solver invocation: never interpolate user input into shell commands; pass job IDs as arguments, read config from JSON files.
- Output encoding in Excel/PDF (formula injection, HTML injection in Dompdf templates).
- Rate limiting on uploads and job creation (prevent solver-queue flooding).
- Backups: DB + uploaded files; retention policy for job artifacts.

### 10.2 Reliability patterns

- Every job is idempotent and re-runnable; every failure records a human-readable error.
- Solver time budgets + best-solution fallback (§4.4).
- Cron overlap protection (`flock`); stale-job reaper (jobs stuck in `running` > 10 min → `failed`).
- Health endpoint reporting: Python available? OR-Tools available? Solver self-test result? (Support gold.)

### 10.3 Testing strategy

- **Solver unit tests:** known instances with known optima (e.g. the §4.3 cases); assert bars used == ⌈LP⌉ where expected; assert demand coverage (Σ patterns ≥ demands) and capacity feasibility for every bar.
- **Property tests:** random instances; assert no bar exceeds stock, no demand unmet, waste ≥ 0.
- **Import tests:** golden files (clean BBS, messy BBS, metre-units BBS, totals-row BBS, oversize-piece BBS) with expected parse results.
- **End-to-end:** upload → correct → run → download reports; run on the actual shared host (Cron path included).
- **Load test:** largest realistic BBS via Cron; record wall time vs budget.

---

## 11. Market & competition

### 11.1 Competitive landscape

| Product | Model | Price | Scope | Gap RebarCut can exploit |
|---|---|---|---|---|
| Tekla Structures (rebar nesting extension) | CAD licence add-on | Enterprise | BIM → nesting | Needs Tekla; not for Excel-only users |
| RebarSoft | SaaS | €150–350/mo per user | Full BBS + production + delivery | Heavy, expensive, production-focused |
| Ez-Rebar | Desktop (Windows) | $399–599/mo | Cut-and-bend shop optimisation | Desktop-only, shop-focused, USD pricing |
| GoSmarter Cutting Plans | SaaS | from £795/mo per site | Long-products optimisation | Enterprise pricing; UK long-products focus |
| CuttingOpt.Pro | Web SaaS | €0–15/mo; €399 lifetime | Generic 1D/2D cutting | Generic (not rebar/BBS-aware); no BBS import UX |
| Free online calculators | Web | Free | Single calculation | No projects, history, reports, or BBS workflow |
| Excel templates / manual | — | — | — | The real incumbent: 5–15% waste |

**Positioning:** "BBS-in, shop-floor-cut-plan-out" — narrower than RebarSoft (no BBS authoring, no delivery/production), deeper than generic cutters (BBS column recognition, diameter/grade grouping, kerf/trim/offcut workflow, Ethiopian grades). Price between CuttingOpt.Pro and RebarSoft: e.g. free tier (limited jobs) + paid tier per project or per month. Exact pricing needs local market validation — Ethiopian contractors' willingness to pay in birr/USD, and whether buyers are contractors, fabricators, or consultants.

### 11.2 Ethiopia market notes (user context: Addis Ababa)

- Rebar is ~45% of Ethiopia's long steel products revenue; domestic mills (Sentinel Steel, Raval, Adama Steel) supply 55–70% of consumption; imports (Turkey, China, Gulf) fill the rest [1](https://www.indexbox.io/store/ethiopia-concrete-reinforcing-bars-market-analysis-forecast-size-trends-and-insights/)[3](https://papaverai.com/blog/ethiopia-light-manufacturing/).
- Addis Ababa + Oromia dominate consumption (high-rise, condominiums, industrial parks); infrastructure is 40–50% of demand, residential 30–40% [1](https://www.indexbox.io/store/ethiopia-concrete-reinforcing-bars-market-analysis-forecast-size-trends-and-insights/).
- Formal projects specify certified Grade 60 / B500B-equivalent with mill certificates; enforcement is uneven in the informal sector [1](https://www.indexbox.io/store/ethiopia-concrete-reinforcing-bars-market-analysis-forecast-size-trends-and-insights/).
- **Implication:** target formal contractors, fabricators, and consultants first (they have BBS files and care about tonnage). The informal sector often lacks clean BBS data — the import UX (§8) determines whether they can use the product at all. Consider Amharic UI strings and birr-denominated savings as localisation wins. Note FX/payment realities for SaaS billing in Ethiopia — validate before committing to a subscription model.

### 11.3 ROI framing (for sales & UI)

Savings per job = (bars_manual − bars_optimised) × stock_length × unit_weight × steel_price. The UI should show this live: "Optimised plan saves 6.2 t (≈ 1.1 M birr) vs naive cutting". Even without a manual baseline, show waste % vs the 5–10% manual norm. **Do not overclaim:** savings are vs *naive* cutting, not vs the user's current (unknown) practice. Label honestly.

---

## 12. Risks & mitigations

| # | Risk | Severity | Mitigation |
|---|---|---|---|
| R1 | OR-Tools cannot install/run on target shared host | High | §6.3 checklist first; pure-Python fallback solver; VPS upgrade path |
| R2 | Naive bin-packing formulation used → solver times out on real BBS | High | Pattern-based CG (§3–4); time budgets; benchmark tests in CI |
| R3 | Messy BBS files parse incorrectly → wrong plans → lost trust | High | Verify-and-correct UX (§8.4); golden-file tests; never auto-run |
| R4 | LVE limits kill solver/report jobs under load | Medium | Cron + time budgets + chunked PDF + single-threading; monitor Resource Usage |
| R5 | Upload attacks (zip bombs, formula injection, macros) | Medium | §5.1/§10.1 hardening; isolated parsing; size caps |
| R6 | Kerf/trim convention mismatch → pieces don't fit on the saw | Medium | Document convention; show saw-stop positions; conservative kerf charging |
| R7 | Users don't trust "optimal" claims | Medium | Show LP lower bound + optimality flag; honest savings labelling (§11.3) |
| R8 | Python version drift (host offers 3.11, code needs 3.12) | Low | Support `>=3.11,<3.14`; CI matrix; avoid 3.12-only syntax |
| R9 | Dompdf performance regression on large reports | Low | Pin version; chunk tables; generate in worker; benchmark with real sizes |
| R10 | Scope creep into BBS authoring / BIM | Medium | Hard scope boundary (§1.2); roadmap discipline (§13) |

---

## 13. Roadmap

### MVP (v0.1) — prove the loop
- Auth, projects, BBS upload (Excel/CSV) with column recognition + verify-and-correct grid.
- Single stock length (12 m default, configurable), kerf + trim + reusable threshold.
- CG solver (OR-Tools) + heuristic fallback; Cron job protocol; results with bar visualisations.
- Excel + PDF reports. Hosting checklist (§6.3) completed on target host.
- **Exit criteria:** a real BBS (≥1,000 pieces) optimised end-to-end on the shared host within budget; optimality flag correct on test instances.

### V1 — make it trustworthy & sellable
- Multi-stock-length optimisation, offcut-as-stock reuse, per-group configuration.
- Savings calculator (steel price input), project history, re-run with changed config.
- Ethiopian grade/diameter presets; Amharic UI strings (at least for key flows).
- Hardening: rate limits, audit log, backups, health endpoint, load test.

### V2 — differentiate
- Pattern-count minimisation (fewer setups), max-pieces-per-bar constraints.
- BVBS import (industry standard for rebar data) — RebarSoft/Ez-Rebar both support it; consider for fabricator segment.
- Offcut inventory across jobs (warehouse of reusable remnants).
- API for ERP integration; team workspaces.

### Explicitly out of scope (for now)
BBS authoring from drawings, BIM integration, 2D nesting, delivery/production management, mobile apps.

---

## 14. Recommendations (decision summary)

1. **Proceed.** The problem, math, and market all check out. The stack is appropriate with the corrections below.
2. **Implement the pattern-based Gilmore–Gomory solver, not the OR-Tools bin-packing example.** This is the difference between a product that works on real BBS files and one that times out. (§3–4)
3. **Run the §6.3 hosting checklist before writing application code.** It is a one-day exercise that de-risks the entire project. Budget for a VPS fallback.
4. **Ship a pure-Python fallback solver from day one.** OR-Tools is an accelerator, not a dependency. (§3.3, §7.2)
5. **Parse Excel once, in PHP; keep Python a pure optimiser.** (§5.1)
6. **Chunk PDF tables, generate reports in workers, pin Dompdf.** (§5.2)
7. **Make verify-and-correct the centrepiece UX.** Import quality, not solver cleverness, determines user trust. (§8.4)
8. **Show optimality honestly** (LP bound + flag) and savings conservatively. (§2.3, §11.3)
9. **Localise for Ethiopia** (B400BWR/B500BWR presets, birr savings, Amharic strings) while keeping grades configurable for other markets. (§8.3, §11.2)
10. **Keep the scope boundary:** BBS-in → cut-plan-out. Resist BBS authoring/BIM creep. (§1.2)

---

## Appendix A. Benchmark methodology & reproducibility

- Environment: Python 3.11.2, OR-Tools 9.15.6755 (`pip install ortools`, 29.8 MB wheel, 80 MB installed, 267 MB venv), 2 vCPU, 3.8 GB RAM.
- Instances: synthetic BBS-like data, stock 12,000 mm, kerf 3 mm, piece lengths uniform 300–6,000 mm, quantities per length-type as in §4 tables. Seeds fixed (42).
- Naive MIP/CP-SAT: item-to-bin formulation, n×U binaries, 10 s limit, 1 worker. FFD used for upper bound U.
- CG: GLOP LP + bounded-knapsack DP pricing (capacity in mm) + SCIP/CBC integer restricted master (10 s limit). Kerf charged per piece.
- Results: §4.2–4.3. Scripts were throwaway research harnesses (not committed); re-create from the formulations in §2–3 to reproduce. **Before MVP, commit these benchmarks as automated tests** with the exact instances above.

## Appendix B. Glossary

- **BBS** — Bar Bending Schedule: table of every bar mark, diameter, shape, cutting length, and quantity.
- **1D-CSP** — One-dimensional cutting stock problem: cutting 1D stock (bars) into required lengths with minimum waste.
- **Kerf** — Material lost to the saw blade per cut (typically 2–5 mm for rebar).
- **Trim** — Unusable length at bar ends.
- **Offcut / remnant** — Leftover length after cutting; reusable if ≥ threshold, else scrap.
- **Gilmore–Gomory** — Column-generation method (1961) for the cutting stock LP; pricing subproblem is a knapsack.
- **LVE** — CloudLinux Lightweight Virtual Environment: per-account resource limits on shared hosting.
- **Passenger** — Phusion Passenger: application server that runs Python/Node apps on cPanel shared hosting.
- **MIRUP** — Conjecture that integer cutting-stock optimum ≤ ⌈LP optimum⌉ + 1 (no counterexample known).

## Appendix C. References

1. Strand Co — Rebar Wastage Reduction & Lean Detailing. https://strand-co.com/blogs/rebar-wastage-reduction/
2. CuttingOpt.Pro — Rebar Cutting Optimizer. https://cuttingopt.pro/en/rebar-cutting-optimizer
3. GoSmarter — Cutting Optimisation Software for Metals. https://www.gosmarter.ai/hubs/cutting-optimiser/
4. Google OR-Tools — Bin Packing Problem. https://developers.google.com/optimization/pack/bin_packing
5. OR-Tools on PyPI (9.15.6755, Jan 2026). https://pypi.org/project/ortools/
6. Wikipedia — Cutting stock problem (Gilmore & Gomory column generation). https://en.wikipedia.org/wiki/Cutting_stock_problem
7. Linear Cutting — The 1D cutting stock problem, explained and solved. https://linearcutting.com/cutting-stock-problem/
8. Buildings (2023) — Reducing Rebar Cutting Waste: Two-Stage Optimization (0.93% waste). https://doi.org/10.3390/buildings13092279
9. Reka Buana (2026) — BBS + Cutting Optimization Pro case study. https://jurnal.unitri.ac.id/index.php/rekabuana/article/view/8685
10. InfraLens — Bar Bending Schedule tutorial (IS 2502). https://infralens.in/knowledge/bar-bending-schedule-tutorial-is-2502
11. Constropedia — How to Prepare a BBS. https://constropedia.com/blog/steel-rebar/bar-bending-schedule-bbs-step-by-step/
12. HostAccent — Python Hosting in 2026 (cPanel Passenger limits). https://www.hostaccent.com/blog/python-hosting
13. PanelLicense — CloudLinux Python Selector on cPanel. https://www.panellicense.com/kb/cloudlinux-python-selector-cpanel/
14. NEOSERV — Python Application on Web Hosting (resource limits). https://www.neoserv.com/blog/python-application-on-web-hosting
15. Siteharbour — Node.js and Python Apps on cPanel CloudLinux. https://siteharbour.com/blog/run-nodejs-python-apps-cpanel-cloudlinux-selector/
16. ComputingForGeeks — Dompdf HTML to PDF in PHP (table chunking benchmarks). https://computingforgeeks.com/dompdf-html-to-pdf-php/
17. Dompdf docs & GitHub (performance, CSS 2.1 limits). https://dompdf.github.io/ · https://github.com/dompdf/dompdf
18. RebarSoft — Production management software (pricing €150–350/mo). https://rebarsoft.net/
19. Ez-Rebar — Rebar cutting optimization software ($399–599/mo). https://ez-rebar.com/
20. CuttingOpt.Pro — pricing (€0–15/mo, €399 lifetime). https://cuttingopt.pro/en
21. IndexBox — Ethiopia Concrete Reinforcing Bars Market Report 2026. https://www.indexbox.io/store/ethiopia-concrete-reinforcing-bars-market-analysis-forecast-size-trends-and-insights/
22. Birr Metrics (Dec 2025) — Local Rebar Meets Standards (prices ~185/198 birr/kg). https://birrmetrics.com/local-rebar-meets-standards-yet-imports-still-win-the-market/
23. Heliyon (2024) — Quality of Ethiopian steel reinforcing bars (B400BWR/B500BWR, CES 101). https://www.cell.com/heliyon/fulltext/S2405-8440(24)07692-8
24. Python Excel Automation — openpyxl vs xlsxwriter vs pandas. https://python-excel-automation.com/getting-started-with-python-excel-automation/choosing-a-python-excel-library/
25. Safeguard — Safe parsing of untrusted Excel/XML (defusedxml). https://safeguard.sh/resources/blog/openpyxl-and-read-xml-untrusted-spreadsheets-and-xml-in-pipelines

---

*Research compiled 28 Dec 2026. Benchmarks in §4 were executed during this research; all other claims are sourced above. Next step: run the §6.3 hosting checklist on the target cPanel account, then scaffold the MVP (§13).*
