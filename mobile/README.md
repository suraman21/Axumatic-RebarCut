# Axumatic RebarCut — online Flutter client

This is a separate **Android-first Flutter client** for the existing PHP API.
It is not a port of the Python solver and not the `phone-tester/` web preview.

## Scope of this slice

This slice provides:

- workbook upload and automatic server-side preview;
- advanced column mapping through the existing preview endpoint;
- stock, kerf, trim and reusable-offcut parameters;
- server-side optimisation and validated plan history/detail; and
- per-request API error reporting.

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

- Flutter **3.27.4 or newer** and Dart **3.6.2 or newer**;
- Android SDK 36, Java 17, and an Android device/emulator; and
- the PHP API deployed at an **HTTPS** URL, with the database migrations applied.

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
flutter run --dart-define=API_BASE_URL=https://plans.example.com
```

`API_BASE_URL` may be the server origin or an origin ending in `/api`; the client
adds `/api` when needed. Use HTTPS. Do not put local configuration in a committed
`--dart-define-from-file` file.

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
- `GET /api/uploads` and `GET /api/optimisations`; and
- `GET /api/optimisations/{id}`.

The PHP/Python engine performs result validation and optimality labelling. The
mobile UI displays `PROVEN_OPTIMAL`, `BEST_FOUND` or `FEASIBLE` without upgrading
a heuristic result to an optimality claim.

## Tests and verification status

`test/` covers request construction, automatic versus explicit sheet import,
JSON model parsing, API error envelopes and malformed responses. These tests are
**written but not executed in this sandbox**: no Flutter or Dart SDK is
installed/on `PATH`. Run `flutter analyze` and `flutter test` with the
prerequisites above, then test one real upload → preview → optimisation → history
flow on an Android device.

No Flutter analyze, Flutter test, Android build, real-device performance or
offline behavior has been verified here.
