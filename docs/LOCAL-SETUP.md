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
| PHP | **8.2 or 8.3** (8.2 minimum) | production target is 8.2+; 8.4 works but is not the deployment target | `php -v` |
| Composer | 2.7+ | PhpSpreadsheet, Dompdf, PHPUnit | `composer -V` |
| Python | **3.12.x** (3.11–3.13 supported) | production server runs 3.12.16; OR-Tools 9.15 needs ≥3.9 | `python --version` |
| Node.js | **20 or 22 LTS** | Vite + TypeScript build | `node -v` |
| npm | 10+ | ships with Node 20/22 | `npm -v` |
| MariaDB | **11.4** (MySQL 8.0 also works) | matches the production server | `mariadb --version` |
| Git for Windows | any current | clone, PowerShell use | `git --version` |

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
5. creates the database if it does not exist and runs migrations;
6. prints a summary of what succeeded and what was skipped, with the reason.

Expected tail of output:

```
[ok]   python venv  .venv\Scripts\python.exe
[ok]   ortools      9.15.6755
[ok]   composer      vendor\ installed
[ok]   node          packages installed
[ok]   database      axumatic_rebarcut (0 migrations pending)
Environment ready. Run:  powershell -File scripts\serve.ps1
```

---

## 5. Run the application

```powershell
powershell -ExecutionPolicy Bypass -File scripts\serve.ps1
```

Expected:

```
Axumatic RebarCut — local server
  PHP       8.3.x  (built-in server)
  Document  ...\public
  URL       http://127.0.0.1:8080
  Press Ctrl+C to stop.
```

Then open these two URLs in order:

| URL | Expected |
|---|---|
| `http://127.0.0.1:8080/api/health` | `{"status":"ok","engine":{...},"database":{...}}` |
| `http://127.0.0.1:8080/` | the app shell ("Axumatic RebarCut — setup ok") |

If `/api/health` returns `{"status":"degraded"}` the JSON explains which side
failed (engine path, database connection) and how to fix it — that endpoint
exists precisely so setup problems are readable instead of a blank page.

Front-end development (later phase): `npm run dev` in a second window; Vite
proxies `/api` to `http://127.0.0.1:8080`, so you do not need CORS.

---

## 6. Run the tests

```powershell
powershell -ExecutionPolicy Bypass -File scripts\test.ps1
```

It runs three suites and prints a final table. Expected output:

```
==> PHP unit tests
PHP 8.3.x | 42 tests | 150 assertions | 0 failure(s) | 21 ms

==> PHP front-controller smoke test
front controller smoke: PASS (status=ok)

==> Python solver tests
Ran 8 tests ... OK

==> Validation against exact MIPs
claims of proven optimality: 120   non-optimal outcomes: 0   failures: 0

==> Documentation checks
25 markdown files, 0 problem(s)

Suite                              Status Detail
-----                              ------ ------
php unit (tests/php/run.php)       PASS   see output above
php smoke (tests/php/smoke.php)    PASS   PASS
python unittest                    PASS   OK
validate.py                        PASS   120 trials, 0 failures
check_docs.py                      PASS   0 problems

All suites passed.
```

If the smoke test reports `status=degraded`, that is honest, not a failure: it
means the database or the Python interpreter is not reachable yet. Open
`http://127.0.0.1:8080/api/health` to see which one and fix `.env`.

Individual suites:

```powershell
php tests\php\run.php                       # no Composer needed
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
| `Unknown database` | DB not created | re-run `scripts\setup.ps1` |
| Port 8080 busy | another app | `scripts\serve.ps1 -Port 8081` (then update `APP_URL`) |
| Files created but `.gitignore` hides them | expected for `.env`, `vendor/`, `.venv/`, `storage/` | do not commit these |

---

## 8. What is verified where — read this before trusting a claim

The agent's sandbox has Python, Node and a WebAssembly PHP (8.4) with **json and
ctype only** — no mbstring, zip, dom, gd or PDO drivers. That produces three
different levels of confidence, and the project uses them explicitly:

| Area | Verified by agent? | How | Your check |
|---|---|---|---|
| Python solver, CLI, benchmarks, validation vs exact MIPs | **Yes, executed** | real CPython 3.12/3.11 runs with OR-Tools | `scripts\test.ps1` re-runs them |
| Pure PHP logic: `.env` parsing, router, error catalog, JSON envelopes, health snapshot | **Yes, executed** | same test file executed in wasm PHP 8.4 | same file on native PHP 8.2/8.3 |
| PHP syntax of every file | **Yes** | PHP parser pass over all files | `php -l` if you want |
| PhpSpreadsheet import, Dompdf export | **No** | needs zip/dom/gd — absent in sandbox | you run the fixtures |
| Database access, migrations | **No** | no MySQL driver in sandbox | `scripts\setup.ps1` then health |
| Composer / npm / Vite builds | **No** | not installed in sandbox | `scripts\setup.ps1` |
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
