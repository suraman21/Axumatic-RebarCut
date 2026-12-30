# ADR-0032: Online Flutter client before offline solving

- **Status:** accepted
- **Date:** 2026-12-28
- **Deciders:** user request, recorded for implementation
- **Affects:** `mobile/`, `docs/SYSTEM-DESIGN.md`, `docs/API.md`

## Context

The user asked for a Flutter mobile version and asked whether calculation could
work offline on low-end phones. The follow-up clarified that the first version
should be **online-only, like the current application**. The repository has no
Flutter project or Flutter/Dart SDK in the development sandbox, while the
existing solver depends on OR-Tools and has a separate heuristic fallback.

The MVP design explicitly excludes mobile apps and user-side computation. This
record makes the requested exception visible instead of silently changing that
scope.

## Decision

We will add a separate Android-first Flutter client in `mobile/` for this
phase. It will use the existing PHP API over HTTPS for upload, preview,
optimisation and plan history. It will share the web application's Clerk
application and send a Clerk Bearer session token; it will not contain a Clerk
secret key.

The PHP/Python engine remains the only calculation path. This slice will not
include an on-device Dart solver, an offline result cache, or a claim that
heuristic results are proven optimal. Offline calculation and low-end-device
performance require a later decision, measurements and an optimality design.
The existing authentication, ownership, migrations and solver code are not
changed by this client.

## Consequences

**Positive:** the user gets a native mobile calculation workflow without
forking the solver or weakening the server's verification and per-user
authorization boundaries.

**Negative / accepted costs:** the first app requires a network connection and
a reachable HTTPS API. The pinned Clerk Flutter SDK is beta, and Flutter,
Android, live Clerk and low-end-device checks remain unverified until run with
the required SDK and credentials.

**Neutral:** the original MVP server constraints remain intact. The mobile
client is an additional presentation/API client, not a second computation
container. CSV/XLSX/PDF sharing and offline synchronization are later work.

## Alternatives considered

| Alternative | Why not in this slice |
|---|---|
| Offline PWA or cached-only plans | The user's follow-up selected online-only first; cached viewing was not the requested first slice. |
| Pure-Dart heuristic solver on the phone | No low-end performance evidence or equivalent optimality certificate yet; it would also fork the existing engine. |
| Wrap `phone-tester/` | That preview is server-backed and is not a Flutter/offline application. |
| Port OR-Tools directly to mobile | The native dependency and memory/runtime constraints are not established; this is deferred, not assumed feasible. |

## Evidence

- User direction: Flutter mobile first, then online-only as the current app.
- `mobile/lib/api/` uses the existing PHP JSON/multipart contracts and fresh
  Clerk session tokens.
- `mobile/test/` contains contract regressions, but Flutter/Dart analysis and
  tests have **not** been executed in the sandbox because no SDK is installed.
- No offline calculation, real-device performance or live Clerk integration is
  claimed as verified.
