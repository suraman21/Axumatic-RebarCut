# ADR-0034: Remove account authentication

- **Status:** accepted
- **Date:** 2026-12-28
- **Deciders:** user request, recorded for implementation
- **Affects:** web and Flutter clients, PHP API, database migrations, setup documentation
- **Supersedes:** ADR-0033 and the identity/token portions of ADR-0032

## Context

The user explicitly removed sign-in and sign-up from the product. The previous
implementation included account screens, a provider session, API tokens,
backend ownership checks and account-related database records. Keeping any of
those paths would leave a second, unused identity system in the workspace.

## Decision

The web and Flutter applications open the cutting-plan workspace directly and
call the existing PHP API without a provider session or authorization token.
Account routes, account/profile UI, provider configuration, authentication
classes, token verification and per-user ownership rules are removed. The
optimisation, import, history and export paths remain unchanged.

Migration `0005_remove_account_authentication.sql` removes the old identity
records and ownership columns while retaining schedules and generated plans.
It is forward-only: previously applied migration files are not edited. Back up
the database before applying the cleanup migration; the removed account and
ownership data cannot be restored by the application.

## Consequences

**Positive:** there is one workspace and one API contract across web and
Android, with no dependency on a sign-in session.

**Negative / accepted costs:** schedules and plans are available to clients
that can reach the deployment API. Network-level access controls, if required,
must be provided by the hosting environment rather than by an application
account system.

**Neutral:** the PHP/Python calculation engine, result validation and
optimality labels are unchanged. Existing stored schedule and plan files are
retained.
