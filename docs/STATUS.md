# Project status

**Updated:** 2026-12-28 · **Mode:** PC-independent sandbox work; current target is a small VPS (2 vCPU / 2 GB RAM starting profile, measured scaling to 4 vCPU / 8 GB RAM) · **Active scope:** ADR-0041 PHP 8.2/Laravel 12 rollback plus ADR-0040 anonymous private browser/device workspaces and remaining client/environment validation · **Next action:** obtain native PHP 8.2 target and hosted integration evidence; no further lockfile regeneration is required for this rollback. Runtime: [ADR-0041](ADR/0041-php-8-2-laravel-12-rollback.md); workspace policy: [ADR-0040](ADR/0040-anonymous-private-workspaces.md); hosting/dependency delivery: [ADR-0039](ADR/0039-self-contained-composer-small-vps.md); operations: [AUTH-OPS.md](AUTH-OPS.md).

This is the only file that answers "where are we?". If it disagrees with another
document, this one wins until corrected.

---

## 1. Phase

**ADR-0040 is the current product decision:** remove sign-in/sign-up/account
requirements so users can browse the web or install the app and start
immediately. React and Flutter use anonymous **private** workspaces; backend
owner checks remain. Legacy Fortify/Passport/Clerk compatibility is retained for
review/rollback but is not required by current clients.

**ADR-0041 is the current runtime decision:** restore PHP `>=8.2` with Laravel
`^12.0`, while preserving the later landing/brand and anonymous-workspace work.
The Composer-generated lockfile pins Laravel `12.78.0`; Actions generated and
verified the lockfile/vendor tree. The selected small VPS remains the deployment
target, but its provider and access are not confirmed.

Current direction on 2026-12-28: the user selected the `compatible-php82`
rollback scope. The earlier suggestion to select PHP 8.3, 8.4, or 8.5 and the
results below belong to the superseded Laravel 13 checkpoint; they do not prove
this rollback on a native target.

### Historical user-provided target evidence — earlier PHP 8.3/Laravel 13 checkpoint

These results were supplied by the user; the agent has not independently rerun
those target commands. No credentials were included. They are retained as history
and are not current validation of the PHP 8.2/Laravel 12 rollback.

- **Runtime:** PHP 8.3.16; storage and PHP-version checks passed. The initial
  probe reported missing `pdo`, while the user also reported that Composer's
  platform check confirmed `ext-pdo` and Laravel booted and connected successfully.
  The case-insensitive probe correction is committed as `04d8040`; a target rerun
  is still required; the requested staging/cPanel probe rerun and saved output
  are pending.
- **Backups and migration:** before migration, the user created a database dump
  with 14 table definitions (reported SHA-256 prefix `1382D18DB37A…`) and a storage
  archive (reported SHA-256 prefix `FF27FDF72BA6…`). `tools/migrate.php` applied
  `0005_laravel_auth_compatibility.sql`; final status was **5 applied, 0 pending**.
- **Laravel:** `artisan --version`, `about`, and `route:list` succeeded with
  Laravel 13.50.0 on PHP 8.3.16 and 9 routes at that earlier checkpoint. No
  Fortify or Passport routes were registered then; the current custom route
  layer has since been added and needs a fresh target route list. Through
  Laravel's HTTP kernel, `/up` and `/api/health` both returned
  200, with engine and database healthy.
- **Earlier live legacy application:** `http://127.0.0.1:8080/api/health`
  returned 200 / `ok` before the cutover. Live `/up` then returned 404 because
  the old front controller was serving HTTP. After the approved repository
  cutover, `public/index.php` dispatches to Laravel; a fresh hosted `/up` and
  route smoke result is still required.

### Historical parallel-branch verification — 2027-01-02

The parallel `origin/main` documentation commit `7b42965` recorded native PHP
8.3.16, local MariaDB, binary-UUID, and legacy front-controller checks before
ADR-0040. Those results remain in Git history and are not current validation of
the anonymous workspace, its route set, or a hosted target.

| Phase | State | Gate to leave it |
|---|---|---|
| 0 — runtime and dependency readiness | **doing**: the PHP 8.2/Laravel 12 lockfile and vendor tree are generated and Actions-verified; the selected native target probe and integration evidence are pending | Actual selected-target `php tools/target_check.php` PASS plus saved Apache/vendor/email/`proc_open` evidence, migration and `/api/health` evidence |
| 1 — spreadsheet ingestion | **built; real-file accuracy coverage remains** | ≥ 95% auto-mapping on the agreed real files; 2,000 rows within budget |
| 2 — optimiser integration | **built; target process execution remains to be proven** | 20 schedules end-to-end on an available target, zero failed jobs, labels verified |
| 3 — results and exports | **built** | Results screen, drawings, cutting list, browser printing, CSV, XLSX and PDF verified on the target |
| 4 — hardening and release candidate | **doing**: guest ownership/CSRF negative tests, recovery/key runbooks and the no-account React/Flutter source changes are present; hosted security/rollback evidence remains | Security pass + deployment runbook + target recovery evidence |
| 5 — small-VPS deployment | **target selected; provider/access and probes pending** | VPS probe gates G1–G10 pass; backup and rollback proven |

---

## 2. Hosting gates — small-VPS readiness, not a PC gate

The current target is a small VPS starting at 2 vCPU / 2 GB RAM, with measured
scaling headroom up to 4 vCPU / 8 GB RAM. A VPS provides more control but still
needs proof that its web-facing PHP can start Python and access MariaDB. The
provider, final size, credentials and server access have not been supplied.
Shared hosting remains an optional later target.

| # | Gate | Status |
|---|---|---|
| G1–G10 | `proc_open` family, Python, OR-Tools, memory, timeouts, uploads, 5,000-piece solve, 45 s child, end-to-end | **PENDING — actual VPS provider/access required** |

The probe (`tools/hosting_check.php` + `.py`) is ready. Run it through the
selected target's shell and, where supported, its web SAPI:

```bash
php tools/hosting_check.php --bench --long --python=/absolute/path/to/python
```

Save the JSON under `docs/hosting-evidence/`, then remove the diagnostic probe
from the public server. Exact commands: `docs/hosting-evidence/README.md`.
A CLI-only pass does not prove the web SAPI; a sandbox or Actions pass does not
prove the selected VPS.

---

## 3. Done

| What | Evidence |
|---|---|
| Architecture and current direction | ADR-0040 preserves no-account private browser/Flutter workspaces; ADR-0041 records the PHP 8.2/Laravel 12 runtime rollback without reverting later product work |
| PHP 8.2/Laravel 12 rollback | Commits `0ad350d`, `ffae1b2`, `e6aeaf3`, and `eca98ef`; Actions runs `53284370216` and `53284455592` generated and verified the locked dependency tree |
| Composer delivery workflow | `.github/workflows/composer-dependencies.yml` uses PHP 8.2 for locked installs and explicit updates; `composer.lock` and `vendor/` are committed |
| Laravel upgrade and target runbook | `docs/LARAVEL-UPGRADE.md`: backups, dependency audit, canonical target probe, staging checks, small-VPS differences and rollback |
| Pattern-based solver and Python CLI | `optimizer/`; correctness, accounting and optimality tests |
| PHP application core | `app/`, `public/index.php`, `bootstrap/autoload.php`; Laravel dispatch is active in the repository, with `legacy/index.php` reserved for explicit rollback |
| **Legacy PHP logic suite** | **327 tests / 2,491 assertions / 0 failures**, PHP-WASM 8.2.37; known storage-writability warning |
| **PHP syntax** | **183 files / 0 failures** in PHP-WASM 8.2.37; full native target lint remains pending |
| **Laravel guest/auth/Passport/cutover feature suite** | **58 tests / 333 assertions / 0 failures** in PHP-WASM 8.2.37 with Laravel 12; not native-target, MariaDB, browser, or hosted evidence |
| **Front-controller smoke** | Laravel and `LEGACY_FRONT_CONTROLLER=1` rollback both passed in PHP-WASM 8.2.37 with `status=degraded` using an isolated test environment; no native target or usable target database pass |
| **Laravel boot and route discovery** | PHP-WASM 8.2.37 reported Laravel `12.78.0`; `artisan route:list --except-vendor` found **46 routes**. `artisan about` remains blocked by WASM's missing `proc_open` |
| **Recovery and key drills** | `StorageArchiveTest` **3 tests / 10 assertions** passed; storage round trip, unsafe-permission rejection and traversal rejection passed; key checker returned `ok: true` for valid fixtures |
| **Python suite** | **118 tests passed** with pinned OR-Tools 9.15.6755 and openpyxl wheels; GLOP/SCIP/CBC available; target execution remains pending |
| **Frontend** | Typecheck, **13/13** frontend tests, and production Vite build passed after the rollback; real browser rendering remains unverified |
| Frontend consistency | `tools/check_frontend.py`: 0 problems |
| Documentation checks | `tools/check_docs.py`: 0 problems |
| Laravel foundation and no-account client cutover | Bootstrap/configuration and Laravel project adapters are present. React account gates are removed and browser guests use private sessions; Flutter opens directly with persisted guest capabilities. Legacy Fortify/Passport/Clerk compatibility remains for review/rollback, not a current-client prerequisite |
| Anonymous workspace support | `rebarcut.guest_owner_id` browser sessions and random `guest_…` Flutter capabilities are preserved; guest isolation, malformed-token, and retired-page regressions are present; real browser/device behavior remains unverified |
| Additive schema compatibility | `0005_laravel_auth_compatibility.sql`, binary-UUID user/token/client-owner/device-code adapters and regression tests are present; the earlier user-reported migration result belongs to the historical Laravel 13 checkpoint and current MariaDB integration remains pending |

---

## 4. Verification matrix — what is actually proven

Claims below distinguish executed checks from unexecuted target checks. PHP-WASM
results are sandbox evidence, not native PHP/Composer/PDO/web-SAPI or hosted
validation.

| Area | Verified? | How | Notes |
|---|---|---|---|
| PHP logic | **Yes, sandbox** | `tests/php/run.php` in PHP-WASM 8.2.37 | **327 tests / 2,491 assertions / 0 failures**; known storage-writability warning |
| Guest/auth/Passport/cutover features | **Yes, sandbox** | `vendor/bin/phpunit --configuration phpunit.xml` in PHP-WASM 8.2.37 with Laravel 12 | **58 tests / 333 assertions / 0 failures**; includes the Laravel 12 CSRF path, guest upload/history, exports, session/XSRF persistence, and retired-page coverage; not native PHP, MariaDB, browser, Android, or hosted evidence |
| Front-controller smoke and rollback | **Yes, sandbox** | `tests/php/smoke.php` through `public/index.php`, plus `LEGACY_FRONT_CONTROLLER=1` in PHP-WASM 8.2.37 with an isolated test environment | Both passed with `status=degraded`; no native target database or web-SAPI pass |
| Recovery and OAuth key checks | **Yes, sandbox only** | `StorageArchiveTest`, `tools/storage_archive.php`, `tools/passport_key_check.php` | Round trip, safe modes, unsafe permissions and traversal rejection passed; MariaDB restore and hosted rollback remain unexecuted |
| PHP syntax | **Yes, sandbox** | `token_get_all(..., TOKEN_PARSE)` over app/bootstrap/config/public/routes/tools/tests/legacy in PHP-WASM 8.2.37 | **183 files / 0 failures**; full native target lint remains pending |
| Native targeted compatibility tests | **Historical** | Dependency-free tests via the minimal native PHP 8.4.5 CLI | **13 tests / 47 assertions / 0 failures**; not a PHP 8.2 target result |
| Laravel 13 Eloquent query bindings | **Historical only** | Downloaded Laravel 13 model/builder source with a non-executing connection | Scalar and multi-key `find`/`findMany`, negated keys, and a Passport-compatible trait probe passed; superseded for the current Laravel 12 target and not a database/full-boot pass |
| Native PHP probe | **No current PHP 8.2 target pass** | Actions run `53284455592` passed locked PHP 8.2 installation, PHP tests, and strict validation | GitHub Actions is not the selected VPS/web SAPI; the earlier minimal native PHP 8.4.5 probe reported missing extensions and is historical |
| Python solver/reader/health tests | **Yes, sandbox** | Temporary CPython 3.11 environment with pinned wheels | **118 tests passed**; OR-Tools 9.15.6755 and GLOP/SCIP/CBC available; target child-process execution remains pending |
| Frontend | **Yes, sandbox** | `npm run typecheck`, `npm run test:frontend`, `npm run build` | **13/13 tests**, production bundle succeeded; real browser rendering remains unverified |
| Documentation and frontend consistency | **Yes** | `tools/check_docs.py`, `tools/check_frontend.py` | 0 problems in each |
| Migration planning and compatibility logic | **Yes** | Pure PHP tests over the real SQL files | Not a MariaDB execution |
| Migration SQL executed against MariaDB | **Historical user-reported** | User reports `tools/migrate.php` applied `0005` at the earlier Laravel 13 checkpoint; final status 5 applied/0 pending | Backup prefixes `1382D18DB37A…` and `FF27FDF72BA6…`; not current PHP 8.2/Laravel 12 validation |
| Database access (PDO) | **Historical user-reported** | User reports Laravel boot and successful database connection at the earlier PHP 8.3 checkpoint | Current PHP 8.2 target PDO and database checks remain pending |
| Composer / lockfile and vendor | **Yes, Actions** | Runs `53284370216` and `53284455592` passed PHP 8.2 generation/locked installation, PHP tests, and `composer validate --strict` | Real `composer.lock` and `vendor/` committed; Laravel `12.78.0`, Fortify `1.45.0`, Passport `13.15.0`, Socialite `5.33.0`, PhpSpreadsheet `5.14.0`, Dompdf `3.1.6` |
| Laravel boot and route list | **Yes, sandbox; native target pending** | PHP-WASM 8.2.37 ran `artisan --version` (Laravel `12.78.0`) and `artisan route:list --except-vendor` (**46 routes**) | `artisan about` could not complete because WASM lacks `proc_open`; fresh native target boot and HTTP-kernel `/up`/`/api/health` evidence are required |
| Laravel route discovery | **Yes, sandbox; target audit pending** | PHP-WASM 8.2.37 route list and the Laravel 12 feature suite | Legacy Fortify/Passport POST routes remain compatibility-only; current guests use project routes and old GET account pages redirect to `/app`; confirm the same routes on the target |
| Small VPS behavior | **No** | Provider and server access are not confirmed | No hosted claim; actual target and web-SAPI evidence required |
| Real browser and hosted end-to-end flows | **No** | No browser/target flow executed here | Must be recorded separately |

Rule: no document may claim a green result for a row marked No until the command
has actually run and its output is recorded here.

---

## 5. Next (in order)

| ID | Task | Owner / environment |
|---|---|---|
| P7-02 | Configuration-driven requirements and upgrade runbook | **done** — code, tests and `docs/LARAVEL-UPGRADE.md` |
| P7-03 | Prove an available PHP 8.2+ runtime and Composer | PHP-WASM 8.2.37 suite and both probe entry points pass; Actions PHP 8.2 locked checks pass. Selected native target probe, Composer/vendor deployment, Apache routing, email, MariaDB, and web-SAPI `proc_open` evidence remain pending |
| P7-04 | Install and lock Laravel dependencies | **done for the requested rollback lockfile** — Actions runs `53284370216` and `53284455592` generated and verified Laravel `12.78.0` with the committed vendor tree; native target validation remains in P7-03/P7-05 |
| P7-05 | Validate the Laravel foundation in staging | **doing** — PHP-WASM 8.2.37 booted Laravel 12.78.0, found 46 routes, and passed both smoke modes with degraded health. Native PHP 8.2/Laravel 12 boot, MariaDB, email, and hosted `/up`/route checks remain |
| P7-06 | Validate additive schema and binary-UUID integration | **doing** — migration regression coverage is present; PHP-WASM 8.2.37 legacy suite passes **327/2,491**. Earlier migration reports are historical; `0006` and current binary-UUID MariaDB integration remain |
| P5-01 | Select the current deployment environment | **done** — small VPS shape and starting profile selected; provider remains unconfirmed |
| P7-07 | Legacy Fortify account compatibility | **deferred for current guests** — no account flow is required; legacy source/tests remain for rollback and are not advertised in React/Flutter |
| P7-08 | Legacy Passport compatibility/maintenance | **deferred for current guests** — active Flutter uses opaque guest capabilities; legacy PKCE/guard/token maintenance remains compatibility-only |
| P7-09 | Immediate React guest workspace | **source implemented; sandbox verified** — account gates removed, private session/XSRF owner resolution and old-page redirects pass; real browser/target smoke remains |
| P7-10 | Direct Flutter guest workspace | **doing / environment blocked** — direct workspace and guest-token source/tests are present; Flutter/Dart SDK, pub packages and Android device are unavailable |
| P7-11 | Workspace and legacy-auth hardening | **doing** — guest/session/CSRF/ownership/upload/export regressions pass in **58 tests / 333 assertions** on PHP-WASM 8.2.37/Laravel 12. Provider-side legacy revocation and current native-target/hosted cases remain |
| P7-12 | Recovery and upgrade operations | **doing** — storage/key drills and runbooks are present; guest limitations are documented; MariaDB restore, legal/cost confirmation and hosted rollback remain |
| P7-13 | Validate clients and backend in available environments | **doing** — PHP-WASM 8.2.37 legacy/feature suites, both smoke modes, React typecheck, **13/13** frontend tests, production build, and docs checks pass; real browser, native-target and Flutter/Android flows remain |
| P0-07 | Collect 3–5 anonymised real BBS files | user input for importer accuracy; not a PC setup gate |

---

## 6. Blocked

| Item | Blocked by | Owner |
|---|---|---|
| Native PHP 8.2/Laravel 12 target probe and remaining binary-UUID/integration evidence | No selected native target result has been supplied; run `php tools/target_check.php` and record the raw output | user-provisioned target; agent records results |
| Selected target host gate and future dependency updates | Raw `php tools/target_check.php` output plus Apache routing, Composer/vendor, email, and web-SAPI `proc_open` evidence has not been supplied; the requested rollback lockfile itself is already complete | target owner; agent reviews before future updates or deployment claims |
| Any small-VPS compatibility claim | Provider, credentials and server access are not confirmed | target owner when available |
| Phase 1 real-file accuracy completion | 3–5 anonymised real BBS fixtures are still needed | user input, independent of PC setup |
| Flutter guest/device validation | Flutter/Dart SDK, pub packages and an Android device are unavailable; no native analyze/test/build or real-device result is claimed | user-provisioned Flutter/Android environment |
| Hosted React and `/api` smoke | No hosted deployment, real-browser flow or target API smoke has been executed; hosting remains deferred | target owner deployment and browser/target evidence |
| MariaDB restore and hosted rollback | No MariaDB/target backup-restore or rollback evidence has been executed | user-provisioned target; agent records raw evidence |
| Frontend dependency audit | `npm audit` reports Vite 5.4.21 critical and esbuild moderate; the suggested Vite 8 fix is a major upgrade and was not applied | dependency owner review, tested upgrade and target validation |

---

## 7. Baseline metrics (do not regress)

Sandbox: 2 vCPU, CPython 3.11.2, OR-Tools 9.15.6755 — `docs/BENCHMARKS.md`.

| Metric | Baseline | Budget | Hard limit |
|---|---|---|---|
| Solve, 5,001 pieces / 1 group / 12 lengths | 1.24 s | ≤ 10 s | 30 s |
| Solve, 9,998 pieces / 1 group | 2.85 s | ≤ 10 s | 30 s |
| Solve, realistic multi-group 9,998 pieces | 1.96 s | ≤ 3 s | 30 s |
| Python peak RSS (worst seen) | 112 MB | ≤ 200 MB | 512 MB |
| PHP unit suite | 317 tests, 2 432 assertions, ~1.3–3.5 s across PHP-WASM 8.3.38 runs | < 3 s | 30 s |
| Front-end bundle | 219 kB JS (66 kB gzip) + 34 kB CSS | < 250 kB JS | 500 kB |
| Excel export (12 m, 23 bars) | 61 kB, opens in 0.1 s with openpyxl | < 2 MB | 10 MB |
| PDF export (12 m, 23 bars) | 3 pages, 34 792 B, built in 114–221 ms (wasm) | ≤ 200 kB | 10 MB |
| PDF export (6 m, 52 bars) | 4 pages, 51 307 B | ≤ 200 kB | 10 MB |
| PDF export, 2 000 bars | 73 pages, 2 113 901 B, 1.6 s (wasm) | ≤ 5 MB, ≤ 10 s | 20 MB, 30 s |
| Plan alternatives, Ø16 group | 13 patterns, 10 minimum-bar plans, 66 ms | < 1 s | 5 s |
| Reading a 2 000-row workbook (XLSX, as a child process) | 437 ms median (393–466; 169 ms parse + ~270 ms interpreter/openpyxl) | ≤ 2 s | 10 s |
| Reading a 10 000-row workbook (XLSX) | 1 001 ms median | ≤ 5 s | 20 s |
| Python unit suite | 118 tests passed, ~6–11 s with pinned wheels | < 15 s | 30 s |
| Optimality claims verified vs exact MIP | 616/616 | 100% | 100% |

The final PHP-WASM run took 3.519 s, above the `<3 s` target budget; earlier
runs were 1.268–1.457 s. It also emitted a non-fatal storage-writability
warning while all 317 tests passed. Rebenchmark on the selected target rather
than treating either sandbox timing as a hosting result.

---

## 8. Decisions and open questions

1. ~~Report layout: page per bar or page per pattern type?~~ Answered: **neither** — one
   continuous numbered bar list, one block per bar, never split across a page
   ([ADR-0015](ADR/0015-the-printed-plan.md)).
2. ~~Weights in kg alongside mm (`d²/162`)?~~ Answered: **yes, as small print** — one mass
   line on the summary plus a `kg` column per diameter; millimetres stay primary (ADR-0015).
3. ~~Multiple sheets per optimisation?~~ Answered: **one deliverable per file** — a
   4-sheet workbook or a 3-page PDF, never one file per diameter (ADR-0015).
4. ~~Offcut threshold per account, per diameter, or per saw?~~ Answered: **per plan,
   operator-set**, default 1 000 mm, printed in the *Rules* line (ADR-0015). Same
   answer added 5 mm kerf and 20 mm end trim as the plan defaults.
5. Largest realistic BBS in pieces — is `MAX_ROWS=20000` generous or tight?
6. Single-tenant per installation, or several companies?
7. ~~Database target: MariaDB 11.4 or MySQL 8?~~ Answered: **MariaDB 10.4+ is the
   compatibility floor; 11.4 is a supported target**. The earlier PC record is
   historical. The migration SQL avoids 10.6+ syntax and is written for the
   older supported server.

---

## 9. Session log

Newest first. One entry per session; facts and file paths. Earlier entries are
historical; ADR-0038 supersedes their local-PC and deferred-hosting sequencing,
ADR-0039 records the small-VPS/dependency-delivery decisions, ADR-0040
supersedes the earlier account-required React/Flutter flows, and ADR-0041
supersedes their earlier PHP/Laravel runtime guidance.

### 2026-12-28 — agent — PHP 8.2/Laravel 12 rollback and current documentation
- Did: preserved ADR-0040 anonymous private `/app` workspaces and later landing/brand work; restored PHP `>=8.2` with Laravel `^12.0`; added ADR-0041; retained the old probe class/command only as deprecated compatibility interfaces; replaced the Laravel 13 CSRF class with Laravel 12's `ValidateCsrfToken` while preserving Bearer exemptions; updated current setup, runbook, structure, operations, task, and status guidance. No further lockfile regeneration was performed.
- Verified: Actions runs `53284370216` and `53284455592` generated and verified the PHP 8.2/Laravel `12.78.0` lockfile/vendor tree, including locked installation, PHP tests, and strict Composer validation. PHP-WASM 8.2.37 ran **327 tests / 2,491 assertions / 0 failures** and **58 tests / 333 assertions / 0 failures**; both probe entry points passed; **183 PHP files / 0 syntax failures**; both front-controller smoke modes passed with degraded health; Laravel `12.78.0` booted and route discovery found **46 routes**; frontend typecheck, **13/13 tests**, and production build passed. Documentation and frontend consistency checks passed with 0 problems. `artisan about` was not a pass because WASM lacks `proc_open`.
- Not verified: native selected-VPS PHP 8.2/Laravel 12 boot, MariaDB migration/backup/restore, web-SAPI Python execution, real-browser flows, Flutter/Android device flows, or hosted deployment/rollback. Earlier PHP 8.3/Laravel 13 results remain historical and are not evidence for this rollback.
- Next: obtain raw native target and hosted integration evidence; do not regenerate the lockfile unless a separate approved dependency update is requested.

### 2026-12-28 — agent — final no-account sandbox verification
- Did: completed the legacy route review and workspace-label cleanup; added route-level guest upload/history and CSV/PDF/XLSX export isolation coverage. `SchedulesApiFactory` now accepts an optional reader for the recorded test double while retaining the real Python runner by default. Flutter first-use token creation now shares one in-flight operation, and its picker matches the server's `.xlsx`/`.xlsm`/`.csv` formats.
- Verified: PHPUnit **58 tests / 333 assertions / 0 failures**; legacy **327 tests / 2,489 assertions / 0 failures**; PHP syntax **143 files / 0 failures**; React typecheck, **13/13 frontend tests**, production build, frontend/docs checks, `git diff --check`, and front-controller smoke passed (`status=degraded` in PHP-WASM).
- Not verified: native PHP/MariaDB target behavior, real browser upload/export flow, Flutter analyze/test, Android build, real-device guest flow, or hosted deployment/validation. No commit, push, deployment, migration, or hosted rollout was made.
- Next: run the remaining browser/device and target checks when those environments are available; retain legacy POST/Passport routes only as explicit rollback compatibility, not as current-client requirements.

### 2026-12-28 — agent — no-account private browser and Flutter workspaces
- Did: removed React sign-in/sign-up/account gates and Flutter Clerk/account UI; added persistent private browser guest owners and random `guest_…` mobile capabilities; retained backend owner/RBAC checks and legacy compatibility for explicit rollback. Old account GET pages and SPA auth bookmarks go to `/app`; session-less middleware requests fail closed instead of changing owner.
- Did: added ADR-0040 and reconciled README, API/setup/operations docs, `.env.example`, TASKS and this status record. Guest `/api/auth/me` returns `user: null`; current clients do not call legacy login/register/OTP/Google/Passport routes.
- Verified: PHPUnit **55 tests / 312 assertions / 0 failures**; legacy **327 tests / 2,489 assertions / 0 failures**; PHP syntax **143 files / 0 failures**; React typecheck, **12/12 frontend tests**, production build, frontend consistency and docs checks passed. Laravel and explicit legacy rollback smoke both passed with `status=degraded` in PHP-WASM.
- Not verified: native PHP/MariaDB target behavior, real browser upload/export flow, Flutter analyze/test, Android build, real-device guest flow, or hosted deployment/validation. No commit, push, deployment, migration, or hosted rollout was made.
- Next: run the remaining browser/device checks when those environments are available; review legacy POST/Passport routes only as rollback compatibility, not as current-client requirements.

### 2026-12-28 — agent — non-hosting checklist hardening pass
- Scope: the user confirmed the ADR-0034 architecture (React Fortify sessions, Flutter Passport PKCE backend, Passport's own guard), excluded optional 2FA and React Admin, and deferred hosting/deployment work. Flutter remains on Clerk pending separate approval and an available Flutter/Dart environment; deferred hosting items are not marked complete.
- Did: added regression coverage for signed wrong-issuer JWTs, revoked Passport tokens on project routes, confidential client-secret hashing/hiding, login and OTP rate limits, and refusal to migrate an email owned by another account. Added the public-only `tests/fixtures/clerk-jwt-wrong-issuer.json` fixture and updated `docs/TESTING.md`, `docs/TASKS.md`, and this status record.
- Verified: Laravel feature suite **49 tests / 277 assertions / 0 failures**; legacy suite **327 tests / 2,489 assertions / 0 failures**; PHP syntax **141 files / 0 failures**; frontend typecheck, **16/16 tests**, and production build passed after `npm ci`; both front-controller smoke probes passed with `status=degraded`.
- Remaining non-hosting blockers: real Composer resolution if the `^13.17`/`^13.0` constraint is changed, provider-side Clerk revocation evidence, native MariaDB execution, SMTP/Google delivery, real-browser flows, and Flutter SDK/device validation. No optional feature or Flutter cutover was enabled.
- Next: review those remaining blockers explicitly; do not infer hosting or deployment completion from this pass.

### 2026-12-28 — agent — P7-03–P7-07 prerequisite review
- Did: ran the read-only target probe in PHP-WASM, inspected the locked dependencies and additive schema, discovered routes, and added a migration regression in `tests/php/LaravelCompatibilityTest.php` for `0006`, binary UUIDs, role/password/email preservation, and OTP ownership. No migration, dependency update, deployment, or Flutter cutover was performed.
- Verified: the PHP-WASM probe reported PHP 8.5.14 and passed its PHP/extension/storage gates; route discovery found **45 routes**; PHPUnit passed **45 tests / 251 assertions / 0 failures**; the legacy runner passed **327 tests / 2,486 assertions / 0 failures** with the known storage warning; both front-controller smoke probes passed with `status=degraded`; frontend typecheck, **16/16 tests**, production build, documentation checks (**64 files / 10,472 lines / 0 problems**), frontend consistency, syntax parsing (**141 files / 0 failures**), and `git diff --check` passed.
- Audit: `composer.json` requires `laravel/framework` `^13.17`, while the P7-04 acceptance text says `^13.0`. The existing lock contains Laravel `13.50.0`, Fortify `1.45.0`, Passport `13.15.0`, and Socialite `5.33.0`; the discrepancy remains for review and no lockfile change was made.
- Not verified: native PHP 8.3 target behavior and Composer resolution, MariaDB execution of `0006`, SMTP delivery, live Google OAuth, real-browser flows, Flutter/device flows, or hosted deployment/rollback. The PHP-WASM health smoke result is `degraded`, not a database pass.
- Next: obtain the requested target evidence and resolve the framework constraint discrepancy before P7-04; keep `0006` unapplied until the target migration procedure is approved and evidenced.

### 2026-12-28 — agent — approved React and existing `/api` cutover
- Did: the user approved cutting over React and the existing `/api` routes. `public/index.php` now dispatches to Laravel; the previous implementation is retained outside the web root at `legacy/index.php` for an explicit `LEGACY_FRONT_CONTROLLER=1` rollback. React Clerk widgets and the web `@clerk/react` dependency were replaced with Fortify session, XSRF, registration/verification, profile, password and sign-out forms.
- Did: preserved `/api`, `/api/error-catalog`, `/api/auth/me`, health and owner-scoped schedule/export routes. Browser requests use Fortify sessions and CSRF; Passport uses the workspace scope; the unchanged Flutter client retains verified Clerk Bearer compatibility without falling back to a browser identity.
- Verified: PHPUnit **45 tests / 251 assertions / 0 failures**; legacy runner **327 tests / 2,486 assertions / 0 failures** with the known storage warning; Laravel and legacy rollback front-controller smoke both passed; route discovery found **45 routes**; PHP parse found **141 files / 0 failures**; React typecheck, **16/16 frontend tests**, production build, docs **0 problems**, frontend consistency **0 problems**, and `git diff --check` passed.
- Not verified: native PHP 8.3 target behavior, migration `0006`, MariaDB execution/restore, SMTP delivery, live Google OAuth, real-browser flows, Flutter analyze/test/device flows, hosted deployment or hosted rollback. The PHP-WASM health smoke result is `degraded`, not a database pass.
- Next: deploy only through the reviewed target procedure, rerun the target route list and browser/API smoke tests, and continue P7-10 only with a separate Flutter cutover and an available Android environment.

### 2026-12-28 — agent — selected P7-08–P7-12 authentication and recovery slice
- Did at that checkpoint: added custom Passport authorization-code/S256 PKCE, refresh, Passport guard, scopes, owner-scoped token list/revoke/current-revoke routes and tests; added Fortify session account/profile/password/CSRF endpoints and Laravel project adapters while the legacy live `/api` and React paths were still unchanged.
- Did: added negative coverage for invalid tokens, scopes, revocation, CSRF/CORS, RBAC, ownership, rate limits and safe logs; added the read-only OAuth key checker, storage archive utility, traversal protections and `docs/AUTH-OPS.md` recovery/key/rollback runbook.
- Verified: PHPUnit **43 tests / 233 assertions / 0 failures**; legacy runner **326 tests / 2,470 assertions / 0 failures** with the known storage warning; documentation **0 problems**; frontend consistency **0 problems**; React typecheck, **16/16 frontend tests**, and production build passed after `npm ci`; `StorageArchiveTest` **3 tests / 10 assertions** passed. Key checker accepted valid fixtures and rejected unsafe permissions; a crafted traversal archive was rejected without an outside write.
- Audit finding: `npm audit` reports **2 vulnerabilities** (Vite 5.4.21 critical, esbuild moderate). The recommended Vite 8 major upgrade was not applied; it needs separate review and testing.
- Not verified: native PHP 8.3 target behavior, migration `0006` or MariaDB execution/restore, SMTP delivery, live Google OAuth, React browser cutover, Flutter analyze/test/device flows, selected-VPS gates, or hosted rollback. No commit, push, Actions run, hosted migration, SMTP delivery, live Google OAuth, or Flutter/device validation followed these changes.
- Next at that checkpoint: obtain native/target evidence and separate approval for the legacy `/api` and React cutovers; continue P7-09/P7-10 only with the approved routes and an available Flutter/Android environment. Superseded by the approved-cutover entry above.

### 2026-12-28 — agent — upgrade runbook and host-gate handoff
- Did: expanded the upgrade runbook to cover backups, `composer outdated`, audit and lockfile review, staging tests, migrations, cache/configuration review, rollback, and documentation updates; documented saving the requested `php tools/laravel13_check.php` output and separate Apache/vendor/email/`proc_open` evidence.
- Verified: `git diff --check`, `python3 tools/check_docs.py` (63 files, 0 problems), and `python3 tools/check_frontend.py` (0 problems) passed for the documentation update.
- Blocked: no raw staging/cPanel probe output has been committed or provided in this session. The requested Laravel `^13.0` constraint review and Composer resolution/lock regeneration remain host-gated; existing lock/vendor files were not changed.
- Next: run `php tools/laravel13_check.php` on staging/cPanel, save the raw JSON under `docs/hosting-evidence/`, and provide the additional host-gate evidence for review before the dependency update.

### 2026-12-28 — agent — version-neutral target configuration
- Did: kept `config/laravel.php` as the source for framework/version, PHP floor and extensions; moved evaluation to `TargetRequirements` and added canonical `tools/target_check.php`, with Laravel 13 compatibility wrappers.
- Verified: PHP-WASM 8.5.14 ran **326 tests / 2,466 assertions / 0 failures**; both probe entry points returned `PASS` in that WASM runtime; documentation and frontend checks passed. Native PHP 8.3 Actions run `53249176702` also passed, with only the expected `TargetRequirements` classmap entries generated in `4e7543c`. The WASM result is not hosted target evidence.
- Next: rerun `php tools/target_check.php` on the user-provisioned target; remaining P7-03–P7-06 integration evidence stays pending.

### 2026-12-28 — agent — upgrade runbook and host-gate handoff
- Did: expanded the upgrade runbook to cover backups, `composer outdated`, audit and lockfile review, staging tests, migrations, cache/configuration review, rollback, and documentation updates; documented saving the requested `php tools/laravel13_check.php` output and separate Apache/vendor/email/`proc_open` evidence.
- Verified: `git diff --check`, `python3 tools/check_docs.py` (63 files, 0 problems), and `python3 tools/check_frontend.py` (0 problems) passed for the documentation update.
- Blocked: no raw staging/cPanel probe output has been committed or provided in this session. The requested Laravel `^13.0` constraint review and Composer resolution/lock regeneration remain host-gated; existing lock/vendor files were not changed.
- Next: run `php tools/laravel13_check.php` on staging/cPanel, save the raw JSON under `docs/hosting-evidence/`, and provide the additional host-gate evidence for review before the dependency update.

### 2026-12-28 — agent — version-neutral target configuration
- Did: kept `config/laravel.php` as the source for framework/version, PHP floor and extensions; moved evaluation to `TargetRequirements` and added canonical `tools/target_check.php`, with Laravel 13 compatibility wrappers.
- Verified: PHP-WASM 8.5.14 ran **326 tests / 2,466 assertions / 0 failures**; both probe entry points returned `PASS` in that WASM runtime; documentation and frontend checks passed. Native PHP 8.3 Actions run `53249176702` also passed, with only the expected `TargetRequirements` classmap entries generated in `4e7543c`. The WASM result is not hosted target evidence.
- Next: rerun `php tools/target_check.php` on the user-provisioned target; remaining P7-03–P7-06 integration evidence stays pending.

### 2026-12-28 — agent — user target evidence and PDO probe correction
- Did: recorded the user-reported PHP 8.3.16 runtime, backup prefixes, `0005` migration result (5 applied/0 pending), Laravel 13.50.0 boot/route list, 9 routes with no Fortify/Passport routes, and HTTP-kernel `/up` and `/api/health` 200 responses.
- Did at that checkpoint: recorded the live legacy `/api/health` 200 response and the expected live `/up` 404 while the old `public/index.php` was active; superseded by the approved-cutover entry above.
- Did: fixed extension matching to be case-insensitive and added regression coverage; Actions run `53228004843` passed PHP application tests and strict Composer validation without changing the lock/vendor tree.
- Not verified: the agent has not independently rerun those target commands. The corrected probe needs a target rerun; binary-UUID integration and selected VPS/web-SAPI evidence remain pending.
- Next at that time: rerun `php tools/laravel13_check.php` on the target and review the remaining integration results; P7-07 onward was then unstarted (superseded by the newest entry above).

### 2026-12-28 — agent — binary ownership compatibility and final locked checks
- Did: added Passport client-owner and device-code binary adapters, restricted multi-key conversion to actual binary primary keys, and added regression coverage while keeping Fortify/Passport routes disabled.
- Verified: Actions runs `53177775340` and `53177912286` passed PHP 8.3 Composer installation, the PHP application test step, and `composer validate --strict`. Run `53177775340` generated only Composer classmap entries for the new classes (`ca560be`); the final run created no further commit.
- Not verified: full Laravel boot, MariaDB migration, actual PHP 8.4/8.5 runtime behavior, or hosted integration. The user will provision the test environment and provide those results.
- Next at that time: review the user's environment evidence and continue P7-03–P7-06; P7-07 onward was then unstarted (superseded by the newest entry above).

### 2026-12-28 — agent — user-provisioned test runtime and PHP version coverage
- Did: documented that the user will provision the testing environment and may select PHP 8.3, 8.4, or 8.5; added explicit requirements tests for PHP 8.4/8.5 and included the probe files in the locked workflow's push triggers.
- Verified: Actions run `53177508900` passed PHP 8.3 Composer installation, the PHP application test step, and `composer validate --strict`; it created no dependency commit.
- Not verified: an actual PHP 8.4/8.5 runtime, Laravel boot, MariaDB execution, or hosted behavior. Those results remain for the user-provisioned environment.
- Next: review the user's target results and continue P7-03–P7-06 without enabling later authentication flows.

### 2026-12-28 — agent — branch-portable Composer workflow verified
- Did: made the Composer workflow portable to `main` and other branches after the session branch is merged; later requirements-probe test triggers are recorded above.
- Verified: Actions run `53176252259` passed PHP 8.3 Composer resolution, the PHP application test step, and `composer validate --strict`, without creating another commit.
- Next: continue small-VPS runtime and MariaDB validation; provider and server access remain unconfirmed.

### 2026-12-28 — agent — Actions PHP tests and metadata stabilization
- Did: added the PHP application test step to the Composer workflow and preserved `vendor/composer/installed.php` root metadata so runs do not create self-referential commits.
- Verified: Actions run `53176015078` passed the PHP application tests with the committed autoloader; run `53176101245` passed the same tests and Composer validation without creating another commit.
- Next: continue the small-VPS runtime, MariaDB, and hosting probes; no provider or server access is assumed.

### 2026-12-28 — agent — Composer lock/vendor committed and fresh-clone verified
- Did: pushed the current branch; Actions run `53175652389` generated and committed the real `composer.lock` and `vendor/` tree. Corrected the setup-php input and revalidated with run `53175771291`.
- Verified: both Actions runs passed `composer validate --strict`; the lockfile contains 122 runtime and 27 development packages. Key locked versions are Laravel `13.50.0`, Fortify `1.45.0`, Passport `13.15.0`, Socialite `5.33.0`, PhpSpreadsheet `5.14.0`, and Dompdf `3.1.6`.
- Verified: a fresh shallow clone of the branch contains `composer.lock`, `vendor/autoload.php`, and the complete 89 MB / 11,387-file vendor tree.
- Not verified: native Laravel boot, MariaDB migration, web-SAPI Python execution, or compatibility on the selected VPS; provider and server access remain unconfirmed.
- Next: continue P7-03–P7-06 with the committed dependencies and obtain actual small-VPS evidence.

### 2026-12-28 — agent — self-contained Composer delivery and small-VPS target
- Did: user selected committed `composer.lock` plus `vendor/`; removed the vendor ignore rule and added `.github/workflows/composer-dependencies.yml` to generate them with PHP 8.3 and Composer.
- Did: added ADR-0039 selecting a small VPS starting at 2 vCPU / 2 GB RAM with measured scaling headroom to 4 vCPU / 8 GB RAM; provider and final size remain unconfirmed.
- Verified: workflow definition, ignore rules, JSON and documentation checks are present; **the Actions run has not yet produced or been inspected for lockfile/vendor output**.
- Next: push the current branch so Actions can run, inspect the generated files and workflow result, then continue P7-04 and the small-VPS readiness work. No later authentication flow is enabled.

### 2026-12-28 — agent — PC-independent Step 1 and hosted-target readiness
- Did: added ADR-0038 and `docs/LARAVEL-UPGRADE.md`; revised the active setup, task, testing, proposal and status documents so no local PC is required and shared hosting plus a cheap VPS are evaluated as candidate targets.
- Did: extended the binary-UUID query adapter so the Laravel user model converts canonical `id` lookups, including Laravel's multi-key `find`/`findMany` path, as well as Passport `user_id` boundaries, without changing token/client IDs; added regression tests.
- Verified: PHP-WASM 8.3.38 **317 tests / 2,432 assertions / 0 failures**; PHP-Parser **128 files / 0 failures**; native CLI targeted compatibility tests **13 / 47 / 0 failures** and changed-file native lint passed; a real Laravel 13 source-level query harness passed scalar/multi-key `find`/`findMany` and Passport-compatible trait `user_id` binding checks; frontend typecheck, **16/16 tests**, and production build passed; pinned-wheel CPython **118 tests passed**; documentation and frontend consistency checks passed.
- Executed but not a pass: the minimal native PHP 8.4.5 probe reported missing required extensions. No full native Laravel boot, Composer installation/lockfile, MariaDB migration, or hosted validation was performed.
- Next at that time: continue P7-03–P7-06 with available checks and actual target evidence when accessible. P7-07/P7-08 were then later than Step 1 (superseded by the newest entry above).

### 2026-12-28 — agent — Laravel 13 scaffold and additive authentication compatibility
- Did: added the Laravel 13 bootstrap/console/config/routes scaffold, file-session/cache and synchronous-queue defaults, storage placeholders, the binary-UUID user provider/model, Passport token/auth-code adapters, Socialite requirements, and Fortify's disabled-by-default headless configuration.
- Did at that checkpoint: added forward-only `database/migrations/0005_laravel_auth_compatibility.sql`; it adds nullable `email_verified_at`, password-reset storage and Passport support tables without replacing `users` or adopting default cache/jobs/sessions migrations. The old front controller was then active; the approved cutover entry above is current.
- Verified: PHP-WASM 8.3.38 ran `tests/php/run.php` with **313 tests / 2 414 assertions / 0 failures**; `php-parser` parsed 130 PHP files; JSON, `git diff --check`, documentation checks and targeted Python tests passed.
- Did: disabled Fortify and Passport package routes until their approved flows exist; added binary-UUID query/write/serialization adapters for Passport token and auth-code rows, including the consent-reuse query path.
- Not verified: actual Composer installation/lockfile, a Laravel application boot, Fortify/Passport integration, MariaDB execution of `0005`, native PHP 8.3+ on the PC, React/Flutter flows, mail/Google/OTP delivery, or deployment.
- Next: the user upgrades local PHP to 8.3+, pulls these changes, runs the documented setup and migration checks, then reports results. P7-07/P7-08 account and Passport flows remain implementation tasks; deployment stays deferred.

### 2026-12-28 — agent — local-first Laravel foundation and VPS-compatible direction
- Did: added ADR-0037; declared PHP `^8.3`, Laravel `^13.17`, Fortify `^1.45.0` and Passport `^13.15.0` in `composer.json`; raised the Windows doctor PHP minimum to 8.3; updated local setup and P7 ordering.
- Decisions: the local PC is the current development/test target; shared hosting is not assumed; VPS compatibility is required for a later deployment; deployment is decided after local end-to-end testing.
- Verified: `composer.json` JSON parsing, PHP syntax parsing for the readiness files, `python3 tools/check_docs.py` with 0 problems, and targeted Python tests ran 13 tests with 3 skipped.
- Not verified: native PHP tests, Composer resolution/lockfile, Laravel/Fortify/Passport staging, Flutter tests, local end-to-end flows, VPS, or shared hosting.
- Next: user upgrades local PHP to 8.3+, runs Composer resolution and tests on the PC, then reports the results.
- Blocked: local PHP 8.3+ and Composer execution in this sandbox; deployment credentials/environment remain deferred.

### 2026-12-28 — agent — Laravel 13 authentication architecture and readiness probe
- Did: approved ADR-0034–0036; added `config/laravel.php`, `app/Support/Laravel13Requirements.php`, `tools/laravel13_check.php`, and `tests/php/Laravel13RequirementsTest.php`; updated the P7 backlog and structure notes.
- Decisions: React uses Fortify sessions + CSRF; Flutter uses Passport PKCE and Passport's guard; no custom unconditional `iss`/`aud`; existing schema is preserved; email/password + Google social login; OTP for email sign-up and password reset; manual token maintenance with immediate revocation independent of cleanup.
- Verified: PHP parser passed for the four new/changed PHP files; `python3 tools/check_docs.py` reports 0 problems; targeted Python tests ran 13 tests with 3 skipped.
- Not verified: native PHP test suite, Composer install/lockfile, Laravel/Fortify/Passport staging, Flutter tests, or real cPanel.
- Next: P7-03 host evidence, then P7-04 dependency installation.
- Blocked: actual PHP 8.3+ host/staging, mail/Google/OTP credentials and deployment access.

### 2026-12-28 — agent — shared account profile and settings

- Did: Added a Clerk-backed web profile summary and Profile & security layout,
  plus a mobile Account tab with identity summary, the public Clerk Profile
  action, API connection details and sign-out. Recorded ADR-0033; no local
  profile store, internal UUID change or offline solver was added.
- Verified: `npm run typecheck`, `npm run build`, `npm run test:frontend`
  (13/13), `python3 tools/check_frontend.py` (0 problems), and
  `npm audit --omit=dev` (0 vulnerabilities). A temporary tree-sitter Dart
  parser read `account_display.dart`, `workspace_page.dart`, and
  `account_display_test.dart` with 0 syntax-error/missing nodes; this is not
  Flutter API or widget validation.
- Not verified: Flutter/Dart analysis and tests, Android rendering, live Clerk
  profile editing, or native password/security parity. Flutter/Dart SDK and a
  real browser are unavailable in the sandbox. Migration `0004` remains
  unapplied until the user runs it.

### 2026-12-28 — agent — Android release build follow-up

- The user's `flutter run --release` reached `:app:ReleaseMinSdkCheck` and
  stopped because no release keystore was configured; the signing guard remains
  intentional. Configured NDK `28.2.13676358` for the `jni` dependency and
  clarified the debug device-test versus signed-release commands in
  `mobile/README.md`.
- No Android build ran in this sandbox because Flutter and Java are absent.
  The Gradle, AGP, Kotlin and built-in-Kotlin messages are forward-compatibility
  warnings, not the reported build failure; a validated toolchain upgrade is
  still pending.

### 2026-12-28 — agent — Flutter analyzer follow-up

- Replaced the invalid `ChoiceChip.onChanged` callback with `onSelected`, added
  a compatibility dropdown adapter for Flutter versions before `initialValue`,
  and fixed the plan string interpolation lint. The dropdown adapter preserves
  the existing Flutter 3.27.4 minimum instead of raising the SDK requirement.
- The user-reported Flutter test run passed **13 tests**. A clean `flutter
  analyze` rerun remains required. This sandbox has no Flutter/Dart SDK; the
  independent Dart parser read 13 files with 0 ERROR nodes. Frontend typecheck
  and 11/11 frontend tests passed after restoring the locked npm dependencies.

### 2026-12-28 — agent — online Flutter client source

- Added the separate Android-first `mobile/` client for the user's online-first
  request: shared Clerk sign-in, Bearer tokens, upload/preview/mapping, server
  optimisation, history/detail and explicit sign-out. Mapping re-reads now
  preserve the web client's automatic-versus-explicit answer rules, the
  calculate action waits for importable rows with no open question, and plan
  warnings include sheet-total mismatches. Added the
  Android shell, Gradle wrapper and local release-signing configuration; no
  solver, offline cache or authentication/ownership rule was changed.
- Recorded [ADR-0032](ADR/0032-online-flutter-client-before-offline-solving.md)
  and the explicit MVP mobile exception. Offline calculation and low-end-device
  solving remain deferred.
- **Not verified:** Flutter/Dart SDK is absent, so `flutter analyze`, `flutter
  test`, Android build, live Clerk/device flows and memory use have not run.
  Existing PHP-WASM/frontend checks from the prior session remain unchanged.

### 2026-12-28 — agent — Clerk authentication and per-user ownership

- Added `@clerk/react` sign-up, sign-in, account/profile and user-menu surfaces,
  with fresh Bearer tokens attached by the API client. The public marketing page
  remains available; protected workspace routes are fail-closed without a Clerk
  key or session.
- Added provider-neutral internal UUID/identity abstractions, RS256/JWKS
  verification, transactional MariaDB identity mapping, migration
  `0004_authentication.sql`, and backend ownership checks for uploads, plans,
  previews, optimisation and exports. Clerk `sub` values remain external
  references; email matches do not automatically link accounts.
- Audited file-store listing and legacy fallback: access filtering happens
  before list limits, and a plan must have both an accessible owner and an
  accessible parent upload. Legacy ownerless uploads are not exposed to a new
  user implicitly.
- **Verified in PHP-WASM 8.4.29:** 298 tests / 2 345 assertions / 0 failures,
  including precomputed-token RS256, tamper, audience/expiry and cross-user
  isolation tests. **Verified in Node:** typecheck, production build and 11/11
  frontend tests. Native PHP lint, live Clerk/JWKS, MariaDB migration writes,
  real browser flows and Flutter integration remain deployment checks; no
  credentials or production data were created.

### 2026-12-29 — agent — the bars are drawn, and the grid stays on

- **The operator read the rendered sheet and rejected two things:** it was
  "full of white", and the bar layout was not the reference's. Both were fair.
  [ADR-0031](ADR/0031-the-bars-are-drawn-and-the-grid-stays-on.md) records why.
- **The bar layout was the wrong mechanism, not the wrong colours.** The
  reference's `xl/drawings/drawing1.xml` holds 127 `oneCellAnchor` rectangles —
  one per cut plus a tail per bar — and our export had 48 filled cells in
  columns 7–54. Cells snap to the column grid, so a 2 350 mm piece and a
  2 560 mm offcut drew the same width. The writer now emits drawing parts:
  `Sheet::rect()` collects shapes, `Sheet::drawingXml()` writes
  `xl/drawings/drawingN.xml`, `Xlsx` adds the sheet relationship file, the
  `<drawing r:id>` element and the content-type override. Nothing else in the
  package changed.
- **The geometry is the reference's, measured rather than guessed:** one
  64-character layout column, 8 px padding, the stock across 445 px, 15 px bars
  sitting 5 px into a 25 pt row, an 8 px floor on a tail, and a 1.4 px white
  outline round every shape. All 127 shapes match the reference's position and
  width to within 0.8 %; the tails are solid `#239B73` (reusable) and `#E45A52`
  (scrap) so a 15 px run still reads.
- **Gridlines are back on, everywhere.** `Sheet` now defaults to them, so the
  sheet reads as a spreadsheet with tables on it rather than a white poster. The
  hairline `#CADAD2` box on every styled cell is unchanged, so rows and columns
  are still unmistakable.
- **The 48-cell strip survives only in the PDF** (`strip()`), which draws with
  rectangles and has no drawing support; the workbook uses `segments()`. Both
  read the same plan.
- **Two tools grew eyes:** `tools/export_check.py` now reads the drawing part out
  of the zip and counts rectangles (openpyxl cannot see them), and
  `tools/render_workbook.py` paints gridlines and anchored shapes, so the design
  aid can actually show the design.
- **Verified:** PHP **274 tests / 2 170 assertions / 0 failures** (wasm 8.4.1) on
  a harness re-provisioned from scratch; the real export at **137 759 bytes**,
  `tools/export_check.py` clean (4 sheets, 23 bars drawn as 127 shapes, 104
  cuts); every sheet rendered to PNG and compared with the reference's own
  render.

### 2026-12-29 — agent — the workbook now wears the operator's own design

- **The operator sent a styled workbook, not a description:**
  `Rebar_Cutting_Plan_Styled_Final_v3.xlsx` — our four sheets, our sentences,
  their skin — and said clone it exactly, export only. It was read cell by cell
  (values, fonts, fills, borders, merges, widths, heights, freeze panes) and
  adopted whole in [ADR-0030](ADR/0030-the-workbook-wears-the-operators-design.md).
- **What the sheet is now:** four-band header on every sheet (kicker · title +
  `94.6% used` · context · one sentence), `#075B4B` brand tiles, `#0F806A`
  column-header bands, mint `#E6F3ED` KPI tiles and totals, `#F3F8F5` zebra rows,
  a `#CADAD2` hairline round every cell, Aptos 10 body with Aptos Display for the
  title and the big numbers, a solid swatch per colour-key line, and group bands
  per diameter on the cutting sheet.
- **Writer changes:** `StyleBook` gained a typeface (`font`) and a border colour
  (`borderColor`) — the design uses two cuts of one face and two hairline colours,
  and neither was expressible before. `Palette::PIECES` now opens with the file's
  own four swatches (`#315FE8`, `#E98243`, `#159B83`, `#8560C7`) and
  `resources/lib/layout.ts` moved with it, so screen, workbook and PDF still draw
  a length in one colour.
- **The stacked bar is retired, with a reason:** the design's columns are
  18/27/12/12/14/13/30 wide, so a bar across them would draw the 1.1 % scrap
  segment wider than the 3.9 % offcut. The sentence states the split; the
  measured bar survives where it is honest — 20 block characters per table row.
- **Six deliberate differences from the file** (ADR-0030 lists them): gridlines
  stay off, two 9 pt spacers are one 18 pt spacer (same gap, one row fewer, 26-row
  budget kept), the gauge is right-aligned, `scrap` is red on Offcuts too, the
  `Used` cell follows its row's stripe, and `Pcs/bar` is blank in the Patterns
  total.
- **Verified:** PHP **274 tests / 1 965 assertions / 0 failures** (wasm 8.4.1),
  including a new test that holds the house style (typefaces, five surfaces, the
  hairline, the group-band wording, the kicker on all four sheets) and the
  palette; `tools/export_check.py` on a real export (four sheets, 23 bars,
  1 104 strip cells, 25-row Summary, five patterns); `tsc --noEmit`,
  `npm run build`, `check_frontend.py`, `check_docs.py`, `pytest` — all clean.

### 2026-12-29 — agent — seven notes on the flow, and a workbook redrawn as a dashboard

- **The operator used the new flow and sent seven notes.** Six were about the
  same screen and one about the workbook; they are answered together in
  [ADR-0028](ADR/0028-a-step-replaces-the-step-before-it.md) and
  [ADR-0029](ADR/0029-the-workbook-is-a-dashboard.md).
- **One step replaces the step before it.** `stage` is one value and one step
  renders; the pill row became a rail (brand · *New job* · Schedule · Check ·
  Plan · Cutting list · status foot) with finished steps ticked and clickable;
  the step's action moved into a sticky `.work-bar` at the foot of the workspace,
  with `RunForm` registering its button there (`onAction`) instead of drawing it
  twice. *Confirm and optimise* no longer opens anything "at the bottom" —
  Step 4 is named **Cutting list**, and `PlanView`'s own answer box is the only
  summary on it (the band above it is gone).
- **The check screen is a readout**: rows · pieces · metres · tables · *the
  sheet's totals add up* in one strip, statements that need no decision collapsed
  into a quiet list, a card only for a warning or a question (ADR-0027's
  "cards" rule, applied to the screen it was written for).
- **Advanced mapping opens pre-set** from the columns the reader recognised
  (`initialMapping`), marked as preset, so changing one column is one change.
- **Bug found by the notes:** the check said *"0 totals checked … the rows add up
  to the totals the sheet prints."* `PythonBbsReader::attention()` was dropping
  `checked` and `figures` (not on the sanitiser's whitelist), so the note counted
  zero figures while keeping the agreement sentence. Fixed on both sides — the
  pass-through keeps the count and the figures, and a totals note with nothing
  checked now says *"No total on this sheet could be checked"*.
- **The workbook, from scratch:** verdict in the banner (`94.6% used`, 22 pt), a
  nine-cell stacked *where the steel goes* bar (largest remainder, ≥ 1 cell for
  any segment that exists) with its legend, an in-cell bar beside every
  percentage (`███████████████████░ 96.8%`), section titles as brand tiles and
  column headers as ink bands across all four sheets. No chart parts: fills and
  block characters cannot be dropped by Excel, LibreOffice or a phone viewer.
  Still **26 rows** on the Summary.
- **Verified:** PHP **274 tests / 1 965 assertions / 0 failures** (wasm 8.4.1),
  `pytest` 111 passed / 3 skipped, `tsc --noEmit`, `npm run build`,
  `check_frontend.py` (0 problems), `check_docs.py` (0 problems); the real export
  (74 875 bytes for the 12 m fixture) opened in openpyxl — four sheets, 26 rows,
  the nine strip cells the four colours.

### 2026-12-29 — agent — Recent jobs: one list, because a plan belongs to a schedule

- **The first question the new flow produced was a defect report.** *"What is the
  difference between past schedules and plans?"* — a fair question, and the
  answer (a schedule is the input, a plan is the output, one belongs to the
  other) is exactly the distinction the product should hold, not the operator.
  Two lists of the same jobs read as two sets of jobs.
- **Fixed:** `RecentJobs` in `Workspace.tsx` — one row per schedule: the file, the
  sheet, pieces and metres, when it arrived, `imported N times`, and the outcome
  (*23 bars · 94.6 %* or *no plan yet → plan this*). Opening a planned row opens
  its plan; opening an unplanned row re-reads the schedule into the check, ready
  to plan. A plan whose schedule has been cleaned out of the workspace stays as
  its own row, because hiding it would lose work that was actually done.
- **Removed:** the `Past schedules` list from `Schedules.tsx` (and its `open()`
  machinery, `uploads` prop and error banner — opening now belongs to the flow,
  where the list is), and the `PastPlans` component. ADR-0027 updated with the
  reasoning.
- **Verified:** `tsc --noEmit`, `npm run build`, `check_frontend.py` (0 problems),
  `check_docs.py` (0 problems).

### 2026-12-28 — agent — the sheet's own arithmetic, a misspelt heading, and one screen instead of five

- **`totals`: the sheet's own arithmetic is now a checksum** ([ADR-0025](ADR/0025-the-sheets-own-total-is-a-checksum.md)).
  `reconcile_totals` compares every summarised figure with what the import counted
  — counts (±0.5 % or ±0.51), metres and millimetres — and reports `agree` /
  `disagree` / `unchecked` per figure with the row it was printed on. Weights,
  prices and areas are never accused; a de-duplicated import suppresses the check
  with a note; `null` ("nothing checkable") is kept distinct from `false`. The
  warning is a `warn`, not a question, so a plan is still built and every export
  says what it covers (`coverage.totals_agree`, `PlanText::coverageNote`).
  **The customer workbook reconciles exactly**: Ø12 76 + Ø16 28 = 104 pcs, 3
  figures checked, all agree. Fixed on the way: `_trailing_number` only accepted a
  bare number, so "76 pcs" read as "no subtotal here" and nothing was ever checked.
- **A misspelt heading is still a heading** ([ADR-0024](ADR/0024-a-misspelt-heading-is-still-a-heading.md)):
  a `fuzzy` tier below `contains` (`difflib`, whole cell / longest word / sorted
  letters, ≥ 0.86 and a 0.03 margin). `Quanity`, `Daimeter`, `Bar Da`, `Lenght`,
  `Cuting Length` are read; a near-tie leaves the column unmapped and asks;
  numbers never reach the typo test. The word travels the wire (a match word PHP
  does not know becomes `assumed`), and the note says "misspelt", not "guessed".
- **The app recognises its own plan** ([ADR-0026](ADR/0026-the-app-recognises-its-own-plan.md)):
  a workbook with two of `Summary`/`Cutting plan`/`Offcuts` (or two telltales) is
  `E1010` — "that is a cutting plan, upload the schedule" — and a wasted second
  read of every workbook was removed at the same time.
- **One job, one screen** ([ADR-0027](ADR/0027-one-job-one-screen.md)): five
  sidebar sections become one *Cutting plan* flow of four steps (Schedule · Check ·
  Plan · Download) with a progress line and one action per state. The two dead
  placeholder pages (`Optimisations.tsx`, `Plans.tsx`, whose buttons said
  "— in build") are **deleted**; history is closed `<details>`; the engine probe,
  DSN and limits move to *System status* off the job path; the old
  `/app/uploads` and `/app/plans` links open the flow.
- **Research written down**: `docs/RESEARCH-spreadsheet-import.md` — hedgehog,
  tidysheet, fuzzytable, messytables, tabularix/xlclean, SpreadsheetLLM, the
  Quantiphi representation study, the cell-role paper; what was adopted (totals
  verification, the fix-report habit, region/role decomposition), what was
  refused (a model in the loop as the primary reader, any drop-in dependency), and
  the five primitives to build next.
- **Verified:** `pytest` **111 passed / 3 skipped** (26 subtests); PHP **271 tests /
  1 906 assertions / 0 failures** (wasm PHP 8.4.1); `tsc --noEmit`, `npm run
  build`, `check_frontend.py` (0 problems), `check_docs.py` (0 problems).
  Baseline unbroken: 8 rows / 104 pieces / 261 180 mm / 0 questions; messy
  workbook 4 rows / 104 pieces / 261 180 mm / 3 totals agree.

### 2026-12-29 — agent — the real messy workbook: a heading may put words in front of the name

- **The file arrived, and it was a different shape of the same mess.** The
  operator's `Axumatic-RebarCut-Messy-Import-Test.xlsx` (5 463 B, one sheet
  `Workshop Register`, committed as `tests/fixtures/bbs/messy-import-test.xlsx`)
  reads `Mark / Ref | Rebar Dia. | Cut Length / Required Length | Required Qty |
  UOM | Remarks`, then a second block headed `Bar mark | Bar dia | Length |
  Quantity | Unit | Site note`. Nothing was missing this time — the first block's
  headings were *worded* differently — and the automatic path still read **28
  pieces of 104** (Ø16 only, 89.7 %), the Ø12 block set aside as having no
  quantity column.
- **Cause, precisely:** `_match_columns()` knew `dia`, `length` and `qty` only as
  the *first* word of a heading, so `Rebar Dia.` and `Required Qty` matched
  nothing. The block was then `table_incomplete` — which is why the plan asked
  rather than lied; the question was the reader not recognising words an engineer
  writes every day.
- **Fix: a third match strength, `contains`** ([ADR-0023](ADR/0023-a-heading-may-put-words-in-front-of-the-name.md)).
  A heading's field name may appear with words in front of it — as whole words, at
  least three letters, never in a cell carrying digits, never in a glued band
  (`FOUNDATION WORKS` over `Bar Mark`), and only where the values below do not
  contradict it. `exact`/`prefix`/`contains` are all *stated*; the values only
  have to not argue.
- **Two smaller defects the same file exposed.** The title line "ALL REINFORCEMENT
  QUANTITIES ARE PER ONE FOOTING" fitted the values below it and stole the table
  from the real heading two rows down, which it then swallowed as data — a
  candidate that names no required column now has to beat what sits within four
  rows of it. And the legend line "Subtotal and grand-total lines are included."
  was listed as the sheet's *arithmetic* because it begins with the word
  "Subtotal"; a label ends with a number or a unit, a clause has a verb in it.
- **Result on the real file:** 4 rows / **104 pieces / 261 180 mm / 0 questions /
  0 blocks unread**; Ø12 76 (185.8 m), Ø16 28 (75.38 m); three units in one column
  (`2.35 m`, `2,950 mm`, `243.5 cm`) and counts written with their unit
  (`12 pcs`, `16 No.`); subtotals 15/16, grand total 18 skipped as arithmetic,
  rows 20–24 as notes. Through PHP: `needs_attention: 0`, *"2 tables found"*,
  *"3 summary rows skipped"*, *"5 note lines skipped … and 1 more"*, and
  *"Columns understood from their headings: "Required Qty" → quantity"*. The plan
  is **23 bars, Ø12 16 / Ø16 7, 94.63 %, every group `PROVEN_OPTIMAL`** — the
  operator's own take-off.
- **Verified:** **102 Python tests / 3 skipped** (10 new: `RealMessyWorkbookTests`
  — the numbers, the three units, the headings, the skipped rows, the plan — and
  `HeadingWordingTests`, pinning the allowance in both directions), **262 PHP tests / 1 856 assertions / 0 failures**
  (4 new: `contains` surviving the pass-through, the wording for a qualified
  heading, and the recorded payload through `RowValidator`), `check_docs.py` 0.
  The footing baseline is unchanged (8 rows / 104 pieces / 261 180 mm /
  0 questions), as is the reconstructed comparison workbook.
- **Also fixed while in here:** the plan idempotency key (`SchedulesApi::requestKey()`)
  did not include `dedupe` or `incomplete`, so two requests that differed only in
  an *answer* shared a cache key — the second would have been handed the first
  plan with `reused: true`. Both now travel in the canonical request, pinned by a
  `SchedulesApiTest` case.
- **Not claimed:** this is one file. The class of mess it proves is *heading
  wording* and *mixed units and text counts*; abbreviation-only headings (`Qnt`),
  a values-only sheet whose diameter alternative names the quantity column, and
  anything needing `mapping_override` still end in a question (TASKS P4), which is
  the outcome the reader may leave on the table — a question is recoverable, a
  silent partial plan is not.

### 2026-12-29 — agent — a plan says what it covers: the 104-piece vs 28-piece report

- **The report:** the same workbook, mapped by hand, gave **104 pieces → 23 bars
  (Ø12 16, Ø16 7) · 94.6 %**; the automatic import gave **28 pieces → 7 bars
  (Ø16 only) · 89.7 %**, and both said **"Proven optimal"**. The Ø12 block — two
  rows, 76 pieces, 185.8 m — was absent from the automatic plan and nothing on the
  plan said so.
- **Reproduced, then fixed on the current build.** The workbook's shape is
  rebuilt in `tests/test_bbs.py::ReportedWorkbookTests` (title, two blocks, the
  second with its quantity heading lost, two subtotals, the legend lines). The
  automatic path now reads **4 rows / 104 pieces / 261 180 mm, 0 questions,
  0 blocks unread**, and running the real optimiser over those rows gives
  **23 bars, Ø12 16 / Ø16 7, 94.63 %** — the manual plan, to the bar. The Ø12
  block is recovered by the borrowed heading of ADR-0021 (the `Qty` heading four
  rows above, same column, values agree), not by a guess.
- **A block that cannot be read is now a question, not a warning.** Before, it
  produced a `warn`, the plan was built from the rest and still said "optimal".
  Now `table_incomplete` arrives with a question and one answer — *"Plan the rest
  of the schedule without it?"* (`include_rest`) — and `E2009` refuses the plan
  until it is answered. The answer travels in `answers.incomplete`; nothing is
  ever read from the block. `stats.blocks_unread` counts them.
- **The plan records what it covers, and says it everywhere.** `coverage`
  (rows, flagged rows, tables, pieces, `blocks_unread`) is stored with the plan
  and returned by the API; the screen shows *"Proven optimal for the pieces read"*
  and a banner; `PlanText::coverageNote()` writes the same sentence into the PDF,
  the Excel workbook and the CSV. `optimality` stays `PROVEN_OPTIMAL`, because it
  is proven — for the pieces that are in the plan.
- **A stated heading is judged on its own column.** `judge_columns()` compared a
  named column's values with the next 12 rows of the sheet, so a second block
  below could turn a good `Length` column "medium" and raise a question about it.
  It now judges the values inside the table.
- **Verified:** **92 Python tests** (2 new: the reported workbook, and its plan),
  **257 PHP tests / 1 827 assertions / 0 failures** (5 new: the answering
  question, the `--incomplete` flag, the E2009 refusal and the stored coverage,
  the coverage sentence in `PlanText` and in the CSV), `tsc --noEmit` clean,
  `npm run build` clean, `check_frontend.py` 0, `check_docs.py` 0. The footing
  baseline is unchanged (8 rows / 104 pieces / 261 180 mm / 0 questions).

### 2026-12-28 — agent — the messy workbook: notes are not bars, headings are complete, one file is one row

- **Reproduced the screenshot from a rebuilt workbook** (`Workshop Register`:
  title, two blocks with a repeated short header, `SUB TOTAL` ×2, `GRAND TOTAL`,
  three numbered legend lines, a prose line about totals, `"2 435"`). It read four
  bars and 56 pieces, but the preview it produced was the one in the screenshot —
  the legend lines became bars matching `1) 2) 3)`, the diameter column was asked
  about in a sentence that began *"Diameter is not a number ("Lengths are not all
  in the same unit."…"*, and the file appeared three times in history.
- **A line that is a sentence is not a bar.** `_prose()` (≥ 4 words, ≥ 15 chars,
  no measurement at the end) and `_note_row()` (no number anywhere in the row, at
  least one sentence) recognise a legend printed inside or under a block. Those
  lines are listed as `skipped` with `reason: "note"` — in the block's span and in
  the gap between blocks (`_gap_notes`), so the same legend is counted in every
  layout — and become the `note_rows_skipped` info note, never a row, never a
  question. `summary_rows_skipped` keeps the totals: `stats.rows` is `len(rows)`,
  so a file with one subtotal is no longer *"4 summary rows skipped"*.
- **A heading missing from a repeated block is completed from the block above.**
  `borrow_headings()` matches the column, requires the earlier block's heading,
  ≥ 2 headings that line up and evidence ≥ 1.3 from the values below, then records
  the heading as `match: "assumed"` with `borrowed_from_row`, and says so once
  (`columns_borrowed`, e.g. *“Qty” completed from the block above (heading row 4)*).
  A borrowed column is not also reported as *"read from the values"*.
- **The preview stopped contradicting itself.** `heading_at()` gives a question the
  heading from any block on the sheet (`Qty`, not `column D`); `heading_known` says
  whether the heading names the field, so the sentence is *"the heading “Bar dia”
  says this is the diameter, and its values do not all agree with it"* when that is
  true and *"is not a name the reader knew, so the column was read from its values"*
  when it is not. A field with an open question is no longer also described as
  read (`columns_interpreted`), and `incomplete` tables say what they **do** have
  (*"it has diameter"*). A totals row can no longer be half of the next table's
  heading — *"SUB TOTAL 28"* above a block was inventing a column headed `28`.
- **A column question is answerable.** `PythonBbsReader` now keeps the `header` and
  `chosen` flag of each option, so the choices read *“X” · 16, 12* and *“Y” ·
  16, 12* instead of *column E* and *column F*, and the sentence names both:
  *"The column is not picked for you: “X” or “Y” (16, 12) would do."*
- **One file is one row in history.** `GET /api/uploads` groups uploads by SHA-256:
  `copies: 3`, `copy_ids: [...]`, `bars_needed` found across the copies, and the
  screen says *"the same file was imported 3 times"*. Re-importing while fixing a
  preview no longer fills the sidebar with the same name.
- **Verified:** **90 Python tests** (6 new: the self-describing workbook, prose vs
  measurement, a heading the values contradict, notes in three layouts, a totals
  row that is not a heading, two columns that would both do), **253 PHP tests /
  1 800 assertions / 0 failures** (7 new: truthful column sentences, the two new
  notes, options that carry their heading, the folded history), `tsc --noEmit`
  clean, `npm run build` clean, `check_frontend.py` 0, `check_docs.py` 0, and the
  baseline footing schedule unchanged (8 rows / 104 pieces / 261 180 mm / 0
  questions).

### 2026-12-28 — agent — nothing uncertain reaches a plan: confidence, questions, whole workbooks

- **The standing rule, now enforced in code:** *never allow uncertain engineering
  data to enter an optimisation silently.* Four requirements, one mechanism each
  ([ADR-0020](ADR/0020-confidence-questions-and-what-may-not-reach-a-plan.md)):
  1. **Uncertain → ask.** `judge_columns()` scores every required column from four
     independent signals — heading, values, neighbouring headings, table
     structure — and returns `confidence: high | medium | low`. Only `high` is
     silent; anything else becomes a `column_uncertain` / `column_conflict`
     question with a plain-English question, the columns that would also do (with
     their headings and sample values) and the fields it could have been.
     A contested field (two columns, or one column serving two fields, within
     0.25) is never resolved by taking the higher score.
  2. **Missing values → out of the plan.** A row without a diameter, a cutting
     length or a quantity keeps its `problems[]`, stays visible in the preview,
     and is excluded from `importableRows()` — the only rows the job builder
     reads. The count is explicit (`excluded_rows`, `pieces_flagged`), so no
     total quietly includes steel that will not be cut.
  3. **Conflicts → never one reading.** The question lists every candidate with
     the numbers that made it one; the operator picks, or maps by hand.
  4. **Every worksheet → read.** `parse_file()` scans the whole workbook, resolves
     columns per table (a different layout is a different table), tags each table
     with its sheet, and summarises every worksheet in `sheet.sheets[]`
     (`tables`, `tables_read`, `rows`, `selected`). Bars repeated across sheets
     are asked about (`duplicate_across_sheets`, `drop` | `keep`).
- **The plan cannot be built over a question.** `OptimisationService::plan()`
  refuses with **`E2009` (422)** for *any* open question, and the message is the
  question itself (*"Which column holds the bar diameter?"*), not a generic
  sentence. Answers are echoed in `answers` — the confirmed mapping, the unit, the
  repeats decision — and the plan request carries them, so a question is answered
  once. The preview withholds "Confirm and optimise" until `open_question` is
  null; a `warn` (a block that could not be read, rows kept out) does not block,
  because the rest of the file is still plannable.
- **Five adversarial workbooks, built in the tests**
  (`tests/test_bbs.py::AdversarialWorkbookTests`), each asserting the same two
  invariants — no uncertain column without a question, and no total that counts a
  flagged row: (a) the professional footing schedule (8 rows / 104 pieces /
  261 180 mm, 0 questions, all `high`); (b) a contractor's file with a shouted
  title, a units banner, `NOS`, `3.20 m` and a total line (3 rows / 18 pieces, 0
  questions); (c) three worksheets, two layouts and a notes sheet (2 sheets read,
  3 rows, 14 pieces, the notes sheet listed with `tables_read: 0`); (d) missing
  *and* conflicting values (3 rows excluded and named, 1 row planned, the
  unlabelled column asked about with its candidates); (e) merged cells, a formula
  with no cached value, a `SUB TOTAL` and blank rows (the formula row flagged, not
  guessed; the subtotal skipped; 2 rows / 10 pieces). Plus the round trip: an
  answered question disappears, the column becomes `confirmed`/`high`, and the
  answer is in `answers`.
- **Answering is one request, and it stays answered.** The preview sends every
  earlier answer back with each new one (the API re-reads the file from scratch),
  so answering a repeats question cannot re-open a column question.
- Verified: **247 PHP tests / 1 763 assertions / 0 failures** (wasm 8.4.1),
  **87 Python tests** (6 new workbook cases), `tsc --noEmit` clean,
  `check_frontend.py` 0, `check_docs.py` 0.
- Not verified: how the new question cards and confidence chips look in a browser
  (no browser here — the file is type-checked and linted, not seen), and whether
  the thresholds hold on the next five schedules.
- Open, deliberately: cross-field exclusivity is still weak — a column of
  `150/200/250` reads as both a spacing and a count, and a values-only sheet
  offers the quantity column as the diameter's alternative. Both are now
  *questions* rather than silent readings, which is the requirement; a better
  exclusivity rule would remove noise, not risk.

### 2026-12-28 — agent — the owner's verdict: the reader now reads the values, not only the headings

- **The report:** the workbook came back from the engineer who owns it with a
  written verdict — the import was "partially correct". Two tables on one sheet;
  the first table's `Ø12` rows lost their diameter and their quantity;
  `SUB TOTAL` was reported as an error row; 28 pieces / 75.38 m against the
  sheet's 104 pieces / 261.18 m.
- **Reproduced first, exactly** (`/tmp/reported.xlsx`): tables at rows 3 and 8,
  the first table's rows read `length 2350/2950` with `diameter None`,
  `quantity None`, `problems ['empty','empty']`, `SUB TOTAL` flagged with three
  empty fields, totals 28 pieces / 75 380 mm. Every claim in the verdict is true.
- **Cause:** `_match_columns()` matches **headings against a dictionary**. `Item`
  is in the dictionary (member ref) and `Remarks` is in it (notes), so the two
  columns that held `Ø12` and `64` were claimed by the wrong fields and never
  looked at again. No alias list fixes that class of bug.
- **Fix, general by construction** ([ADR-0019](ADR/0019-read-the-values-when-the-heading-is-not-a-heading.md)):
  - `_diameter_evidence`, `_length_evidence`, `_quantity_evidence` score a
    *column of cells*; `infer_columns()` fills a missing required field (or takes
    the column from an optional field with no evidence of its own) when the score
    clears a per-field threshold over at least two values, and drops a required
    heading its own values contradict.
  - Evidence rejects what is not a bar field: a constant column (a 150 spacing),
    a grade (`B500BWR` — `to_quantity` would have said 500), a total length
    (`37 600`), a column of quantities offered as a length.
  - Inference may complete a heading but never invent a table: a row needs one
    required field recognised by a heading, or a title row above the schedule
    would become one (it did, on the first attempt — caught by
    `test_inspect_proposes_the_header_row`).
  - Every table is judged on its own headings; an incomplete block is named
    (`tables_incomplete`) and skipped. Tables **side by side** are split into
    `segment`s and each row is given to the block it carries values for.
  - `SUB TOTAL`, `Sub-Total`, `S/Total`, `TOTAL:`, `GRAND TOTAL`, `Σ`, `Summary`
    are skipped **and listed** (`skipped`, with the label, the sheet row and the
    value), not counted as errors. Attention items carry `severity`
    (`info` = how the file was read, `action` = a human must decide) and
    `stats.questions` counts only the second kind.
- **Result on the verdict workbook:** 4 rows, **104 pieces, 261 180 mm**, Ø12
  76 pcs / 185.80 m, Ø16 28 pcs / 75.38 m, **0 questions**, 2 summary rows listed
  as skipped — and the same numbers come out of `RowValidator` in wasm PHP, with
  notes that say *"the diameter came from the column headed “Item”, because its
  values are bar diameters"*.
- **Not regressed:** your own footing schedule still reads 8 rows / 104 pieces /
  261 180 mm with every column `exact` and 0 questions.
- Verified: **247 PHP tests / 1 763 assertions / 0 failures** (wasm 8.4.1),
  **87 Python tests** (56 in `test_bbs.py`; new `ValueReadingTests` covers the
  verdict, the spellings `Ø12`/`D12`/`12 mm`/`D-12`/`T16`, `64 pcs`/`12 No.`/
  `12 each`, seven subtotal spellings, side-by-side tables, an incomplete table,
  a caption inside a table, and the evidence thresholds in both directions);
  `check_frontend.py` 0 problems; `tsc --noEmit` clean; `check_docs.py` 0.
- Not verified: how the new preview blocks look in a browser (no browser here),
  and whether the evidence thresholds hold on the next five schedules — which is
  what P0-07 is for.

### 2026-12-28 — agent — the reader was dead on the command line, and every upload said `E1003`

- **The report:** your screenshot — *"This file could not be opened as a
  spreadsheet. The schedule reader did not return usable JSON. E1003"* — on an
  ordinary upload. Not your file: **any** file, on `main` as merged.
- **Cause, mine:** when I rewrote the end of `optimizer/bbs.py` last session
  (auto sheet, inferred unit) I replaced everything from `args = parser.parse_args`
  to the end of the file — which included
  `if __name__ == "__main__": sys.exit(main())`. `python -m optimizer.bbs` then
  imported the module, ran nothing, printed nothing and **exited 0**. PHP took
  that as "not usable JSON" → `E1003` before it ever looked at the workbook.
- **Why the suite stayed green:** every CLI test called `bbs.main([...])` *inside
  the test process*, so the entry point was never the thing under test. A second
  symptom was visible and I misread it: a `--out /tmp/parse.json` run left no
  file behind, and I put it down to a quirk instead of asking why.
- **Fixed:** the guard is back, and `emit()` now writes **UTF-8 bytes** to stdout
  (`sys.stdout.buffer.write`). That is the second half of the same class of bug:
  a piped stdout on Windows is cp1252, where `Ø` is a lone `0xD8` and
  `json_decode()` refuses the whole payload — the reader would have died on the
  first schedule containing `Ø` even with the guard in place. Proven by running
  the reader under `PYTHONIOENCODING=cp1252` with a workbook full of `Ø`.
- **The gap is closed with tests that cross the boundary** — six new ones in
  `tests/test_bbs.py::ChildProcessTests`, which start
  `python -m optimizer.bbs` as a real child (`subprocess.run`, `cwd` = repo,
  `text=True`) and assert: JSON on stdout for `inspect` and for `parse` with no
  `--sheet`; a refusal as JSON with exit 2; every flag PHP sends accepted; UTF-8
  under a cp1252 console; a `--out` file that parses. Removing the guard makes
  all five fail — checked, not assumed.
- **PHP says it plainly now:** a zero-byte, zero-exit run reports *"The schedule
  reader printed nothing. Check that `python -m optimizer.bbs` runs from the
  application folder."* instead of "did not return usable JSON", plus a test for
  it. That sentence is what would have pointed at the cause in one minute.
- Verified: **238 PHP tests / 1 677 assertions / 0 failures** (wasm 8.4.1),
  **64 Python tests**, and the reader exercised as PHP starts it
  (`inspect`, `parse`, all flags, cp1252 console, file output).
- Not verified: the real `proc_open` path on your PC (`tools/pipeline.php`) —
  that is still the one check this sandbox cannot make; `python -m optimizer.bbs
  parse --file tests/fixtures/bbs/footing-schedule.xlsx --out -` printing JSON is
  the two-second local equivalent, and it is now covered by a test.

### 2026-12-28 — agent — automatic import: the reader does the work, the preview asks the question

- Did: **the import redesign the customer asked for** — *"Automatic Excel Import
  first. Manual Mapping only when necessary."* ([ADR-0018](ADR/0018-automatic-import-first.md)).
  `POST /api/uploads` now reads the workbook with **no sheet index, no mapping and
  no unit**; the reader picks the worksheet with the most schedule on it, reads
  **every table** on it, and normalises units **per column and per cell**
  (`120 cm`, `2.45 m`, `2450` in one column all become millimetres).
- Reader (`optimizer/bbs.py`): headings are matched by name **and checked against
  the values below them**, so "Size / Len / Count" is understood while a title row
  never becomes a header; a two-row merged heading ("Bar | Cutting" over
  "Mark | Dia | Length") is read without forward-filling the parent into a column
  nobody wrote; a single text cell above a table ("FOOTING F2") names its members;
  a subtotal is skipped instead of ending the table; repeated rows are **reported,
  never removed**; and bare numbers under 1 000 come back as *ambiguous* rather
  than guessed.
- API: the preview carries `columns` (per field: header, `exact`/`prefix`,
  unit), `fields` (Confirmed / Understood / Check units / Not in the file),
  `units` (source `header|cell|magnitude|answer|default`, samples with the three
  readings), `duplicates`, `tables` and `notes`. `summary.open_question` is the
  one question that blocks: *"Which unit is 2.45 in?"* with `2.45 m = 2 450 mm`
  beside it. Without an answer the plan is refused with **`E2009`** and the
  engine is never started. `E2002` now returns the columns it *did* find.
- Screen: `SchedulePreview.tsx` rewritten — a banner ("Import preview — everything
  was read" / "…1 item needs attention"), the unit question with the three
  readings, per-field chips, duplicate lines listed behind a summary, and the
  eight dropdowns moved into a closed **"Advanced: manual column mapping"**
  `<details>` that opens itself only for `E2002`. `RunForm` now sends the unit the
  preview showed, so the plan cannot disagree with the screen.
- Verified: **237 PHP tests / 1 668 assertions / 0 failures** (wasm 8.4.1), **58
  Python tests** (15 new: per-value units, ambiguity + answer, duplicates, two
  tables, subtotal, merged heading, sheet auto-pick, unusual headings, never
  inventing a column, and a row that differs only in a column we do not read
  *not* being called a duplicate), `tsc --noEmit`, `npm run build`, `check_frontend.py`,
  `check_docs.py`. The real workbook still reads as 8 rows / 104 pieces / 261 180 mm
  with no questions.
- Also: the duplicate rule was corrected during this session — the first version
  keyed on the mapped fields only and flagged the customer's own F2 lines (four
  footings layers that differ in an unread "Mat" column). It now requires every
  cell to match, and **your file imports with no questions and no notes at all**.
- Not verified: the screen in a real browser (no browser here; the component was
  rendered once with `renderToStaticMarkup` to read its copy end to end); `proc_open` and
  therefore the PHP → Python path end to end on this machine (`tools/pipeline.php`
  on your PC); the reader on a workbook with two schedules **on different sheets**
  and nothing else — my multi-sheet fixtures are synthetic.
- Next: run one real workbook through the new preview on your PC, and send the
  workbook + a note on what it asked. P0-07 (3–5 more anonymised schedules) is
  still the gate on calling the detection "≥ 95 % on real files".

### 2026-12-29 — agent — an external audit answered, and the three defects it exposed

- Did: **answered an external audit** of the Ø16 plan in
  `docs/AUDIT-2026-12-29-cutting-plan.md` — confirmed what it got right (7 bars is
  the minimum; the balance balances), corrected the one number it got wrong (the
  40 mm is 20 mm end trim + 4 × 5 mm kerf, not "10 mm per piece"), and accepted
  four items into the backlog (P2-13 tie-break, P4-09 offcut classes, P4-10 kerf
  models, P4-11 plan comparison; multiple stock lengths remain V1-03).
- Fixed the defects the audit's own PDF exposed: the `BARS BY DIAMETER` table had
  six columns of values and five headings (**Grade** header missing); a missing
  grade was named in the PDF but **blank** in the workbook, the CSV and the screen
  (now one wording, `App\Job\PlanText`, plus a warning sentence on page 1, in
  the Summary and as a banner — [ADR-0017](ADR/0017-a-plan-names-what-the-schedule-did-not.md));
  the PDF `/Title` read *"... RebarCut Š cutting plan"* because WinAnsi bytes were
  read as PDFDocEncoding (metadata is now UTF-16BE); the offcut register had no
  headings and a bare `2.56` (now `Length / Qty / Total / Class`, `2.56 m`).
- Added **`tools/plan_alternatives.py`** — every minimum-bar plan for a group,
  OR-Tools-free: Ø16 has 13 feasible patterns, 7 bars, **10** minimum-bar plans,
  exactly **3** of them two-pattern, and ours is the one with 0 scrap and the
  largest smallest offcut (1 020 mm). That is the audit's "show what alternatives
  exist" feature, as evidence first.
- Also repaired `Text::cut()` without mbstring (it returned `''` instead of `'Ø'`
  for `cut('Ø12', 1)` — a byte-trimming bug this sandbox's PHP triggered).
- Verified: **225 PHP tests / 1 572 assertions / 0 failures**, **44 Python tests**
  (9 new for the enumeration), `tsc --noEmit`, `npm run build`,
  `check_frontend.py`, `check_docs.py` (37 files). PDF now 3 pages / 34 792 B
  (12 m), 4 / 51 307 (6 m), 73 / 2 113 901 (2 000 bars), and 3 / 35 141 with
  `--no-grade`. The graded workbook still hashes to `a7071af0…` — no plan changed.
- Not verified: the plan screen's banner in a real browser (no browser here); the
  audit's offcut-value argument in economic terms, which needs the customer's
  rack policy.
- Next: decide P2-13 (tie-break) vs P3-09 (plans into MariaDB), and print the
  `--no-grade` PDF on your PC to confirm the warning reads the way you want.

### 2026-12-28 — agent — the printed plan: a PDF the app writes itself

- Did: **the layout decisions** the report had been waiting on since ADR-0012 —
  compact report, 5 mm kerf, 20 mm trim, millimetres on the page, kilograms as a
  line of small print, one deliverable per file, offcut threshold per plan
  ([ADR-0015](ADR/0015-the-printed-plan.md), answers Q1–Q4 in §8). **A PDF
  writer** — Composer cannot reach packagist from here, so Dompdf/TCPDF/mPDF are
  not options we can verify; `app/Pdf/PdfDocument.php` writes PDF 1.4 directly
  (A4, Helvetica ×2 with a real width table, hand-rolled WinAnsi because this PHP
  has no `mbstring`, uncompressed streams, byte-accurate xref, `/CreationDate`
  from the plan's `created_at`), `PdfPage` lays out from the top, and
  `CuttingPlanPdf::build($plan)` renders ADR-0015: page 1 the answer + four
  figures + bars by diameter + colour key + Balance/Rules/Verified; then one
  continuous numbered bar list, 25 pt per bar, numbers beside a drawn strip that
  is never split across a page, diameter bands with per-group totals; then the
  offcuts grouped by diameter. **Route** `GET /api/optimisations/{id}/export.pdf`
  behind `guardDownload` and a **PDF button** on the plan screen. `tools/export_pdf.php`
  for a file from the fixtures, `tools/pdf_check.py` to re-read it with pypdf.
- Verified: 12 m plan → **3 pages, 34 792 B**, 6 m → 4 pages, 51 307 B, 2 000 bars →
  **73 pages, 2 113 901 B in 1.6 s** (php-wasm; memory reporting is stubbed in that
  runtime, so no memory figure is claimed). pypdf: A4 media box, extractable text
  with `Ø12` intact, 248 filled rectangles, `Page 1 of 3`; pages rendered to
  `docs/images/pdf-summary.png` and `pdf-cutting-plan.png` and inspected. PHP
  **215 tests / 1 447 assertions / 0 failures** (15 new: 9 container, 6 report);
  front-end build and `tsc --noEmit` clean; `check_docs.py` 35 files / 0 problems.
- Not verified: how the PDF behaves in a real *print* dialogue (margins, scaling),
  a native-PHP timing, and Dompdf — deliberately not used (ADR-0016).
- Next: the user prints one plan from `/app/plans`; then P3-09 (plans into the
  MariaDB tables) or P0-07 (more real schedules).

### 2026-12-28 — Windows setup and runtime verification

- On the previous checkout (`3e3cc3b`), `scripts\doctor.ps1` passed after fixing
  Composer version detection when its batch launcher writes version text to stderr.
- `scripts\setup.ps1` reached Environment ready, but Composer downloads and pip's
  optional self-upgrade timed out. Existing OR-Tools/openpyxl packages remained usable.
- `scripts\test.ps1` passed: 187 PHP tests, 31 Python tests, 120 exact-MIP trials,
  frontend checks/build, engine probe, pipeline, migrations and docs. `/` and
  `/api/health` returned HTTP 200; MariaDB 10.4.28 and Python/OR-Tools were healthy.
- `php tools\export.php --out plan.xlsx` generated a workbook verified by
  `tools\export_check.py` with openpyxl. Visual inspection in Excel was interrupted.
- One real BBS fixture is available; P0-07 remains blocked pending more examples.

### 2026-12-28 — agent — the reader measured at the size a building actually is
- Did: **a schedule generator** — `tools/gen_schedule.py` writes 500–10 000 rows in
  the customer's exact layout (titles, header on row 3, `Dia (mm)` /
  `No. of Bars` / `Cutting Length (mm)`, `TOTAL` footer), 28 fixed cut lengths,
  three diameters, four bars per footing, deterministic from `--seed 7`.
  **A reader benchmark** — `tools/benchmark_parse.py` measures both numbers that
  matter: the wall clock of a real child process (what a request pays, and what
  the 60 s deadline bounds) and `parse_file` warm (the importer's own cost),
  csv and xlsx, 500/2 000/5 000/10 000 rows, written to
  `docs/benchmarks/parse-cost.json`. **Scale tests** — `ScaleTests` in
  `tests/test_bbs.py`: 2 000 rows parse completely with the footer excluded, the
  workbook and the CSV agree row for row, the 20 000-row cap is enforced, and the
  generator refuses a half footing.
- Verified: Python **35 tests / 0 failures** (ORTools 9.15.6755); a 2 000-row
  XLSX read in **437 ms** as a child process, median of five runs (169 ms of it
  the importer itself), CSV 118 ms; 10 000 rows 1 001 ms — linear, ~0.08 ms/row
  for XLSX; `source_row` 1-based and equal to the Excel row number at 2 000 rows.
  Findings, the spread between runs and the budget argument in `BENCHMARKS.md` §7.
- Not verified: the PHP side of the same read (`BbsReader` → `proc_open` to this
  CLI) and a cold page cache on the cPanel account, which can multiply these
  numbers; `tools/hosting_check.php?bench=1` is still the answer for that.
- Next: P1-13 (a corpus of files that actually broke the importer) or the MariaDB
  decision — the schema exists and is never queried.

### 2026-12-28 — agent — engine failures, repeated clicks, patterns, reproducible exports
- Did: **codes.** `ProcessException` now carries a catalogue code (E3005) and
  `ApiResponse` catches it before the storage catch-all — a missing interpreter
  used to arrive at the browser as E4001 "disk full". `OptimisationService::solve()`
  decodes the payload before judging the exit code, so the engine's own sentence
  survives: exit 2 → E3001, exit 4 / 137 → E3005 with the exit code, our deadline
  → E3003, unreadable or capped stdout → E3004. **Clicks.** `FileStore::acquireLock()`
  (atomic `O_EXCL` lock file, stale after 120 s, released in a `finally`) answers a
  second concurrent solve with 429 / E3002 + `retry_after_s`; `findPlanByRequest()`
  returns the plan already stored for the same canonical request within 10 minutes
  (`reused: true`) instead of solving again. **Patterns.** A fourth sheet, one row
  per distinct cut list with its multiplicity. **Reproducible exports.** `Xlsx::createdAt()`
  stamps the package with the plan's `created_at`, so two exports of one plan are
  byte-identical.
- Verified: PHP **200 tests / 1 368 assertions / 0 failures** (wasm 8.3.11), all
  75 PHP files parse; `export_check.py` clean at 12 m (25 summary rows, 23 bars,
  5 patterns) and 6 m (52 bars, 4 patterns); two PHP processes producing the same
  workbook gave the same sha256; `check_docs.py` clean.
- Not verified: the real `proc_open` boundary (wasm has none) — the exit paths are
  replayed from `optimizer/cli.py`'s actual codes, not observed; the lock across two
  real concurrent requests, which needs your PC.
- Next: P3-04 (PDF) or P1-12 (parse budget) — see `docs/TASKS.md`.

### 2026-12-28 — agent — 1-D bar drawings and a real Excel workbook
- Did: **drawings.** `resources/lib/layout.ts` turns a verified `pieces_mm`
  array into trim / piece / kerf / remainder segments with one colour per cut
  length (twelve-entry palette, mirrored in PHP); `BarLine.tsx` draws them as
  percentage-width DOM segments (exact to the pixel, tooltips, prints cleanly).
  The plan screen now shows a colour key, a stack of up to 16 bars per diameter
  and the same drawing beside every row of the cutting list. **Excel.** A
  dependency-free .xlsx writer: `Zip` (stored entries, `pack`/`crc32`),
  `Xlsx`/`Sheet` (inline strings, merges, fills, borders, column widths, frozen
  headers, print setup), `StyleBook` (de-duplicated fonts/fills/borders/number
  formats), `Palette`, and `CuttingPlanWorkbook` with three sheets — Summary,
  Cutting plan (one row per stock bar plus the bar painted in 48 cells), Offcuts.
  Route `GET /api/optimisations/{id}/export.xlsx`; `tools/export.php` renders it
  without a browser; `tools/export_check.py` opens it with openpyxl.
- Verified: PHP **181 tests / 1 031 assertions / 0 failures** (wasm 8.3.11), all
  76 PHP files parse; `tsc --noEmit` clean; `vite build` 219 kB JS (66 kB gzip) +
  34 kB CSS; `check_frontend`/`check_docs` clean. The exported workbook was
  opened by **openpyxl**: 3 sheets, 23 bars and 1 104 painted strip cells for
  12 m (52 bars / 2 496 cells at 6 m), `zipfile.testzip()` clean, and the summary
  reproduces 23 bars / 94.63 % / 284.3 kg. The drawing maths was executed in Node
  against all 23 recorded bars: no overflow, colours and order correct.
- Not verified: how the drawings look in a real browser; LibreOffice reading the
  workbook (openpyxl is the independent check); a Foreman's opinion, which is the
  only test that counts.
- Next: you open `/app/plans`, then the workbook, and say what is unreadable.

### 2026-12-28 — agent — the app now does the work: upload → optimise → plan
- Did: the HTTP path behind the screens. `app/Storage/FileStore.php` (one
  directory per schedule, one JSON file per plan, atomic writes, 32-hex ids,
  millisecond ordering), `app/Http/SchedulesApi.php` (upload, list, preview,
  optimise, plans, plan — projections never leak filesystem paths),
  `app/Http/{Request,RequestException,ApiResponse}.php` (JSON-only writes,
  256 KiB cap, same-origin check, storage errors → `E4001` + correlation id),
  five routes in `public/index.php`. Front end: `pages/{Schedules,Optimisations,
  Plans}.tsx` and `components/{UploadCard,SchedulePreview,MappingForm,RunForm,
  PlanView}.tsx`, `api/client.ts` (typed, `ApiError`), `lib/format.ts`; the
  `InBuildView` placeholders are gone. `app/Job/PlanCsv.php` +
  `GET /api/optimisations/{id}/export.csv` and a print stylesheet give the
  cutting list a way out of the browser.
- Verified: PHP **166 tests / 693 assertions / 0 failures** (wasm 8.3.11), all
  66 PHP files parse; `tsc --noEmit` clean; `vite build` 215 kB JS (65 kB gzip)
  + 32 kB CSS; `check_frontend.py` 0 problems; `check_docs.py` 0 problems.
  Real answer unchanged: **104 pieces → 23 bars of 12 000 mm (Ø12: 16, Ø16: 7),
  94.63 % used, 10.90 m reusable, 2.94 m scrap, nominal 284.3 kg**.
- Not verified: real multipart upload and the real `proc_open` solve (sandbox has
  neither), Persian/other-language header synonyms beyond the fixtures, how any
  of it looks in a browser, XLSX/PDF exports (not built).
- Next: you import the workbook at `/app/uploads` and report; then XLSX/PDF
  exports and writing plans into the MariaDB result tables.

### 2026-12-28 — agent — Excel Bar Bending Schedule in, bar count out
- Did: read the user's real workbook (Google Drive `1JY7pu…`, 7 849 B) and used it
  as the reference format: title row 1, note row 2, header row 3
  (`Footing ID`, `Mat`, `Direction`, `Dia (mm)`, `Spacing (mm)`, `No. of Bars`,
  `Cutting Length (mm)`, …), `TOTAL` footer. Wrote `optimizer/bbs.py` — header
  detection, column synonyms, unit/`Ø`/thousands normalisation, per-cell
  problem codes, `inspect`/`parse` CLI. Recorded ADR-0009 (reader moves to
  Python; PHP still owns validation, grouping, error codes) and superseded
  ADR-0008. PHP: `app/Import/` (reader client, `RowValidator`, `ImportPreview`),
  `app/Job/` (`JobRequest`, `JobBuilder`, `ResultValidator`, `PlanSummary`,
  `PlanReport`, `OptimisationService`), `app/Process/ProcessRunner` interface,
  `app/Support/Text`. `tools/pipeline.php` runs the real chain from a file.
  Fixtures: `tests/fixtures/bbs/{footing-schedule.xlsx,parsed.json,job-12m.json,engine-12m.json}`.
- Verified: **answer for your file at 12 m stock = 23 bars (Ø12: 16, Ø16: 7),
  94.63 % used, PROVEN_OPTIMAL, 10.90 m reusable offcut, 2.94 m scrap**; 6 m → 52
  bars, 9 m → 36, 15 m → 19 (all proven optimal). Python 31 tests (18 new), PHP
  **139 tests / 552 assertions / 0 failures** in wasm PHP 8.3.11 (59 new),
  all 57 PHP files parse, `check_docs`/`check_frontend` clean.
- Not verified: the real `proc_open` run of reader + engine (`tools/pipeline.php`
  on your PC); legacy `.xls`; anything about appearance (no browser, UI work
  deferred by you).
  A readable worked example of the plan itself:
  [`examples/footing-schedule-cutting-plan-12m.md`](../examples/footing-schedule-cutting-plan-12m.md).
- Next: `P2-11` — HTTP endpoints + persistence on top of `OptimisationService`,
  then the upload/mapping screens.

### 2026-12-28 — agent — SaaS front end (product page + workspace)
- Did: `resources/` React 18 + TypeScript + Vite: design-token stylesheet
  (`styles/app.css`), product page (`pages/Landing.tsx` — hero with a cutting
  plan drawn from the benchmark instance, capabilities, measured benchmarks,
  plans, FAQ, honest "live vs in build" panel), workspace shell
  (`pages/Workspace.tsx` — sidebar, KPIs, live system status from
  `/api/health`, empty states that say what is missing), typed API client,
  history router, icon set. `package.json`, `vite.config.ts`, `tsconfig.json`
  (strict). `app/Http/Html.php` serves the bundle for `/`, `/app`,
  `/app/{section}` and shows an instruction page when the bundle is missing;
  `/api` now carries the endpoint index that used to live at `/`.
  `public/.htaccess` (rewrite + immutable asset caching). `setup.ps1` builds the
  bundle; `test.ps1` gained a `npm run build` suite; docs updated.
- Verified: `tsc --noEmit` clean; `tools/check_frontend.py` clean (and proven
  to fail on an injected typo); `vite build` produces 183 kB JS (58 kB gzip)
  + 24 kB CSS; PHP suite **80 tests / 271 assertions / 0 failures** in wasm PHP
  8.4.1; smoke test now also asserts `GET /` is an HTML document; all HTML
  delivery paths unit-tested (built / unbuilt / empty bundle / escaped reason).
- Not verified: how any of it *looks* — the sandbox has no browser. The user
  reviews `/` and `/app` and reports layout problems.
- Next: user reviews the UI; then BBS import (P1-03 … P1-09) so the empty states
  have data.

### 2026-12-28 — agent — process layer, health probe, schema, migration runner
- User reported a working local stack: PHP **8.2.4**, MariaDB **10.4.28**, venv
  `M:\Axumatic Rebarcut\.venv\Scripts\python.exe`, `/api/health` ok, root ok.
  Two consequences: 8.2 is now the code floor (no 8.3+/8.4-only features), and
  the health check must *execute* Python, not check for a file.
- Did: `app/Process/{PythonRunner,ProcessResult,ProcessException}.php`
  (argv-array `proc_open`, cwd = project root, wall-clock deadline →
  `proc_terminate`, non-blocking drain that always reads so a full pipe cannot
  deadlock, output cap that marks stdout truncated and refuses to `json_decode`
  it); `optimizer/health_probe.py`; `Health::parseProbe()`; `/api/health` now
  runs the probe (falls back to a file check only when `proc_open` is absent);
  `app/Support/{SqlSplitter,MigrationSet}.php`; twelve-table schema in
  `database/migrations/0001–0003`; `tools/migrate.php` (forward-only,
  per-statement errors, `--status`, checksum guard, stops the run on failure);
  `scripts/setup.ps1` reworked to run migrations and fail readably;
  `scripts/test.ps1` gained engine-probe and migration-status suites.
- Verified: PHP suite **75 tests / 255 assertions / 0 failures** in wasm PHP
  8.4.1; smoke PASS; Python **13 tests**; probe executed both ways (venv →
  `ok:true`, glop/scip/cbc; system python without OR-Tools → `ok:false`, exit 1);
  all 12 DDL statements parse as MySQL and FK types/nullability cross-check;
  `check_docs.py` 0 problems.
- Not verified here: `proc_open` spawn, PDO/MySQL, PowerShell, the DDL actually
  running on MariaDB 10.4.28.
- Next: user runs `setup.ps1` (now migrates), `test.ps1`, and pastes
  `/api/health`; then P1-03 upload endpoint.

### 2026-12-28 — agent — local-first environment + PHP core
- Did: `bootstrap/autoload.php`, `app/Support/{Env,Config,ErrorCatalog,Database}.php`,
  `app/Http/{Router,RouteMatch,Json,Health}.php`, `public/index.php`,
  `config/app.php`, `.env.example`, `composer.json`;
  `tests/php/{run.php,Assert.php,EnvTest,ConfigTest,ErrorCatalogTest,RouterTest,JsonTest,HealthTest,DatabaseTest}.php`;
  `scripts/{_common,doctor,setup,serve,test}.ps1`; `docs/LOCAL-SETUP.md`.
- Verified: PHP suite 42 tests / 150 assertions green in **wasm PHP 8.4.1**
  (json+ctype only). Four defects found and fixed: `getInt` truncating "1.5",
  DB error message leaking the user, `pythonExists` rejecting valid paths on the
  executable bit, and router preferring a placeholder over a literal route.
- Not verified (no Windows, no MySQL driver, no PowerShell): setup/serve/test
  scripts, database connectivity, Composer/npm.
- Next: user runs `scripts\doctor.ps1` → `setup.ps1` → `test.ps1`.
- Blocked: real BBS fixtures; report-format decisions.

### 2026-12-28 — agent — documentation system
- Did: `docs/README.md`, `SYSTEM-DESIGN.md`, `STRUCTURE.md`, `DATA-MODEL.md`,
  `API.md`, `TESTING.md`, `AGENTS.md`, `STATUS.md`, `TASKS.md`, ADRs 0001–0008,
  folder skeleton, `.editorconfig`, `pyproject.toml`, `tools/check_docs.py`.
- Note: 24 markdown files, 0 documentation problems.

### 2026-12-28 — agent — engine, benchmarks, proposal revision 2
- Did: solver, CLI, tests, benchmark + baseline + validator, hosting probe,
  proposal and benchmark docs. Commit `711bea9`.
- Result: 616/616 validation trials match exact MIP; 10k pieces in 2.85 s.
