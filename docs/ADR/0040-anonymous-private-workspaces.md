# ADR-0040: Anonymous private workspaces with no account requirement

**Status:** accepted; supersedes the account-required client flows in ADR-0034–0036
**Date:** 2026-12-28
**Deciders:** user request to remove sign-in/sign-up and start immediately
**Affects:** React, Flutter Android, project API identity resolution, and owner isolation

## Context

The user asked to remove the entire sign-in and sign-up options so visitors can
browse the web or install the app and start using it immediately. The earlier
Fortify/Passport/Clerk flow made the workspace inaccessible without an account.
That requirement is reversed for the current clients. The change must not make
all schedules and plans public: each visitor still needs a private workspace.

## Decision

1. **No account screen or account gate.** React has no sign-in, sign-up,
   profile, or account page. Old account URLs redirect to `/app`. Flutter opens
   `WorkspacePage` directly and has only New plan and History tabs. No Clerk
   dependency or mobile sign-in flow is required.
2. **Browser guests get a private session owner.** When a browser has no
   existing account session, the project middleware creates a random UUID in
   the Laravel session. Uploads, history, and exports use that owner. The
   session cookie and existing same-origin CSRF protection remain in place;
   `GET /api/csrf` prepares the cookie before the first unsafe browser request
   without performing a login.
3. **Installed guests get an opaque capability.** Flutter generates 32 random
   bytes, stores a `guest_…` token in `SharedPreferences`, and sends it as a
   Bearer token. PHP derives a stable private owner UUID from the token and
   `APP_KEY`; it does not create a user row or expose a global workspace.
4. **Ownership remains backend-enforced.** The existing `SchedulesApi` owner
   checks apply to guest and account owners alike. Another browser/device cannot
   enumerate or open the first visitor's schedules or plans. Cross-origin
   browser access remains refused.
5. **Earlier identity code is not a prerequisite.** The historical account,
   Passport, and Clerk code/schema remains available for explicit compatibility
   or rollback; the new React and Flutter clients do not require it. No email
   auto-linking, optional 2FA, React Admin, Redis, resident worker, daemon, or
   new listening service is introduced.

## Consequences

**Positive:** A visitor can open the website or installed app and upload a
schedule without providing an email, password, or profile. Static React builds,
existing `/api` routes, on-demand PHP→Python execution, and binary UUID ownership
checks remain intact.

**Accepted costs:** An anonymous workspace is tied to its browser session or
installed app's local token. Clearing that session/app data starts a new
workspace; there is no account recovery or automatic migration of old account
profiles. The guest token is a capability and must still be sent only over
HTTPS. This is private per-visitor storage, not a shared public catalogue.

**Verification boundary:** Sandbox PHP and frontend tests can prove routing,
owner isolation, token handling, and static build behavior. Native MariaDB,
real-browser, Flutter/Android device, and hosted validation remain separate and
are not claimed by this ADR.

## Evidence

- `app/Auth/GuestToken.php` and `app/Http/Middleware/AuthenticateProjectRequest.php`
  implement the two guest identity paths.
- `tests/php/Feature/GuestWorkspaceTest.php` covers immediate browser access,
  route-level guest upload/history, CSV/PDF/XLSX export and cross-workspace
  refusal, mobile token reuse/isolation, malformed tokens, and retired account
  URLs. The HTTP upload test uses the recorded reader through the factory's
  optional reader seam; production retains the real Python runner.
- `mobile/lib/guest_token.dart` and `mobile/lib/app.dart` implement the direct
  installed-app entry and persisted guest capability; the token store shares
  first-use creation across concurrent history requests.
- `docs/API.md` and `mobile/README.md` describe the resulting client contract.
