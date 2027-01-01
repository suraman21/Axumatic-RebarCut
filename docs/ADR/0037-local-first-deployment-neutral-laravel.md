# ADR-0037: Local-first, deployment-neutral Laravel development

> **Superseded:** This record is retained as history. ADR-0038 replaces its
> local-PC prerequisite and deferred-hosting sequence with PC-independent
> development and shared-hosting/cheap-VPS target evaluation.

**Status:** superseded by [ADR-0038](0038-pc-independent-hosted-targets.md) on 2026-12-28  
**Date:** 2026-12-28  
**Deciders:** user request, recorded for implementation  
**Affects:** local development, Laravel 13 implementation, deployment probes, and P7 task ordering

## Context

The user is developing and testing on their local PC. They are not currently using shared hosting and do not want the implementation to assume that shared hosting is available. A VPS is a possible future deployment target, but the deployment environment will be chosen only after local end-to-end testing.

Laravel 13 requires PHP 8.3+. The repository's earlier local setup notes record PHP 8.2.4, so the local runtime must be upgraded before the Laravel application can be installed and tested.

## Decision

Development and end-to-end verification will happen on the user's local PC. Shared hosting is not assumed to be the current or required deployment target. The application and its deployment documentation will remain compatible with a future VPS as well as any later shared-hosting decision.

Application code will use portable paths and standard Composer/vendor deployment rather than cPanel-specific commands or paths. VPS compatibility will be treated as a requirement, not as a reason to choose VPS now. No custom daemon, resident queue worker, Redis, or new listening service will be introduced by the authentication migration.

Environment probes are evidence for a particular deployment target, not blockers for local implementation. The user will test the application end to end on the local PC and decide where to deploy it later. Local Laravel 13 testing requires PHP 8.3+; the earlier PHP 8.2.4 local runtime must be upgraded before that test.

## Consequences

**Positive:** Local implementation can proceed without waiting for shared-hosting access, and the future VPS option remains open. Deployment claims will be based on evidence from the environment actually selected.

**Negative / accepted costs:** The local PC needs PHP 8.3+ and the required extensions before Laravel dependencies can be installed. VPS-specific web-server, process, permission, and deployment checks remain to be performed when that environment is selected.

**Neutral:** The Laravel 13, Fortify, Passport, React, Flutter, MariaDB, and account-policy decisions in ADR-0034–0036 remain unchanged.

## Alternatives considered

| Alternative | Why rejected |
|---|---|
| Assume shared hosting is currently in use | The user explicitly said it is not currently being used. |
| Require VPS before continuing | The user deferred the deployment decision until after local testing. |
| Block local coding on a hosting probe | Probes validate a selected environment; they are not prerequisites for local development. |
| Assume the existing PHP 8.2.4 runtime can run Laravel 13 | Laravel 13 requires PHP 8.3+. |

## Evidence

- User direction on 2026-12-28: local PC development/testing now, possible VPS later, deployment decision after end-to-end testing.
- Laravel 13 runtime requirement: PHP 8.3+.
- Existing local runtime note: `docs/LOCAL-SETUP.md` records PHP 8.2.4 and must be updated before the Laravel test run.
