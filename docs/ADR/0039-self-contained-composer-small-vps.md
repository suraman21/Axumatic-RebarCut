# ADR-0039: Self-contained Composer dependencies and a small-VPS target

**Status:** accepted; updates the deployment-target portion of ADR-0038  
**Date:** 2026-12-28  
**Deciders:** user request, recorded for implementation  
**Affects:** Composer dependency delivery, CI, P5 deployment readiness, and the current development target

## Context

The user wants a clone or pull to contain the PHP dependencies instead of
requiring a separate Composer setup. The user also selected a small VPS as the
current development target. The starting profile is **2 vCPU / 2 GB RAM**, with
measured scaling headroom up to **4 vCPU / 8 GB RAM**. The provider and final
size are not confirmed, and no server credentials or access have been supplied.

ADR-0038 remains valid about removing the local-PC prerequisite. This ADR only
updates the hosting-target and dependency-delivery decisions.

## Decision

1. **Commit the real Composer lockfile and vendor tree.** `composer.lock` and
   `vendor/` are not ignored. The lockfile pins one resolved version of every
   package; it is produced by Composer, never hand-written. The vendor tree is
   the exact tree produced by that locked installation.
2. **Use GitHub Actions to produce the files.** The workflow on the current
   branch uses PHP 8.3 and Composer. Ordinary runs use `composer install` and
   the existing lockfile. A manually dispatched `update` input is required to
   resolve newer package versions. The workflow commits `composer.lock` and
   `vendor/` back to the same branch, while preserving Composer's root commit
   metadata in `vendor/composer/installed.php` to avoid self-referential commits.
   It does not commit credentials, `.env`, runtime storage, `node_modules`, or
   generated frontend assets.
3. **Use a small VPS as the current target.** Start validation at 2 vCPU / 2 GB
   RAM. Do not assume that profile is sufficient until the hosting probes and
   benchmarks pass. Scale toward 4 vCPU / 8 GB RAM only from measured need.
   Shared hosting remains an optional later target, not a prerequisite.
4. **Keep the application model unchanged.** PHP remains on demand, with file
   sessions/cache and synchronous execution. Do not add Redis, Cron, a resident
   queue worker, a custom daemon, or another listening service. Fortify and
   Passport package routes remain disabled until their approved flows exist.

## Consequences

**Positive:** A clone or pull contains the exact PHP dependency tree, and normal
install/validation does not silently change package versions. The small-VPS
profile gives development a concrete resource starting point without naming a
provider.

**Accepted costs:** The Git repository is larger because `vendor/` is committed.
A clone still needs target-specific `.env` values, MariaDB, Python/OR-Tools, and
the frontend build; committed PHP vendor files do not prove those services or
the web SAPI work.

**Verification boundary:** Actions can prove Composer resolution and produce a
locked tree. It cannot prove MariaDB, Laravel boot, Python process execution,
web-SAPI behavior, or hosting compatibility without running on the selected
VPS. No hosted result is inferred from CI or sandbox output.

## Evidence

- User direction on 2026-12-28: commit `composer.lock` and `vendor/`; use
  GitHub Actions for dependency installation; start at 2 vCPU / 2 GB RAM and
  consider scaling to 4 vCPU / 8 GB RAM; lock the current target to a small VPS.
- User direction on 2026-12-28: the user will provision the testing environment
  and may select PHP 8.3, 8.4, or 8.5. This is a runtime choice, not a request
  to rewrite the Composer lock; stable package versions remain generated and
  committed by Actions, and low-end targets keep on-demand execution.
- `.github/workflows/composer-dependencies.yml` is the reproducible dependency
  preparation path. Its output must be inspected and recorded in
  [`STATUS.md`](../STATUS.md).
- Recorded Actions runs through `53228004843` passed Composer resolution and
  `composer validate --strict`; the PHP application test step also passed in
  runs `53176015078`, `53176101245`, `53176252259`, `53177508900`,
  `53177775340`, `53177912286`, and `53228004843`. The resulting lockfile and
  vendor tree were committed. A fresh shallow clone was checked for
  `composer.lock` and `vendor/autoload.php`. The latest run created no new
  dependency commit.
