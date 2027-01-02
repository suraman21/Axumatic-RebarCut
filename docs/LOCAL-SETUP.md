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
| `PYTHON_BIN` | `C:\...\Axumatic-RebarCut\.venv\Scripts\python.exe` | **absolute**, forward slashes fine |
| `PYTHON_PROJECT_ROOT` | `C:\...\Axumatic-RebarCut` | absolute |
| `DEVICE_AUTH_REQUIRED` | blank | blank follows `APP_ENV`; set `true` to require device credentials locally, or `false` only for explicit local/test compatibility |
| `DEVICE_PAIRING_ENABLED` | `true` | pairing still requires an operator-issued, single-use code |

Windows paths in `.env`: either escape backslashes (`C:\\dev\\rebar`) or use
forward slashes (`C:/dev/rebar`). The loader accepts both.

### Browser and Android device pairing

The saved-project workspace has no accounts, email addresses, passwords, or per-user ownership. Every enrolled device shares the same workspace. With the default local `APP_ENV`, device authentication is optional for compatibility; set `DEVICE_AUTH_REQUIRED=true` to exercise the same protected boundary locally.

1. Open `/app`. If pairing is required, **Connect this browser** displays a generated device ID. The Flutter app displays its ID on **Connect this device**.
2. On the PHP host, run the command shown by that screen, substituting the displayed ID and a descriptive name:

   ```powershell
   php scripts\device-access.php pair --device-id DEVICE_ID --name "Pixel 9"
   ```

3. Enter the single-use code before it expires. The browser receives an HttpOnly cookie; Android receives a bearer token once and stores it with Flutter Secure Storage. Do not commit or share the code.
4. Use `php scripts\device-access.php list` to inspect device records and `php scripts\device-access.php revoke --device-id DEVICE_ID` to revoke that device's tokens.

Production requires authentication by default for every `APP_ENV` except explicit `local` and `testing`; unknown values fail closed. Use HTTPS and do not set `DEVICE_AUTH_REQUIRED=false` on a public deployment. Device authentication is a shared-workspace boundary, not per-user authorization. See [the API contract](API.md) for the endpoints and security limits.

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

Applied 3, skipped 0, failed 0.
[ok]   migrations   applied
Environment ready.
  Start the app:  powershell -File scripts\serve.ps1
  Run the tests:  powershell -File scripts\test.ps1
```

Migrations are plain SQL you can read (`database/migrations/`) and re-check any
time without changing anything:

```powershell
php tools\migrate.php --status      # [ ok ] 0001_… / [todo] 0002_…  + "3 applied, 0 pending."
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
| `http://127.0.0.1:8080/app` | the workspace: sidebar, KPIs, "System status" (engine + database) and "Start here" |
| `http://127.0.0.1:8080/api/health` | `{"status":"ok","engine":{"ok":true,"executed":true,...},"database":{"ok":true,...}}` |

The workspace provides schedule upload and import review, saved plans, explicit
save/edit actions, non-saving stock comparisons, and PDF/XLSX downloads. The
engine and database panels show **live** values from `/api/health`; click the
status pill in the top bar to re-run the engine probe. The API and import formats
are specified in [API.md](API.md).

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

The script runs the PHP, device-credential, front-controller, frontend,
Python, engine, migration, randomized validation, and documentation suites,
then prints a final status table. See [TESTING.md](TESTING.md) for the current
test strategy and the distinction between executed checks and pending ones.

If the smoke test reports `status=degraded`, that is honest, not a failure: it
means the database or the Python interpreter is not reachable yet. Open
`http://127.0.0.1:8080/api/health` to see which one and fix `.env`.

Individual suites:

```powershell
php tests\php\run.php                       # no Composer needed, no DB touched
php tests\php\smoke.php                      # front-controller smoke test
php tests\e2e\device_credentials.php         # isolated device credential regression
npm run test:frontend                        # frontend regression tests
npm run build                                # TypeScript + Vite bundle
npm run dev                                  # UI dev server (proxies /api to PHP)
php tools\migrate.php --status               # schema applied vs pending
php tools\migrate.php                        # apply pending migrations
.\.venv\Scripts\python.exe -m unittest discover -s tests -v
.\.venv\Scripts\python.exe tools\validate.py --trials 60 --seed 13
.\.venv\Scripts\python.exe tools\check_docs.py
\.venv\Scripts\python.exe tools\check_frontend.py
```

Add `-v` to the PHP runner for per-test output. Non-zero exit code means a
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
| Files created but `.gitignore` hides them | expected for `.env`, `vendor/`, `.venv/`, `storage/` | do not commit these |

---

## 8. What is verified where — read this before trusting a claim

The sandbox supports real CPython, Node, and WebAssembly PHP, but those are not
substitutes for native PHP, deployed HTTP, Android, or browser verification.
Current status:

| Area | Executed in this workspace | Still required for deployment/release |
|---|---|---|
| Python tests | **121 passed** with CPython 3.11.2 and OR-Tools 9.15.6755 | rerun after environment changes; real production interpreter and `proc_open` remain unverified |
| PHP unit tests | **292 tests / 2,338 assertions / 0 failures** in PHP-WASM 8.5.14, with the existing storage-writability warning | run `php tests\php\run.php` on native PHP and the real host |
| Device credential front controller | **8/8 checks passed** in PHP-WASM, including cookie/Bearer precedence and revocation; a request-handler browser-pairing probe also passed | verify cookies, TLS, rate limiting, storage permissions, and revocation through real HTTPS deployment and a browser |
| Frontend | TypeScript passed, **24/24 regression tests passed**, and the Vite production build succeeded | exercise the responsive UI and saved-project flows in a real browser |
| Documentation and static consistency | documentation and frontend consistency checks passed; Dart grammar parsed **15 files with 0 syntax-error files**; **9 Android XML files parsed** | Dart grammar/XML parsing is not Flutter analysis, Android compilation, or device testing |
| Flutter/Android | source and configuration are present | verified Flutter SDK, `pub get`, analyzer/tests, Java/Gradle/Android SDK, physical or emulator tests, signed AAB, privacy hosting, and Play review remain pending |
| PowerShell, MariaDB, and hosting | not executed in this Linux sandbox | run `scripts\test.ps1`, migrations, native `proc_open`, Windows paths, and hosting checks on the target system |

Rules that follow from this, and are enforced in `docs/AGENTS.md`:

* Do not promote source inspection, WebAssembly execution, or grammar parsing
  into native-PHP, real-browser, Flutter, or deployed-server verification.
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
