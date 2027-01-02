# Axumatic RebarCut — online Flutter client

This is a separate **Android-first Flutter client** for the existing PHP API.
It is not a port of the Python solver and not the `phone-tester/` web preview.

## Scope of this slice

The user asked for an online-first mobile version before offline calculation.
This slice provides:

- Clerk sign-in/sign-up through the shared Clerk application;
- workbook upload and automatic server-side preview;
- advanced column mapping through the existing preview endpoint;
- stock, kerf, trim and reusable-offcut parameters;
- server-side optimisation and validated plan history/detail;
- explicit sign-out and per-user API error reporting;
- a profile/settings Account tab with a Clerk-backed identity summary and the
  SDK's public **Profile** action for name, photo, email and connected-account
  editing.

**Offline calculation, offline plan caches and an on-device Dart solver are not
included.** The phone does not calculate a cutting plan in this slice. The PHP
API and Python/OR-Tools engine remain the only calculation path. CSV/XLSX/PDF
download and sharing are also left for a later mobile slice; the web workspace
retains those exports.

The plan screen renders at most 20 bars per group initially and offers **Show
more bars** to bound widget creation on smaller phones. This is a UI measure,
not a benchmark or a claim that every low-end device has been tested. File
selection currently uses `withData: true`, so the selected file (maximum 10 MB)
is held in memory for the upload.

## Prerequisites

- Flutter **3.27.4 or newer** and Dart **3.6.2 or newer** (the pinned Clerk
  Flutter SDK requires these versions);
- Android SDK 36, Java 17, and an Android device/emulator;
- the PHP API deployed at an **HTTPS** URL, with migrations `0001`–`0004`
  applied and its Clerk issuer/JWKS configuration working;
- the same Clerk application used by the web app. Use only its **publishable**
  key. If web and mobile use a custom session-token template, use the same
  template name and configure `CLERK_AUDIENCE` on PHP when required.

`clerk_flutter` is pinned to `0.0.18-beta`; it is a community-maintained beta
SDK. The full `ClerkUserProfile` widget is internal to that package, so the
Account tab deliberately uses the public `ClerkUserButton` Profile action
instead of importing SDK internals. Native password/security coverage can
differ from the web `UserProfile` and depends on the Clerk instance. Live Clerk
sign-in, profile editing, OAuth/deep-link behavior, token refresh, MariaDB
identity writes and device memory use still need verification on the user's
Android setup. No Clerk secret key is used or included.

## Run

From this directory:

```bash
flutter pub get
flutter analyze
flutter test
```

For device testing without a keystore, use the default debug run with
build-time public configuration. Do not add `--release`: release-mode runs
intentionally require a signed release configuration.

```bash
flutter run \
  --dart-define=API_BASE_URL=https://plans.example.com \
  --dart-define=CLERK_PUBLISHABLE_KEY=pk_test_your_public_key \
  --dart-define=CLERK_TOKEN_TEMPLATE=your_optional_template
```

Omit `CLERK_TOKEN_TEMPLATE` for Clerk's default session token. `API_BASE_URL`
may be the server origin or an origin ending in `/api`; the client adds `/api`
when needed. Use HTTPS so Bearer tokens are not sent in clear text. Do not put
real keys in a committed `--dart-define-from-file` file.

The Android shell is in `android/`. `android/local.properties`,
`android/key.properties`, signing keys, Google service files and other local
credentials are ignored. For a release APK/AAB, copy
`android/key.properties.example` to `android/key.properties`, replace its
placeholders with your own keystore details, and keep that file and the
keystore outside Git. Release tasks stop with instructions when signing is not
configured; they never fall back to the debug key. For release-mode device
testing, configure signing first; never distribute a debug-signed release
artifact. Example:

```bash
cp android/key.properties.example android/key.properties
# Edit key.properties locally, then:
flutter build apk --release
flutter build appbundle --release
```

## API and identity contract

`lib/api/api_client.dart` calls the existing routes:

- `POST /api/uploads` (multipart `file`);
- `POST /api/uploads/{id}/preview`;
- `POST /api/optimisations`;
- `GET /api/uploads` and `GET /api/optimisations`;
- `GET /api/optimisations/{id}`.

Every protected call obtains a fresh token with Clerk's `sessionToken()` and
sends `Authorization: Bearer …`. PHP remains responsible for RS256/JWKS
verification, internal-UUID ownership, result validation and optimality
labels. The mobile UI displays `PROVEN_OPTIMAL`, `BEST_FOUND` or `FEASIBLE`
without upgrading a heuristic result to an optimality claim.

## Tests and verification status

`test/` covers request construction, automatic versus explicit sheet import,
JSON model parsing, token-provider use, API error envelopes, malformed
responses and fail-closed missing sessions. These tests are **written but not
executed in this sandbox**: no Flutter or Dart SDK is installed/on `PATH`.
Run `flutter analyze` and `flutter test` with the prerequisites above, then test
one real upload → preview → optimisation → history flow on an Android device.

No Flutter analyze, Flutter test, Android build, live Clerk flow, real-device
performance or offline behavior has been verified here.
