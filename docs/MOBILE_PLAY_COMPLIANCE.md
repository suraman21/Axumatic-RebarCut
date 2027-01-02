# Flutter Android client — implementation and Play readiness

**Research date:** 2026-12-28 (UTC)  
**Status:** initial Flutter Android source, shared device authentication, and browser pairing are present in the working tree; local PHP-WASM and frontend checks pass. Flutter compilation, Android tests, a signed AAB, public HTTPS deployment, and Play approval remain unverified.  
**Implementation gate:** the source implementation exists, but it is not a release candidate. The decisions and deployment gates in sections 6–8 must be closed before submission.

This is a policy-readiness plan, not legal advice or a guarantee of Google Play approval. Recheck the linked official guidance at submission, especially upcoming 2027 requirements.

## 1. Current findings

### Google Play submission requirements

- A new phone app and its updates must target **Android 16 (API 36) or higher** now that the 2026-08-31 deadline has passed. The minimum SDK can remain lower; the app still needs testing on supported older versions. [Target API requirements](https://support.google.com/googleplay/android-developer/answer/11926878?hl=en)
- Use a current stable Flutter SDK and a signed **Android App Bundle (`.aab`)**. Flutter's current toolchain supports the required Android API range, but its Android build tools must also be current. The generated release must not be debuggable. [Flutter Android release guide](https://docs.flutter.dev/deployment/android)
- Apps containing native code must support 64-bit-only architectures and 16 KB memory page sizes. A normal current Flutter release AAB normally includes `arm64-v8a`; verify the actual bundle rather than assuming compliance. [Play technical quality requirements](https://support.google.com/googleplay/android-developer/answer/17492799?hl=en)
- Release signing needs a protected upload key, kept outside source control, with Play App Signing enabled. A package name is permanent and a later version needs a larger version code and the same upload-key identity. [Play App Signing](https://support.google.com/googleplay/android-developer/answer/9842756?hl=en) · [Create and set up an app](https://support.google.com/googleplay/android-developer/answer/9859152?hl=en)
- The store listing needs accurate functionality/metadata, an app icon, a feature graphic, contact email, and at least two screenshots across supported device types. Phone screenshots must show the real app. [Store setup](https://support.google.com/googleplay/android-developer/answer/9859152?hl=en) · [Preview assets](https://support.google.com/googleplay/android-developer/answer/9866151?hl=en)
- A content-rating questionnaire and target-audience declaration are mandatory. Apps without a rating may be removed. Child-directed or mixed-audience designs can trigger additional Families Policy obligations, so the audience must be chosen deliberately rather than inferred. [Content ratings](https://support.google.com/googleplay/android-developer/answer/9898843?hl=en) · [Target audience](https://support.google.com/googleplay/android-developer/answer/9867159?hl=en)
- Play review must be able to reach every advertised feature. If sign-in or paid/restricted content blocks review, provide reusable, valid, location-independent test credentials or equivalent access instructions; do not put production-user credentials in the app or repository. [Reviewer access](https://support.google.com/googleplay/android-developer/answer/15748846?hl=en)
- Apps must be stable, functional, and provide meaningful mobile functionality. A blank screen, dead controls, a crash loop, or merely wrapping the website is a rejection risk. [Functionality policy](https://support.google.com/googleplay/android-developer/answer/9898783?hl=en)

### Privacy, data, permissions, and accounts

- Every app needs a privacy policy in Play Console **and** a link or text inside the app, even if it collects no data. The policy must be on an active, public, worldwide, login-free HTTPS webpage; it must not be only a PDF. It must identify the app/developer, contact method, data accessed/collected/shared and recipients, security practices, and retention/deletion practices. [Prepare app for review](https://support.google.com/googleplay/android-developer/answer/9859455?hl=en) · [User Data policy](https://support.google.com/googleplay/android-developer/answer/10144311?hl=en)
- The Play Console **Data safety form is mandatory even with no collection**. It must accurately describe first-party and SDK data flows, purposes, sharing, encryption in transit, and deletion. Do not declare “no data” while uploads, account details, diagnostics, or analytics leave the device. [Data safety](https://support.google.com/googleplay/android-developer/answer/10787469?hl=en) · [SDK requirements](https://support.google.com/googleplay/android-developer/answer/13323374?hl=en)
- If the app offers account creation, users need both an **in-app account-deletion path and an external web deletion resource**. Associated data must actually be deleted, not merely frozen. Legitimate retention exceptions must be disclosed. The web link is also required in the Play Console Data deletion declaration. [Account deletion](https://support.google.com/googleplay/android-developer/answer/13327111?hl=en)
- Sensitive-data handling requires modern transport security and, where applicable, prominent in-app disclosure plus distinct affirmative consent before collection/access. The disclosure cannot be buried only in a settings menu or a terms page. [User Data policy](https://support.google.com/googleplay/android-developer/answer/10144311?hl=en) · [Disclosure guidance](https://support.google.com/googleplay/android-developer/answer/11150561?hl=en)
- Minimize permissions and prefer system pickers. In particular, do not request broad storage, all-files access, location, contacts, SMS/call-log, package visibility, microphone, or camera access without a demonstrated feature need and the applicable declaration/approval. [Permissions policy](https://support.google.com/googleplay/android-developer/answer/16558241?hl=en) · [Permission declarations](https://support.google.com/googleplay/android-developer/answer/9214102?hl=en)
- Android's document picker/Storage Access Framework can import and export user-selected documents without broad storage permissions. [Android file access](https://developer.android.com/training/data-storage/shared/documents-files) · [Minimize permissions](https://developer.android.com/privacy-and-security/minimize-permission-requests)
- Declare ads accurately, including ads delivered by SDKs or house ads. The simplest privacy-preserving initial design is no advertising, analytics, push notifications, or third-party crash reporting; any later addition requires a fresh data-flow and declaration review. [Ads declaration](https://support.google.com/googleplay/android-developer/answer/9859455?hl=en) · [Ads policy](https://support.google.com/googleplay/android-developer/answer/9857753?hl=en)

### Upcoming requirements to design for now

- **2027-02-15:** Google Play memory-use thresholds take effect. Apps with more than 10 MB of DEX code must also meet the published optimization/shrinking/obfuscation coverage requirement. Keep Flutter/R8 release optimization, profile memory, and inspect the AAB in Play Console. [December 2026 Product Requirements announcement](https://support.google.com/googleplay/android-developer/answer/19029379?hl=en) · [Memory/DEX details](https://support.google.com/googleplay/android-developer/answer/18852573?hl=en)
- **April 2027:** in-scope mobile/tablet apps with optional or mandatory user sign-in must support Zero-Tap Sign-In restoration across device transfer or cloud restore. This applies to Flutter apps. Design token/session handling with Android Restore Credentials in mind; do not treat a password stored in app preferences as a restore mechanism. [Zero-Tap Sign-In requirements](https://support.google.com/googleplay/android-developer/answer/17492799?hl=en)
- New personal Play Console developer accounts created after 2023-11-13 must complete a closed test with at least **12 opted-in testers for 14 continuous days** before applying for production access. This is a timeline issue, not something to discover at release. [Personal-account testing](https://support.google.com/googleplay/android-developer/answer/14151465?hl=en)
- Developer identity, contact details, payments profile, and package registration must be verified before submission. Organization accounts can require organization documents and a D-U-N-S number. [Developer account requirements](https://support.google.com/googleplay/android-developer/answer/13628312?hl=en) · [Package registration](https://support.google.com/googleplay/android-developer/answer/16984799?hl=en)

## 2. Existing API security audit

The saved-project API is now a shared, device-authenticated workspace rather than a credential-free public API. The implementation includes:

- `app/Storage/DeviceTokenStore.php`: operator-issued, single-use pairing codes and random bearer tokens. Only SHA-256 hashes of pairing codes and tokens are persisted; tokens have expiry and revocation records. File mutations use a lock and temporary-file/rename sequence.
- `app/Http/DeviceAuth.php` and `config/app.php`: a credential is required by default. Only explicit `local` and `testing` application environments permit credential-free compatibility when `DEVICE_AUTH_REQUIRED` is blank; unknown values fail closed, and supplied invalid credentials are always rejected. `DEVICE_AUTH_REQUIRED` can explicitly override the `APP_ENV` default.
- `public/index.php`: Android uses `Authorization: Bearer …`; browsers pair through `/api/device/pair` and receive an HttpOnly, SameSite=Strict `axm_device` cookie. The front controller converts that cookie to the shared authenticator's Bearer input. Pairing, revocation, status, upload, plan, edit, and export routes are wired to the device boundary.
- `app/Http/Request.php`: JSON writes and `sameOrigin()` remain request-validation helpers, not a substitute for authentication or authorization. Missing `Origin` is allowed for CLI/test clients.
- `app/Http/SchedulesApi.php` and `app/Storage/FileStore.php`: upload/plan records remain in the same shared file store. There is deliberately no per-user owner ID or account boundary; every enrolled device can access the shared workspace. An unguessable ID is not an ownership control.
- There is still no verified public production HTTPS endpoint. A valid publicly trusted HTTPS deployment must be supplied; the Android client must not disable certificate verification or embed a backend secret/API key.

**Consequence:** device authentication is the access boundary for this shared-operator model, not per-user authorization. It must not be described as multi-user ownership security. Production cookie/header handling, revocation, rate limiting, TLS, storage permissions, and browser/mobile flows still need a real deployment security review. Local compatibility mode must never be confused with production protection.

**Deployment model:** Flutter is a second client of the same system, not a separate backend. Web and mobile share the same saved-project workspace, and the user explicitly does **not** want signup, login, or per-user accounts. The implemented operator-issued device-token flow avoids accounts, but its acceptability for a publicly reachable deployment remains a decision in section 8.

## 3. Implemented Flutter/API architecture

The working tree contains the following implementation, subject to the verification limits in section 6:

1. Build a **native Flutter Android UI**, not a WebView wrapper around the existing SPA.
2. Put HTTP, authentication, serialization, and error mapping behind small typed API/repository interfaces. Keep screens independent of transport details so the existing PHP contract can evolve without rewriting the UI.
3. Use environment-specific HTTPS base URLs supplied at build time. Never hard-code credentials, signing keys, refresh tokens, or private API keys in Dart, native assets, logs, or source control.
4. Use maintained Android/Flutter networking and secure-storage mechanisms. Keep tokens out of plaintext preferences/logs; use short-lived access credentials and server-side revocation/expiry. If OAuth/OIDC is added, use the external system browser, authorization code flow, PKCE, exact redirect matching, and refresh-token rotation as required by [RFC 9700](https://datatracker.ietf.org/doc/html/rfc9700) and [RFC 8252](https://datatracker.ietf.org/doc/html/rfc8252).
5. Enforce HTTPS in release configuration (`cleartextTrafficPermitted="false"`), retain normal certificate/hostname validation, and never use a trust-all callback. Certificate pinning is optional hardening only with a backup-pin and rotation plan; it is not a substitute for server authorization. [Android network security](https://developer.android.com/privacy-and-security/security-config) · [Android security checklist](https://developer.android.com/training/articles/security-tips.html)
6. Import a schedule through Android's document picker, read the selected bytes into bounded memory, and upload them with the existing server-side type/size validation. Export PDF/XLSX through the system document-creation flow. Do not request broad storage access.
7. Keep the current shared-workspace boundary explicit: device authentication protects the API, but there is no per-user ownership check because accounts are not part of this model. If multi-user ownership is introduced later, enforce it server-side on every resource and derived job/result/export; client-side read-only flags are only UX and must not be the security boundary.
8. Preserve the existing saved-project behavior in the mobile feature set: comparisons stay temporary; missing-source projects remain readable but view-only, including direct edit routes and deleted-source upload records; CSV export remains absent.

## 4. Privacy/data inventory to finalize after dependencies and network tests

The selected no-signup model does not mean “no data collection.” Subject to the final implementation:

| Data | Expected flow | Required disclosure |
|---|---|---|
| Files and docs | User-selected schedule/workbook sent to the shared API for import/calculation | Purpose, server recipient, encryption in transit, retention/deletion |
| Device ID, pairing code, and bearer token | Generated/issued for the shared workspace; the raw bearer token is kept in Android secure storage and sent only in the Authorization header. The server persists token hashes, expiry, and revocation state. | Disclose the device identifier, token purpose, server recipient, retention, revocation, and deletion; do not hide them in SDK behavior |
| Email address / user ID | Only if accounts are introduced later | Collect for authentication; identify server recipient; retention/deletion |
| App interactions | Only if analytics or diagnostics are later added | Avoid initially; otherwise disclose accurately |
| Crash logs / diagnostics | Only if a crash SDK or diagnostic reporting is later added | Avoid initially; otherwise include SDK and recipients |
| Network/device metadata | Server logs may record IP, user agent, timestamps, or errors | Audit and disclose actual retained/logged data; do not claim “no data” by omission |

The Data safety form must be completed from the final dependency list and a network/data-flow audit, including every SDK and any WebView. HTTPS can support the “encrypted in transit” declaration only when it covers all transmitted user data, including SDK traffic.

## 5. Required public assets and workflows

The app contains an in-app privacy summary, but that is not a published policy. No public privacy URL, reviewer-access setup, store assets, or signed release AAB has been created. Before Play submission, provide:

- Public HTTPS privacy-policy webpage, linked in the store listing and inside the app.
- Public HTTPS account-deletion request webpage and an in-app deletion flow when accounts are offered.
- Actual deletion of the account's associated uploads, plans, jobs/results, tokens, and other in-scope data, with any retention exceptions clearly disclosed.
- Accurate Data safety, ads, app-access, target-audience/content-rating, and any applicable permission declarations.
- Reusable reviewer access to all advertised functionality, without production-user credentials.
- Store icon, feature graphic, real screenshots, accurate description, support email, and signed release AAB.

Public privacy/deletion URLs are a **Play submission gate**. They do not need to prevent local development, but they cannot be placeholders in a release candidate.

## 6. Verification plan

### Checks completed in this workspace

- PHP-WASM 8.5.14: **292 tests / 2,338 assertions / 0 failures**, including fail-closed authentication defaults for unknown application environments. The suite still reports the existing storage-writability warning in `ApiRequestTest.php`; this is not a native-PHP or deployed-server check.
- `tests/e2e/device_credentials.php`: **8 front-controller checks passed**, covering production denial, cookie authentication, bearer precedence, invalid credentials, status, and revocation using isolated storage.
- `npm run typecheck` passed; `npm run test:frontend` passed **24/24** tests, including the orphaned-plan/copy source guard.
- A temporary tree-sitter Dart grammar parser reported **15 files / 0 files with syntax errors**. This is a grammar check, not Dart analysis or Flutter compilation.

### Not yet verified

No verified Flutter SDK, Flutter analyzer, Java/Gradle/Android SDK/ADB toolchain, `flutter pub get`, `flutter analyze`, `flutter test`, or Android AAB build is available. The Dart VM bundled with temporary Sass tooling is not a Flutter SDK and must not be cited as one. Native PHP, real network HTTP, and real browser verification also remain pending.

Before a release candidate, close these gates:

- Run dependency resolution, Dart analysis, and Flutter unit/widget/integration tests with a verified current Flutter SDK.
- Build a release AAB with target API 36+, 64-bit native support, non-debuggable release signing, and no cleartext traffic; inspect the actual bundle.
- Test on physical/emulator Android versions, including rotation, process death, offline/error states, document import, and PDF/XLSX export.
- Test against a real HTTPS deployment: operator pairing, browser cookie pairing, token expiry/revocation, upload, optimisation, saved plans, missing-source view-only behavior, exports, disconnect, and deletion/retention behavior.
- Review shared-workspace access and revocation explicitly. If ownership is added later, test that one user cannot read or mutate another user's IDs or derived resources.
- Complete static/dynamic security review for secrets, logs, backups, token storage, TLS validation, and dependency SDK data flows.
- Publish and verify the privacy page and reviewer-access workflow, then complete Play Console pre-launch/bundleExplorer checks. Recheck all policy deadlines immediately before submission.

## 7. Rejection-risk register

| Risk | Current severity | Mitigation / gate |
|---|---|---|
| Shared workspace has device authentication but no per-user ownership | **High for a public/multi-user deployment** | Confirm the shared-operator model and complete production security review; add server-side ownership if the model changes |
| No verified public HTTPS API/privacy/deletion hosting | **Play submission blocker** | Supply and verify hosting and public policy pages before submission |
| Flutter/Android compilation and release bundle are unverified | **Release blocker** | Run a verified SDK toolchain, tests, and a signed AAB inspection |
| Broad storage or other sensitive permissions | High | Use document picker/SAF; remove unneeded permissions and merged SDK permissions |
| Incorrect “no data collected” Data safety declaration | High | Inventory actual API/SDK/logging flows; disclose accurately |
| Accounts without in-app plus web deletion | High if accounts are offered | Implement both and verify associated-data deletion |
| WebView-only or nonfunctional app | Medium | Native Flutter workflows, real tests, no dead advertised controls |
| Wrong audience/content rating or missing reviewer access | Medium | Confirm audience; complete declarations; provide test access |
| Old Flutter/Android target or unsigned AAB | Medium | Current stable Flutter, API 36+, signed release bundle, ABI/page-size checks |
| Upcoming memory/DEX/restore-credentials rules | Medium | Profile and design for 2027 now; recheck official guidance before enforcement |

## 8. Decisions required before production

### Recorded choices

- [x] **Scope:** full saved-project workspace. Comparisons remain temporary; missing-source projects remain readable but view-only, including direct edit URLs and deleted-source upload records; CSV export remains removed.
- [x] **Client model:** Flutter is another frontend for the same PHP system, alongside the web interface—not a separate system. Users should not need a browser.
- [x] **Accounts:** no signup or login; use the current shared-system model rather than introducing per-user accounts.
- [x] **Device access:** Android document picker and system save flow; no broad storage permission is requested by the Android shell.
- [x] **Hosting intent:** use the same hosting server as the existing web system rather than creating a separate mobile backend.

### Still requiring confirmation

- [ ] **No-login API security:** may the app use the implemented transparent, operator-issued per-device token for the shared workspace, with no signup or login screen? The code is present, but production acceptability is not confirmed. If it is not acceptable, do not expose the shared API publicly; a different authentication/authorization design is required.
- [ ] **Audience declaration:** the user says adults/engineers are expected but children may also use the app and wants no restrictions. Confirm whether it is designed for adults/professionals despite possible child use, or genuinely for everyone including children. The latter invokes Families Policy requirements; “nothing can be restricted” is not a Play declaration.
- [ ] **Actual production endpoints:** verify the public HTTPS API base URL and hosting/TLS state. `docs/STATUS.md` currently says local development on Windows with no hosting acquired, so the existing-server statement is not yet a verified production URL.
- [ ] **Legal pages:** a public privacy-policy page is required even without accounts. Account deletion is conditional on offering account creation; with the selected no-account model it is not triggered, but data deletion/Data safety disclosures still must be accurate.
- [ ] **Third-party services:** confirm whether any ads, analytics, push notifications, crash reporting, or other SDKs are wanted; the proposed initial default is none.

The implementation is present for local review, but the remaining items are still open. No verified Flutter build, public deployment, signed release, Play submission, or Play approval is claimed.
