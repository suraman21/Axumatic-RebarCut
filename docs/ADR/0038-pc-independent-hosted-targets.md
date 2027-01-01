# ADR-0038: PC-independent development with hosted-target readiness

> **Target update:** [ADR-0039](0039-self-contained-composer-small-vps.md)
> selects a small VPS as the current development target and defines
> self-contained Composer dependency delivery. The no-PC prerequisite and
> historical decisions in this ADR remain unchanged.

**Status:** accepted; supersedes ADR-0037  
**Date:** 2026-12-28  
**Deciders:** user request, recorded for implementation  
**Affects:** Step 1 (P7-01–P7-06), runtime and dependency checks, deployment probes, and validation evidence

## Context

The user may not have a local PC available. The earlier ADR-0037 made a Windows
PC, a PHP upgrade, and local end-to-end testing prerequisites for the Laravel
migration. That direction is reversed. Shared hosting and an inexpensive VPS
are both candidate deployment targets; no provider, credentials, or server
access has been supplied.

The application still targets Laravel 13 on PHP 8.3+ with MariaDB. The existing
legacy front controller remains active while the foundation is built, and the
approved Fortify/Passport architecture in ADR-0034–0036 is unchanged.

## Decision

1. **No local-PC prerequisite.** Windows, XAMPP, PowerShell, a local PHP
   upgrade, and local end-to-end testing are not required to continue Step 1.
   They may remain useful optional developer tooling, but they are not a gate.
2. **Work in the available repository environment.** The agent uses the checks
   available in the sandbox and records exactly what ran. A missing native
   extension, Composer executable, database driver, server, or browser is
   reported as unverified rather than replaced with a claim.
3. **Evaluate shared hosting and a cheap VPS as first-class targets.** Shared
   hosting is constrained by the web SAPI, `disable_functions`, paths,
   permissions, and resource limits. A VPS can provide more control, but it is
   not presumed compatible merely because it has a shell. Neither target is
   selected or validated without actual access and evidence.
4. **Step 1 is P7-01–P7-06 only:** the approved architecture, configuration-
   driven requirements and upgrade runbook, target runtime/dependency readiness,
   the Laravel foundation, and additive schema compatibility. P7-07 onward
   remains later work; this decision does not enable Fortify or Passport routes.
5. **Target probes belong to readiness now.** The hosting probe is prepared in
   the repository and run against an actual selected shared-hosting or VPS
   target when access is available. It is not deferred until after a local-PC
   test. A hosted compatibility claim requires output from that target.
6. **Keep deployment portable.** Use the `public/` document root, standard
   Composer/vendor deployment, portable paths, file sessions/cache, and
   synchronous/on-demand execution. Do not introduce Redis, a resident queue
   worker, a custom daemon, Cron, or another listening service for Step 1.

## Consequences

**Positive:** Implementation can continue without access to the user's PC.
Both low-cost hosting shapes are evaluated against the same application
contract, and missing hosted evidence remains explicit.

**Negative / accepted costs:** A full native PHP 8.3+ runtime with all required
extensions, Composer resolution, MariaDB execution, Laravel boot, and hosted
web-SAPI checks may remain pending when those facilities are unavailable. No
lockfile is invented and no hosted result is inferred from a sandbox run.

**Neutral:** Laravel 13, Fortify sessions for React, Passport 13 PKCE/guard for
Flutter, the existing binary-UUID ownership model, and the account policy in
ADR-0034–0036 remain unchanged.

## Alternatives considered

| Alternative | Why rejected |
|---|---|
| Require the user's PC again | The user explicitly may be unavailable and reversed that dependency. |
| Choose shared hosting without access | No provider or evidence supports a compatibility claim. |
| Choose a VPS without access | A shell alone does not prove the web SAPI, Python spawn, database, or permissions. |
| Defer all hosting probes until a later phase | Target readiness is part of the current Step 1 scope. |
| Treat PHP-WASM as native Laravel validation | WASM can exercise dependency-free logic, not Composer, PDO, the web SAPI, or MariaDB. |

## Evidence

- User direction on 2026-12-28: no local-PC dependency; consider shared hosting
  and a cheap VPS; finish Step 1 before the next step.
- Sandbox PHP-WASM runs dependency-free application tests; native PHP and
  hosted MariaDB/Laravel validation are recorded separately in `docs/STATUS.md`.
- `tools/laravel13_check.php` and `tools/hosting_check.php` are read-only target
  probes; their output must come from the environment being assessed.
