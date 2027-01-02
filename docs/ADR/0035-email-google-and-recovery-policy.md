# ADR-0035: Email, Google, and recovery account policy

> **Current-client note:** [ADR-0040](0040-anonymous-private-workspaces.md) supersedes the account-required React/Flutter flows. This record remains historical compatibility context; no email/Google account is required for current guests.

**Status:** historical account policy; OTP detail resolved by ADR-0036; current client flows superseded by ADR-0040
**Date:** 2026-12-28  
**Deciders:** user request, recorded for implementation  
**Affects:** Fortify registration, login, Google social login, account recovery, and the existing-user migration

## Context

ADR-0034 left the login identifier and recovery policy for users without an email address open. The user subsequently specified the V1 authentication methods and recovery direction without requesting a username or UUID login.

## Decision

V1 supports exactly two authentication methods:

1. **Email and password**, with registration through a sign-up form collecting basic profile and login information.
2. **Google social login**, as a consumer social-login method rather than enterprise SSO or SAML.

Email is required for Fortify accounts. Existing users whose `users.email` is null must set and verify an email address before migrating to Fortify; no username or internal-UUID login method is introduced. The existing nullable-email schema and internal UUIDs remain unchanged.

Account recovery uses a verified email address and OTP. Password and Google identities must be linked explicitly; matching email addresses alone will never automatically link accounts.

ADR-0036 confirms that OTP is used for email sign-up verification and password reset. Email/password remains the login method; OTP is not an additional login factor and does not replace the email/password credential.

## Consequences

**Positive:** The supported methods are limited and explicit, existing users have a verified-email path into Fortify, and account recovery has a defined email/OTP direction.

**Negative / accepted costs:** Existing no-email accounts require a migration or reauthentication step. Google and password sign-in require separate integration and explicit identity-linking tests. The OTP flow is confirmed by ADR-0036 and still requires implementation and delivery tests.

**Neutral:** This is not enterprise SSO, and it does not change the Laravel 13, Fortify session, Passport PKCE, React, Flutter, MariaDB, or shared-hosting decisions in ADR-0034.

## Alternatives considered

| Alternative | Why rejected |
|---|---|
| Dedicated username or UUID login | The user specified email/password and Google social login instead. |
| Automatic linking by matching email | Explicit linking is required to avoid account takeover. |
| Enterprise SSO or SAML | Not required for V1; Google is the approved consumer social-login method. |

## Evidence

- User response selecting the verified-email recovery direction and specifying email/password plus Google social login on 2026-12-28.
- Existing nullable-email schema: `database/migrations/0004_authentication.sql`.

## OTP-flow resolution

ADR-0036 resolves the remaining detail: OTP is used for email sign-up verification and password reset, not as a second login factor. Fortify implementation must use that approved flow rather than adding OTP to ordinary login.
