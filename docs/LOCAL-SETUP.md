# Local development on Windows

This project is developed and tested **locally on your PC** and deployed to
cPanel shared hosting later. Nothing here requires Docker, a VPS, WSL, a
background service or any cloud account.

The AI agent cannot reach your machine. It writes code and tests into this
repository; **you** install dependencies, run the app and report results back.
Section 8 explains exactly what is verified where, so you can tell a real test
result from a claim.

---

## 1. Required versions

| Tool | Version | Why this version | Check |
|---|---|---|---|
| PHP | **8.2 minimum** — your PC runs **8.2.4**, which is the version this code is written and reviewed against (8.3/8.4 work too) | 8.2 is the *floor*: nothing in `app/`, `tools/` or `tests/` uses a post-8.2 feature, so the same code runs on your 8.2.4 and on a newer host | `php -v` |
| Composer | 2.7+ | optional: the app needs no package (`app/` has its own `.xlsx` and PDF writers); it only drives PHPUnit | `composer -V` |
| Python | **3.12.x** (3.11–3.13 supported) | production server runs 3.12.16; OR-Tools 9.15 needs ≥3.9 | `python --version` |
| Node.js | **20 or 22 LTS** | builds the React interface (Vite + TypeScript). Build-time only — the running app is PHP + Python | `node -v` |
| npm | 10+ | ships with Node 20/22 | `npm -v` |
| MariaDB | **10.4 minimum** (you have **10.4.28**; 11.4 is the production target, MySQL 8.0 also works) | the migration SQL sticks to syntax MariaDB 10.4 accepts, so local 10.4 does not mask a production-only problem | `mariadb --version` |
| Git for Windows | any current | clone, PowerShell use | `git --version` |

Confirmed against your machine: PHP 8.2.4, MariaDB 10.4.28, project root
`M:\Axumatic Rebarcut` (the space in the path is why the app launches Python
with an **argument array**, never a shell string).

**PHP extensions required** (enable in `php.ini`, uncomment the `extension=`
lines): `mbstring`, `zip`, `dom`, `xml`, `xmlreader`, `xmlwriter`, `gd`,
`fileinfo`, `pdo_mysql`, `ctype`, `openssl`, `zlib`, `curl`.

Certificate for Composer on Windows (once):
download `cacert.pem` from curl.se, then set `curl.cainfo` and
`openssl.cafile` in `php.ini` to its full path.

---

## 2. Install the tools (PowerShell)

Use whichever you prefer; `winget` is built into Windows 10/11.

```powershell
winget install --id PHP.PHP.8.3 -e
winget install --id OpenComposer.Composer -e
winget install --id Python.Python.3.12 -e
winget install --id OpenJS.NodeJS.LTS -e
winget install --id MariaDB.Server -e
winget install --id Git.Git -e
```

After installing, **open a new PowerShell window** so `PATH` is refreshed.

Alternatives that work equally well: XAMPP (PHP + MariaDB + Apache in one
installer) or Laragon. If you use XAMPP, point the scripts at its binaries with
the environment variables in §3 — do not copy files around.

Verify everything at once:

```powershell
powershell -ExecutionPolicy Bypass -File scripts\doctor.ps1
```

Expected: a table of `OK` lines and a final `All required tools found.` If a
tool is missing you get `MISSING` plus the exact `winget` command to fix it.

---

## 3. Configure the project

```powershell
git clone <repository-url> Axumatic-RebarCut
cd Axumatic-RebarCut
Copy-Item .env.example .env
notepad .env          # fill in DB credentials and absolute paths
```

`.env` keys that matter locally:

| Key | Local value | Notes |
|---|---|---|
| `APP_ENV` | `local` | enables verbose errors in the browser |
| `APP_URL` | `http://127.0.0.1:8080` | must match what you open |
| `DB_HOST` / `DB_PORT` | `127.0.0.1` / `3306` | |
| `DB_DATABASE` | `axumatic_rebarcut` | created by `setup.ps1` |
| `DB_USERNAME` / `DB_PASSWORD` | your local MariaDB user | |
| `CLERK_DOMAIN` | your Clerk instance domain | derives the HTTPS issuer and JWKS URL; never put a secret key here |
| `CLERK_ISSUER` / `CLERK_JWKS_URL` | optional explicit HTTPS URLs | override derived values if Clerk reports a different issuer |
| `CLERK_AUDIENCE` | optional shared audience | must match the `aud` claim in the shared session-token template |
| `VITE_CLERK_PUBLISHABLE_KEY` | public web key | safe to expose to the browser; rebuild after changing it |
| `VITE_CLERK_TOKEN_TEMPLATE` | optional template name | use the same template name in the Flutter app |
| `PYTHON_BIN` | `C:\...\Axumatic-RebarCut\.venv\Scripts\python.exe` | **absolute**, forward slashes fine |
| `PYTHON_PROJECT_ROOT` | `C:\...\Axumatic-RebarCut` | absolute |

### Clerk sign-in (web and Android)

1. Create one Clerk application and enable email/password (and any other
   sign-in methods you want). Use its **publishable** web key as
   `VITE_CLERK_PUBLISHABLE_KEY`; never use a secret key in React, Flutter or
   this repository.
2. Copy the instance domain into `CLERK_DOMAIN`, or set `CLERK_ISSUER` and
   `CLERK_JWKS_URL` explicitly. PHP fetches the public JWKS on demand and
   verifies RS256 tokens locally; it does not call Clerk with a secret.
3. If web and Flutter need a custom session-token template, create the same
   template in that Clerk application and set `VITE_CLERK_TOKEN_TEMPLATE` to
   its name. Use the same template in Flutter and, if it emits `aud`, set
   `CLERK_AUDIENCE` to that audience on PHP. Leave the template setting empty
   for Clerk's default session token unless your deployment requires otherwise.
4. Run the migration below, rebuild the web bundle, and open `/sign-up` or
   `/sign-in`. `/account` and the workspace user menu provide profile, security
   and sign-out controls through Clerk. On Android, open the **Account** tab,
   tap the account panel, and choose **Profile** to edit the available Clerk
   profile fields. The pinned Flutter beta SDK exposes that editor through its
   public account button; native password/security coverage can differ from
   the web and still needs device verification.

The first protected API request maps the verified Clerk `sub` to a permanent
internal UUID. It does not link an existing local account merely because the
email matches; automatic linking is disabled and the duplicate local account
must be resolved separately.

Windows paths in `.env`: either escape backslashes (`C:\\dev\\rebar`) or use
forward slashes (`C:/dev/rebar`). The loader accepts both.

If PHP, MySQL or Python are not on `PATH` (XAMPP users), set them in the same
window before running scripts:

```powershell
$env:PHP_BIN     = "C:\xampp\php\php.exe"
$env:MYSQL_BIN   = "C:\xampp\mysql\bin\mysql.exe"
$env:PYTHON_BIN  = "C:\Python312\python.exe"
$env:COMPOSER_BIN = "C:\ProgramData\ComposerSetup\bin\composer.bat"
```

---

## 4. Install dependencies

```powershell
powershell -ExecutionPolicy Bypass -File scripts\setup.ps1
```

The script is idempotent — safe to re-run. It:

1. checks versions (calls `doctor.ps1`);
2. creates `.venv` and installs `requirements.txt` with `--only-binary=:all:`
   (no compiler needed);
3. runs `composer install` (skips gracefully if Composer is absent);
4. runs `npm install` and creates `public/assets` (skips if Node is absent);
5. runs `npm run build` — TypeScript check plus the Vite bundle into
   `public/assets/` (the folder is generated, not committed, so without this
   step the site serves a "front end not built" page that tells you the same
   thing);
6. creates the database if it does not exist;
7. runs `php tools\migrate.php` (forward-only; each file is recorded with a
   SHA-256 in `schema_migrations`, so an edited, already-applied file stops the
   run instead of corrupting the schema);
8. prints a summary of what succeeded and what was skipped, with the reason.

Expected tail of output (version numbers will match your machine):

```
[ok]   python venv  .venv\Scripts\python.exe
[ok]   ortools      9.15.6755
[ok]   composer      vendor\ installed
[ok]   node          packages installed
[ok]   front end     public\assets\ built
[ok]   database      axumatic_rebarcut
[run ] 0001_uploads_and_schedule.sql (5 statements)
[run ] 0002_optimisations.sql (5 statements)
[run ] 0003_operations.sql (2 statements)
[run ] 0004_authentication.sql (3 statements)

Applied 4, skipped 0, failed 0.
[ok]   migrations   applied
Environment ready.
  Start the app:  powershell -File scripts\serve.ps1
  Run the tests:  powershell -File scripts\test.ps1
```

Migrations are plain SQL you can read (`database/migrations/`) and re-check any
time without changing anything:

```powershell
php tools\migrate.php --status      # [ ok ] 0001_… / [todo] 0004_…  + "4 applied, 0 pending."
```

If a migration fails, the runner stops at that file, prints the statement
number and the first 200 characters of the failing SQL, and exits 1 — nothing
after it runs. The DDL is MySQL, so a half-applied file is not rolled back;
restore the file byte-for-byte (the checksum guard tells you if it differs) or
add a new migration.

---

## 5. Run the application

```powershell
powershell -ExecutionPolicy Bypass -File scripts\serve.ps1
```

Expected:

```
Axumatic RebarCut — local server
  PHP       8.2.4  (built-in server)
  Document  ...\public
  URL       http://127.0.0.1:8080
  Press Ctrl+C to stop.
```

Then open these URLs in order:

| URL | Expected |
|---|---|
| `http://127.0.0.1:8080/` | the product page: hero, a drawn cutting plan, capabilities, benchmarks, plans, FAQ |
| `http://127.0.0.1:8080/sign-up` | create a Clerk account |
| `http://127.0.0.1:8080/sign-in` | sign in to the shared Clerk application |
| `http://127.0.0.1:8080/app` | the authenticated workspace: sidebar, KPIs, "System status" (engine + database) and "Start here" |
| `http://127.0.0.1:8080/account` | profile, security and sign-out controls |
| `http://127.0.0.1:8080/api/health` | `{"status":"ok","engine":{"ok":true,"executed":true,...},"database":{"ok":true,...}}` |

The workspace requires a signed-in Clerk session. Its schedules, optimisations
and plans are isolated by the internal user UUID; the public marketing page and
`/api/health` remain available without an account. Click the status pill in the
top bar to re-run the engine probe.

Working on the interface itself (optional — the app runs fine without it):

```powershell
npm run dev      # Vite on http://127.0.0.1:5173, proxies /api to PHP on :8080
npm run build    # rebuild public\assets\ after changes
npm run typecheck
```

Open `http://127.0.0.1:5173/` in that mode; run `scripts\serve.ps1` in a second
window so the proxy has a PHP backend to talk to.

`/api/health` does not just look for a file called `python.exe` — it **runs**
`optimizer/health_probe.py` through the same `proc_open` path the solver will
use, so the answer means "Python started and OR-Tools loaded". Abridged real
payload:

```json
{
  "status": "ok",
  "engine": {
    "python_bin": "M:\\Axumatic Rebarcut\\.venv\\Scripts\\python.exe",
    "ok": true,
    "executed": true,
    "python": "3.12.x",
    "ortools": "9.15.6755",
    "solvers": { "glop": true, "scip": true, "cbc": true },
    "detail": "python 3.12.x · ortools 9.15.6755 · glop/scip/cbc available"
  },
  "database": { "ok": true, "server": "10.4.28-MariaDB" }
}
```

If it returns `{"status":"degraded"}`, the JSON names the failing side and how
to fix it. The three cases you are most likely to see:

| `engine.detail` | Meaning | Fix |
|---|---|---|
| `The Python interpreter is not configured…` | `PYTHON_BIN` empty in `.env` | re-run `scripts\setup.ps1` |
| `…did not return JSON` / `ModuleNotFoundError: No module named 'ortools'` | `PYTHON_BIN` points at the system Python, not the venv | set it to `.venv\Scripts\python.exe` |
| `interpreter present (not executed)` | your PHP has no `proc_open` (should not happen locally) | check `php -i | findstr disable_functions` |

Front-end development (later phase): `npm run dev` in a second window; Vite
proxies `/api` to `http://127.0.0.1:8080`, so you do not need CORS.

---

## 6. Run the tests

```powershell
powershell -ExecutionPolicy Bypass -File scripts\test.ps1
```

It runs seven checks and prints a final table. Expected output:

```
==> PHP unit tests
PHP 8.2.4 | 298 tests | 2 345 assertions | 0 failure(s) | 24 ms

==> PHP front-controller smoke test
front controller smoke: PASS (status=ok)

==> Front end (TypeScript + bundle)
../public/assets/index-XXXXXXXX.js  ...  ✓ built in 900ms

==> Front-end consistency (classes, tokens)
stylesheet: 134 class selectors, 38 tokens, 131 classes used in TSX
0 problem(s).

==> Python solver tests
Ran 13 tests in 0.2s ... OK

==> Engine probe (what /api/health runs)
{"ok":true,...,"ortools":"9.15.6755","solvers":{"glop":true,"scip":true,"cbc":true}}

==> Migrations (applied vs pending)
[ ok ] 0001_uploads_and_schedule.sql
[ ok ] 0002_optimisations.sql
[ ok ] 0003_operations.sql
[ ok ] 0004_authentication.sql

4 applied, 0 pending.

==> Validation against exact MIPs
claims of proven optimality: 120   non-optimal outcomes: 0   failures: 0

==> Documentation checks
25 markdown files, 0 problem(s)

Suite                              Status Detail
-----                              ------ ------
php unit (tests/php/run.php)       PASS   see output above
php smoke (tests/php/smoke.php)              PASS   PASS
front end (npm run build)                    PASS   public/assets built
check_frontend.py                            PASS   0 problem(s)
python unittest (solver + probe)             PASS   13 tests
engine probe (optimizer/health_probe.py)     PASS   "ok":true
migrations (tools/migrate.php --status)      PASS   0 pending
validate.py                                  PASS   120 trials, 0 failures
check_docs.py                                PASS   0 problems

All suites passed.
```

If the smoke test reports `status=degraded`, that is honest, not a failure: it
means the database or the Python interpreter is not reachable yet. Open
`http://127.0.0.1:8080/api/health` to see which one and fix `.env`.

Individual suites:

```powershell
php tests\php\run.php                       # no Composer needed, no DB touched
npm run build                                # TypeScript + Vite bundle
npm run dev                                  # UI dev server (proxies /api to PHP)
php tools\migrate.php --status               # schema applied vs pending
php tools\migrate.php                        # apply pending migrations
.\.venv\Scripts\python.exe -m unittest discover -s tests -v
.\.venv\Scripts\python.exe tools\validate.py --trials 60 --seed 13
.\.venv\Scripts\python.exe tools\check_docs.py
```

Add `-v` to the PHP runner for per-assertion output. Non-zero exit code means a
failure; paste the whole output when reporting.

---

## 7. Common problems

| Symptom | Cause | Fix |
|---|---|---|
| `php is not recognized` | PHP not on `PATH` | new terminal, or set `$env:PHP_BIN` |
| `could not find driver` (PDO) | `pdo_mysql` not enabled | uncomment `extension=pdo_mysql` in `php.ini`, restart terminal, `php -m` to confirm |
| Composer: `openssl` / certificate error | no CA bundle | set `curl.cainfo` + `openssl.cafile` (§1) |
| `pip install ortools` builds from source | Python has no matching wheel | use Python 3.12 (not 3.13/3.14 preview) or `--only-binary=:all:`, which fails instead of compiling |
| `/api/health` says engine missing | `PYTHON_BIN` path wrong | it must be the **venv** python, not the system one |
| `engine.detail` mentions `ModuleNotFoundError` | venv exists but OR-Tools was not installed into it | `.\.venv\Scripts\python.exe -m pip install -r requirements.txt` |
| migrate.php: `was already applied but the file has changed` | an applied migration was edited | revert it exactly (`git checkout -- database/migrations/`), then add a new file |
| migrate.php: `Cannot connect to the database` | wrong `DB_*` in `.env` or MariaDB service stopped | check `net start | findstr -i maria` |
| `Unknown database` | DB not created | re-run `scripts\setup.ps1` |
| Port 8080 busy | another app | `scripts\serve.ps1 -Port 8081` (then update `APP_URL`) |
| `/` says "front end not built" | `public/assets/` missing (fresh clone) | `npm install && npm run build` |
| `npm run build` fails on a type error | TypeScript is strict on purpose | the error names file and line; report it, it is a real defect |
| `/app` renders but the status pill says "API unreachable" | PHP not running at :8080, or you opened the Vite dev server without `serve.ps1` | run both, or open `/app` on the PHP origin |
| `/app` says "Connect sign-in" | `VITE_CLERK_PUBLISHABLE_KEY` is missing at build time | set the public key, then run `npm run build` |
| Protected API returns `E1102` | Clerk issuer/JWKS is missing, keys cannot be fetched, or the account store is unavailable | check `CLERK_DOMAIN`/`CLERK_ISSUER`, HTTPS access, PHP OpenSSL/cURL, DB credentials and migration `0004` |
| Protected API returns `E1104` | a local account already uses the Clerk profile email | automatic linking is disabled; resolve the duplicate local account separately |
| Files created but `.gitignore` hides them | expected for `.env`, `vendor/`, `.venv/`, `storage/` | do not commit these |

---

## 8. What is verified where — read this before trusting a claim

The agent's sandbox has Python, Node and WebAssembly PHP 8.4.29. OpenSSL is
available for the RS256 authentication tests, but there is no native PHP,
PDO driver, MariaDB server or real browser here. That produces different
levels of confidence, and the project uses them explicitly:

| Area | Verified by agent? | How | Your check |
|---|---|---|---|
| Python solver, CLI, benchmarks, validation vs exact MIPs | **Yes, executed** | real CPython 3.12/3.11 runs with OR-Tools | `scripts\test.ps1` re-runs them |
| Pure PHP logic: `.env` parsing, router, error catalog, JSON envelopes, health snapshot, probe payload parsing | **Yes, executed** | same test file executed in wasm PHP 8.4.29 (298 tests / 2,345 assertions) | same file on native PHP 8.2.4 |
| Clerk JWT verification and ownership isolation | **Yes, executed in PHP-WASM** | public precomputed JWT vectors, RS256 signature and claim checks, cross-user file-store tests | native PHP + live Clerk JWKS + MariaDB on your PC/server |
| Live Clerk sign-in, JWKS fetch, MariaDB identity writes, Flutter tokens | **No** | no deployment credentials, MariaDB driver or Flutter app in the sandbox | configure one shared Clerk app and run the flows below |
| Migration planning: ordering, naming, checksum immutability, SQL splitting | **Yes, executed** | pure functions in wasm PHP, plus a plan over the real `database/migrations/*.sql` | `scripts\test.ps1` |
| Migration SQL actually applied to MariaDB | **No** | no MySQL server/driver in sandbox; statements parsed as MySQL DDL only | `scripts\setup.ps1`, then `php tools\migrate.php --status` |
| `proc_open` → Python spawn, timeout, output capping | **No** | sandbox PHP lacks `proc_open`; argv/path/truncation logic is unit-tested | `/api/health` on your PC (it runs the real probe) |
| Front end: TypeScript types, Vite build, bundle and API Bearer-token regression | **Yes, executed** | `tsc --noEmit`, `vite build`, and 13 frontend tests in the sandbox | `npm run build` in `scripts\test.ps1` |
| Front end: how it actually looks in your browser | **No** | the sandbox has no browser to render it | open `/`, `/sign-in`, `/sign-up`, `/app` and `/account`; report what looks off |
| Front end: class/token consistency | **Yes, executed** | `tools/check_frontend.py` — every class name in TSX exists in the stylesheet; verified by injecting a typo and watching it fail | `scripts\test.ps1` |
| PHP serving HTML (`/`, `/app/*`, `/sign-in/*`, `/sign-up/*`, `/account/*`) | **Partly** | `Html::spa()` unit-tested (built, unbuilt, empty bundle, escaping) and the smoke test asserts `GET /` is HTML | `scripts\serve.ps1` then `/` and `/app` |
| PHP syntax of every file | **Yes** | PHP parser pass over all files | `php -l` if you want |
| Excel and PDF export | **Yes** | both writers are pure PHP — `tools\export.php` / `tools\export_pdf.php` build the fixture plans in the sandbox, and `tools\export_check.py` / `tools\pdf_check.py` re-read them with openpyxl / pypdf | you open the same files in Excel and a PDF reader |
| Database access, migrations | **No** | no MySQL driver in sandbox | `scripts\setup.ps1` then health |
| Composer / npm / Vite builds | **Partly** | npm dependencies and Vite build executed in sandbox; Composer/native Windows scripts not executed | `scripts\setup.ps1` |
| Windows paths, PowerShell scripts, encoding | **No** | no Windows environment | first run, then report |

Rules that follow from this, and are enforced in `docs/AGENTS.md`:

* The agent never writes "tests pass" for an area in the third block. It writes
  "written, not executed here — run `scripts\test.ps1`".
* Every new PHP file ships with at least one assertion in `tests/php/run.php`
  when its logic allows it without extensions.
* When you report a failure, paste the **command and full output**; that becomes
  a regression test before the fix.

---

## 9. Daily loop

```powershell
git pull                                  # get agent changes
powershell -File scripts\setup.ps1        # only if dependencies changed
powershell -File scripts\test.ps1         # before and after your own changes
powershell -File scripts\serve.ps1        # then open the app
```

Report back: the command, the output, and what you expected instead. Screenshots
help for UI issues; text is better for test failures.

---

## 10. Deliberately not used

* **Docker / Docker Desktop** — decided against; it adds a daemon, a large
  download and a second OS layer to a stack that needs none of it.
* **WSL** — optional at most; native Windows works with the scripts above.
* **WAMP bundles with pinned old PHP** — prefer a current PHP 8.2/8.3 so local
  behaviour matches production.
* **A local queue/worker** — the architecture is on-demand subprocess
  (ADR-0002); locally `proc_open` simply runs your venv Python.
* **Hosting assumptions locally** — `disable_functions`, LVE limits and
  timeouts do not exist on your PC, so a local pass does **not** prove hosting
  compatibility. That remains a separate, deferred gate (`docs/STATUS.md` §2).
