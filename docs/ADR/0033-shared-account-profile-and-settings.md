# ADR-0033: Shared Clerk profile and settings surfaces

> **Superseded for current React and Flutter clients by [ADR-0040](0040-anonymous-private-workspaces.md):** the user removed the account requirement. This ADR is retained only as historical Clerk/profile design and does not describe the current no-account implementation.

- **Status:** accepted
- **Date:** 2026-12-28
- **Deciders:** user request, recorded for implementation
- **Affects:** `resources/pages/Auth.tsx`, `mobile/lib/screens/workspace_page.dart`, `docs/API.md`, `mobile/README.md`

## Context

The user wants a professional profile and settings experience on both the web
and Flutter apps after they connect the shared Clerk application. The web app
already had Clerk's `UserProfile`; the Flutter Account tab only had a
`ClerkUserButton` without explaining how to reach profile editing.

The pinned `clerk_flutter` 0.0.18-beta SDK exports `ClerkUserButton`, whose
Profile action opens its profile editor. It does not export the full
`ClerkUserProfile` widget publicly. There is no local profile database or
profile-management API in RebarCut.

## Decision

We will keep Clerk as the source of truth for profile and account security.
The web `/account` page will combine a compact account summary with Clerk's
`UserProfile`. The Flutter Account tab will show the same kind of account
summary and expose the public `ClerkUserButton` Profile action, plus the
existing API connection and sign-out controls.

We will not import the Flutter SDK's internal profile widget, create a second
profile store, or change JWT verification, internal UUID ownership, or the
online-only calculation scope. Profile edits remain Clerk operations; they do
not rewrite RebarCut ownership records.

## Consequences

**Positive:** users get a clear, consistent place to manage their name, photo,
email addresses and connected accounts on both platforms without duplicating
identity logic.

**Negative / accepted costs:** the Flutter SDK is a community beta. Its full
profile and security feature set can differ from the web `UserProfile`, and
password/security coverage depends on the Clerk instance and SDK capabilities.
Live browser and Android verification is still required. The mobile UI names
the public Profile action instead of pretending that every web security control
is available natively.

**Neutral:** no offline solver, local account database, automatic email linking,
or change to permanent internal-UUID ownership is introduced.

## Alternatives considered

| Alternative | Why rejected |
|---|---|
| Custom local profile forms and PHP endpoints | Duplicates Clerk identity and creates unnecessary authorization and password-storage risk. |
| Import `clerk_flutter` internal profile files | Relies on a non-public SDK path that can break when the beta package changes. |
| Create a separate mobile Clerk application | Breaks the requirement for one shared identity and authorization domain. |

## Evidence

- Web implementation: `resources/pages/Auth.tsx` and `resources/lib/account.ts`.
- Mobile implementation: `mobile/lib/screens/workspace_page.dart` and
  `mobile/lib/account_display.dart`.
- Pinned SDK public entry point: `ClerkUserButton` in
  `clerk_flutter` 0.0.18-beta; its Profile action opens the internal editor.
- Web typecheck, production build and frontend tests were executed in the
  sandbox. The three changed Dart files passed a temporary tree-sitter syntax
  parse. Flutter analysis/tests and live profile editing were not executed.
