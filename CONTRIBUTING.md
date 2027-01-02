# Contributing

Read `docs/AGENTS.md` first — it contains the invariants, the definition of done
and the forbidden actions. This file covers setup and mechanics.

---

## 1. Set up

### Python engine (works today)

```bash
python3 -m venv .venv
.venv/bin/pip install --only-binary=:all: -r requirements.txt
.venv/bin/python -m unittest discover -s tests -v
```

### PHP application (Phase 1)

The Laravel 12 target requires PHP 8.2+ CLI with the extensions listed in
`composer.json`. ADR-0039 commits the real `composer.lock` and `vendor/` tree,
so a clone or pull contains PHP dependencies without a separate Composer
install. Composer 2.7+ is only needed to verify or deliberately update them.
ADR-0041 records the scoped PHP 8.2/Laravel 12 rollback; the legacy application
may remain on its existing runtime during an explicit front-controller rollback.
No local PC or container is a prerequisite; use an available environment or the
selected small-VPS target.

```bash
# Optional verification/reinstall; the committed vendor tree is already present.
composer install --no-interaction --no-progress
php -S 0.0.0.0:8080 -t public      # temporary check only; production uses the target web server
```

### Front end (Phase 1)

```bash
npm ci --no-audit --no-fund
npm run dev      # Vite, proxying /api to the PHP server
npm run build    # emits public/assets/
```

`node_modules/` and `public/assets/` are never committed.

---

## 2. Standards

| Area | Rule |
|---|---|
| PHP | PSR-12, `declare(strict_types=1)` in every file, typed properties and params, no `?>` at end of file |
| PHP errors | exceptions internally, the §7 error taxonomy at the boundary, never `die()`/`var_dump` |
| TypeScript | `strict: true`, no `any` in exported signatures, types generated for API payloads or hand-written in `resources/types/` |
| Python | `ruff` (lint + format), line length 100, type hints on public functions, no `print` outside `tools/` |
| SQL | lowercase keywords, explicit column lists, no `SELECT *` in application queries |
| Markdown | one H1 per file, tables for structured data, numbers always cite their source file |
| Commits | Conventional Commits: `feat:`, `fix:`, `perf:`, `docs:`, `test:`, `refactor:`, `chore:` |

Both `.editorconfig` and `pyproject.toml` (ruff config) are in the repository;
configure your editor instead of negotiating style in review.

---

## 3. Branch and commit

* Work happens on the session branch; `main` is only updated by the maintainer.
* One logical change per commit. A commit that touches the solver **and** the
  UI should be two commits.
* Commit message body must state: what changed, why, and what was verified
  (e.g. "validate.py 200 trials, 0 failures; benchmark M/L unchanged").
* Never commit: `.env`, credentials, `storage/` contents, `node_modules/`,
  `public/assets/`, or large binaries. The explicit ADR-0039 exception is the
  Composer-generated `composer.lock` and `vendor/` tree; do not hand-edit it.

---

## 4. Pull request checklist

- [ ] Acceptance criteria of the task met and stated in the PR description
- [ ] Tests added/updated; every suite run in the available environment is green, with unrun target checks marked explicitly
- [ ] Solver changes: `tools/validate.py` 0 failures + benchmarks recorded
- [ ] Contracts changed: `docs/API.md` / `docs/DATA-MODEL.md` updated
- [ ] Decision changed: new ADR
- [ ] `docs/TASKS.md` status updated; `docs/STATUS.md` session log appended
- [ ] No invariant (I1–I12) weakened — or the PR explains why an ADR is needed
- [ ] No new dependency without a justification line (licence, size, shared-hosting fit)

---

## 5. What reviewers look at, in order

1. **Correctness of numbers** — does anything let a wrong cutting list reach a
   user? (I1, I2, I4, I7)
2. **Import honesty** — are lengths imported as-is, are bad rows explained
   rather than dropped? (I6)
3. **Process boundary** — `proc_open` argv form, absolute paths, timeouts,
   termination, no shell strings.
4. **Data safety** — immutability, migrations forward-only, no destructive change
   without a backup step.
5. **Cost and simplicity** — did the change add infrastructure, a service, a
   dependency, or a background job without need? (I12)
6. Style last; the tooling handles it.

---

## 6. Reporting a problem with a plan

If a user reports a bad cutting plan, capture before fixing:

1. the uploaded file (or a minimal reproduction),
2. the mapping version,
3. the optimisation id (which stores params, engine version and timings),
4. what was expected and what was produced.

Add it as a fixture if the importer is implicated, or as a failing case in
`tools/validate.py` if the solver is. Reproduce first, then fix — a plan bug that
cannot be reproduced is a bug that will return.

---

## 7. Release

1. All Epic P4 tasks done.
2. `docs/STATUS.md` metrics re-measured on the server; budgets met.
3. Tag the release; export DB and `storage/` snapshot first.
4. Deploy per `docs/DEPLOY.md` (written in P4-04), then run the smoke script.
5. Keep the previous release available for rollback; verify one stored
   optimisation still exports identically after the upgrade.
