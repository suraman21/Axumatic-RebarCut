# Workspace identity, legacy recovery and operations

**Status:** repository implementation and sandbox checks only · **Date:** 2026-12-28
**Architecture:** [ADR-0040](ADR/0040-anonymous-private-workspaces.md); runtime rollback: [ADR-0041](ADR/0041-php-8-2-laravel-12-rollback.md); historical account architecture: [ADR-0034](ADR/0034-laravel-13-session-and-passport-authentication.md)
**Target:** small VPS with PHP 8.2+ and Laravel 12; no provider, hosted migration, email delivery, browser flow, or Android device result is claimed here.

This runbook covers the current anonymous workspace layer and the explicitly retained legacy account/Passport recovery procedures. `public/index.php` dispatches React and the existing `/api` routes to Laravel. React and Flutter open the workspace without an account; the previous implementation remains at `legacy/index.php` for an explicit rollback. No hosted cutover is claimed.

## 1. Identity and token boundaries

- **Current browser guests:** with no existing account session, the project middleware stores a random private owner UUID in the Laravel session. The session cookie and same-origin CSRF protection remain enabled. `GET /api/csrf` prepares the cookie before the first write without a login. Old sign-in/sign-up/account pages redirect to `/app`; there is no account form in React.
- **Current Flutter guests:** the app creates and persists a random `guest_…` capability in `SharedPreferences`. PHP derives a stable owner UUID from that capability and `APP_KEY`; no user row or account is created. Send the capability only over HTTPS. Rotating `APP_KEY` changes derived guest owners, so preserve the key and plan any workspace migration before rotating it.
- **Owner isolation:** every schedule/plan lookup remains owner-scoped for guests and existing account identities. A missing or another workspace's resource is reported as missing; role and ownership data are never accepted from a client. Cross-origin browser access is refused.
- **No public catalogue:** anonymous does not mean shared. Each browser session or installed app has its own private workspace. Clearing that session/local token starts a new workspace.
- **Legacy compatibility only:** earlier Fortify, Passport, and Clerk code/schema is not required by the current clients. If an operator uses that compatibility path, local Clerk JWKS verification does not prove provider-side revocation, and Passport project requests still require the `workspace` scope. Token listing/revocation requires `tokens:manage`.
- No Cron, queue worker, Redis, or resident service is required. File sessions, file cache, and synchronous jobs are the defaults.

## 2. Legacy client and token maintenance (not required for current guests)

The current Flutter client does not use Passport or require this procedure.
For an operator explicitly retaining the legacy Passport compatibility flow,
after the additive schema is applied on the target, register the Android public
client manually (no client secret and no device-flow option):

```bash
php artisan passport:client \
  --name="Axumatic Android" \
  --public \
  --redirect_uri="axumatic://oauth/callback"
```

Record the returned client ID in the approved Flutter configuration. The client
ID is public configuration, not a secret; never add a client secret to the app.
Do not use the personal-access, password, implicit, client-credentials, or device
flags for this flow.

Revocation is immediate and does not depend on cleanup. A user can review only their own tokens at `/oauth/tokens`, or use the authenticated API:

```text
GET    /api/oauth/tokens
DELETE /api/oauth/tokens/{token-id}
POST   /api/oauth/revoke       # revoke the presented access token and its refresh token
```

The browser token-management routes use the verified web session and CSRF. The API routes use Passport. Do not expose a route that revokes by an arbitrary user ID or accepts an owner ID from the request.

Expired/revoked rows may be removed manually after a database backup. Use explicit filters; do not schedule these commands and do not run an unfiltered purge as a substitute for revocation:

```bash
php tools/migrate.php --status
php artisan passport:purge --revoked
php artisan passport:purge --expired --hours=168
php tools/migrate.php --status
```

`passport:purge` is a manual maintenance operation, not a worker. Keep the database backup and record the command/output in the release record. Revoking a token and its refresh token is the required immediate action; purging is only later storage cleanup.

## 3. Legacy OAuth key handling (not required for current guests)

Production keys belong in `storage/oauth-private.key` and `storage/oauth-public.key`, or in a secret manager through `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY`. Never commit `.env`, production keys, OTPs, passwords, access tokens, or refresh tokens. The files under `tests/fixtures/` are test-only RSA fixtures and must never be deployed.

Validate an existing pair without printing key material:

```bash
php tools/passport_key_check.php
# Or supply explicit paths:
php tools/passport_key_check.php --private=/secure/oauth-private.key --public=/secure/oauth-public.key
```

The checker requires readable, valid RSA (at least 2048-bit) or EC (at least 256-bit) keys. On non-Windows systems it requires private mode `0400`/`0600` and public mode `0400`/`0444`/`0600`/`0644`. It returns nonzero on native PHP when a check fails. The PHP-WASM npm wrapper may mask exit codes; inspect the JSON `ok` field as well.

For initial key creation, use an empty staging key directory, not a live overwrite:

```bash
php artisan passport:keys --length=2048
chmod 0600 storage/oauth-private.key
chmod 0644 storage/oauth-public.key
php tools/passport_key_check.php
```

Passport's generator may create a public key with different group permissions; correct and recheck them before deployment. Do not use `--force` on a live pair without an approved rotation plan. Rotation invalidates existing JWTs and requires a planned revocation/reauthentication release; it is not performed by this sandbox work.

Store backups and key archives off-host and encrypted. The storage archive utility includes keys, creates the archive as `0600`, and restores files as owner-only. Keep the previous key pair available for rollback until the new release is proven.

## 4. Storage backup and restore drill

The file-backed storage can be archived without a database or queue service. Create the archive outside the source directory:

```bash
php tools/storage_archive.php create /absolute/path/storage /secure/backup/storage.tar
```

Restore only into a clean, empty destination:

```bash
php tools/storage_archive.php restore /absolute/path/clean-storage /secure/backup/storage.tar
php tools/passport_key_check.php --private=/absolute/path/clean-storage/oauth-private.key --public=/absolute/path/clean-storage/oauth-public.key
```

The utility rejects symlinks, links, unsupported tar metadata, absolute paths, `..`/dot segments, control characters, truncated headers, and non-empty restore destinations. It validates raw tar headers before extraction because PHP archive iterators can ignore traversal entries. It never overwrites an existing non-empty destination.

Executed repository checks:

- `StorageArchiveTest`: **3 tests / 10 assertions** passed for round-trip content, owner-only modes, traversal rejection, and non-empty destination refusal.
- A manual round trip restored the test plan and both RSA fixtures byte-for-byte; the key checker returned `"ok": true`.
- A crafted `../escape.txt` tar was rejected with `The archive contains an unsafe path.` and wrote nothing outside the destination.

These are sandbox results, not a hosted backup or rollback result.

## 5. Database backup and restore — target procedure (includes legacy data)

No MariaDB server is available in this sandbox, and migration `0006` remains unapplied here. On the approved target, back up the database and storage before any migration or release:

```bash
mysqldump --single-transaction --routines --triggers --hex-blob \
  --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" \
  "$DB_DATABASE" > /secure/backup/database.sql
php tools/storage_archive.php create /absolute/path/storage /secure/backup/storage.tar
sha256sum /secure/backup/database.sql /secure/backup/storage.tar
```

Do not paste credentials into a shell history or evidence file. Use the target's secret-manager/SSH procedure. Restore into a clean database and clean storage directory, then verify the schema and one known export:

```bash
mysql --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" \
  clean_database < /secure/backup/database.sql
php tools/migrate.php --status
php tools/passport_key_check.php
```

Do not run `tools/migrate.php` again to “repair” an applied migration, do not edit an applied SQL file, and do not run a down migration against immutable result data. The actual dump/restore and export comparison remain **not executed** until the target supplies evidence.

## 6. Rollback

1. Stop new writes or place the release in maintenance mode.
2. Restore the previous release directory, its locked `vendor/` tree, and its previous React assets/client configuration. Restore the previous `.env`/secret-manager values without committing secrets. The anonymous React bundle uses guest sessions and is not compatible with the old Clerk-only legacy routes, so rolling back only the PHP flag is not sufficient.
3. Restore the database dump into a clean database and the storage archive into a clean storage directory. Preserve the failed release and logs for investigation.
4. Restore the previous OAuth key pair with safe permissions; run `php tools/passport_key_check.php`.
5. Run `php tools/migrate.php --status`, `php artisan route:list`, `/api/health`, and one known export comparison. Record actual output.
6. If a client cutover was approved and failed, restore the previously approved client configuration. Do not automatically link accounts by email during rollback.

For an emergency front-controller-only fallback, set `LEGACY_FRONT_CONTROLLER=1`
in the server environment (never in a request parameter) and restart the PHP
service. This selects `legacy/index.php`; it does **not** migrate the anonymous
React bundle or guest workspaces back to Clerk accounts. Restore the previous release assets
and client configuration as well, then run the smoke checks. Set the flag back
to `0` only after the Laravel release is proven again.

The general upgrade/rollback procedure remains in [LARAVEL-UPGRADE.md](LARAVEL-UPGRADE.md). No hosted rollback has been executed. Both Laravel and explicit legacy-front-controller smoke probes passed in the sandbox; those results are not hosted rollback evidence.

## 7. Licensing and cost review

Current `composer.lock` metadata review after ADR-0041 found:

| Package | Locked version | Metadata license |
|---|---:|---|
| laravel/framework | 12.78.0 | MIT |
| laravel/fortify | 1.45.0 | MIT |
| laravel/passport | 13.15.0 | MIT |
| laravel/socialite | 5.33.0 | MIT |
| league/oauth2-server | 9.5.0 | MIT |
| firebase/php-jwt | 7.3.1 | BSD-3-Clause |
| phpunit/phpunit (dev) | 11.5.58 | BSD-3-Clause |

The application remains `proprietary` in `composer.json`. This is a dependency metadata inventory, not legal advice or a completed license-text review; retain the package license notices and review any redistribution obligations before release.

A separate `npm audit --json` run on 2026-12-28 reported **2 vulnerabilities**: installed `vite` 5.4.21 (critical) and `esbuild` (moderate). The audit recommends a major Vite 8.4.6 fix. No forced dependency upgrade was applied in this authentication slice; review and test that upgrade separately. Keep the Vite development server off untrusted networks until then. The production static React build passed, but that does not clear the audit finding.

The design adds no resident service or Cron cost. The starting target remains 2 vCPU / 2 GB RAM with measured scaling headroom to 4 vCPU / 8 GB RAM. Provider pricing, any legacy Google OAuth/SMTP usage, backup storage, and VPS costs are **not confirmed**; obtain an actual quote and record it before a GO decision. Current guests do not require Google or SMTP.

## 8. Evidence still required

- Native PHP 8.2+ target boot with Laravel 12, migrations including `0006`, MariaDB backup/restore, and web-SAPI Python execution.
- Legacy-only SMTP delivery and Google OAuth callback tests if that compatibility path is retained; no live credentials were used here.
- Hosted React cutover and real-browser anonymous session/CSRF flow; the repository cutover and static React build passed sandbox checks.
- Flutter analyze/test and a real Android guest upload → preview → optimisation → history flow. The current client has no registration, Google/email login, refresh, or logout flow to test.
- Selected VPS hosting gates and rollback evidence. Hosting evidence remains **0/10 gates** until raw target output is supplied.
