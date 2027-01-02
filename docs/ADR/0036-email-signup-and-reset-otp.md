# ADR-0036: Email sign-up and password-reset OTP

> **Deployment note:** [ADR-0038](0038-pc-independent-hosted-targets.md)
> supersedes the local-PC-first implementation sequence below. Verify mail and
> OTP only if the legacy recovery path is retained; no PC is required.
>
> **Current-client note:** [ADR-0040](0040-anonymous-private-workspaces.md)
> supersedes account-required sign-up/reset flows for React and Flutter. Current
> guests do not use email OTP; legacy compatibility code remains for rollback.

**Status:** historical account policy; current client flows superseded by ADR-0040
**Date:** 2026-12-28  
**Deciders:** user request, recorded for implementation  
**Affects:** Fortify email registration and password recovery

## Context

ADR-0035 approved email/password and Google social login, verified-email account migration, and email/OTP recovery, but left the exact OTP flow open.

## Decision

OTP will be used for **email sign-up verification and password reset**. Email/password remains the login method; OTP is not being added as a second login factor. Google social login remains the other approved authentication method.

Existing users without an email address must set and verify an email before migrating to Fortify. Account linking remains explicit and will never be based solely on a matching email address.

## Consequences

**Positive:** Registration and password recovery have a defined verification flow, while login behavior remains limited to the two approved methods.

**Negative / accepted costs:** Fortify and mail delivery must be configured and tested for both sign-up verification and password reset. Existing no-email accounts still require migration or reauthentication.

**Neutral:** This decision does not change the Laravel 13, React session, Flutter Passport PKCE, Passport guard, database-compatibility, or manual token-maintenance decisions.

## Alternatives considered

| Alternative | Why rejected |
|---|---|
| OTP as an additional login factor | The user specified OTP for email sign-up and password reset, not login. |
| Password recovery without OTP | The user explicitly approved OTP for password reset. |
| Automatic account linking by email | Explicit identity linking remains required. |

## Evidence

- User confirmation on 2026-12-28: “otp will be used for email sign up, and password reset”.
- Account-method decisions in ADR-0035.

## Implementation follow-up

Implement and test email sign-up verification and password-reset OTP in the Fortify task. Verify actual mail delivery and OTP expiry on the local PC first; validate the selected VPS/shared-hosting environment only after that end-to-end test and an explicit deployment decision.

## Deployment-direction addendum — 2026-12-28

[ADR-0038](0038-pc-independent-hosted-targets.md) supersedes the local-PC-first
sequence above. A local PC is not a prerequisite. Mail delivery and OTP expiry
must be verified in an available PHP/mail environment and then on the selected
shared-hosting or VPS target; no hosted result is assumed.
