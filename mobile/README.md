# Axumatic RebarCut — online Flutter client

This is a separate **Android-first Flutter client** for the existing PHP API.
It is not a port of the Python solver and not the `phone-tester/` web preview.

## No account required

Opening the installed app goes directly to the workspace. There are no sign-in,
sign-up, profile, or sign-out screens and no Clerk dependency.

On first use the app creates a random `guest_…` capability and stores it in
`SharedPreferences` so the same private history is available after a restart.
The capability is sent as an opaque Bearer token. PHP derives the private
workspace owner from that token and the server application key; it does not
create a user account or make schedules/plans public to other visitors.

The app provides:

- workbook upload (`.xlsx`, `.xlsm` or `.csv`) and automatic server-side preview;
- advanced column mapping through the existing preview endpoint;
- stock, kerf, trim and reusable-offcut parameters;
- server-side optimisation and validated plan history/detail;
- a private anonymous workspace with no account setup.

**Offline calculation, offline plan caches and an on-device Dart solver are not
included.** The PHP API and Python/OR-Tools engine remain the only calculation
path. CSV/XLSX/PDF download and sharing are left for a later mobile slice; the
web workspace retains those exports.

The plan screen renders at most 20 bars per group initially and offers **Show
more bars** to bound widget creation on smaller phones. File selection currently
uses `withData: true`, so the selected file (maximum 10 MB) is held in memory for
the upload.

## Prerequisites

- Flutter **3.27.4 or newer** and Dart **3.6.2 or newer**;
- Android SDK 36, Java 17, and an Android device/emulator;
- the PHP API deployed at an **HTTPS** URL with the current guest-workspace
  middleware available. No Clerk application or Clerk keys are needed.

## Run

From this directory:

```bash
flutter pub get
flutter analyze
flutter test
```

For device testing without a keystore, use the default debug run with the
build-time API configuration. Do not add `--release`: release-mode runs
intentionally require a signed release configuration.

```bash
flutter run \
  --dart-define=API_BASE_URL=https://plans.example.com
```

`API_BASE_URL` may be the server origin or an origin ending in `/api`; the client
adds `/api` when needed. Use HTTPS so the guest capability is not sent in clear
text.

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

## API contract

`lib/api/api_client.dart` calls the existing routes:

- `POST /api/uploads` (multipart `file`);
- `POST /api/uploads/{id}/preview`;
- `POST /api/optimisations`;
- `GET /api/uploads` and `GET /api/optimisations`;
- `GET /api/optimisations/{id}`.

Every workspace call sends the persisted guest capability as
`Authorization: Bearer guest_…`. PHP remains responsible for request validation,
private-owner checks, result validation and optimality labels. The mobile UI
displays `PROVEN_OPTIMAL`, `BEST_FOUND` or `FEASIBLE` without upgrading a
heuristic result to an optimality claim.

## Tests and verification status

`test/` covers request construction, automatic versus explicit sheet import,
JSON model parsing, guest-token persistence and concurrent first-use token
creation, API error envelopes and malformed responses. These tests are **written
but not executed in this sandbox**: no
Flutter or Dart SDK is installed/on `PATH`.

Run `flutter analyze` and `flutter test` with the prerequisites above, then test
one real upload → preview → optimisation → history flow on an Android device.
No Flutter analyze, Flutter test, Android build, live guest flow, real-device
performance or offline behavior has been verified here.
