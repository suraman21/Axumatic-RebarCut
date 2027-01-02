# Laravel 13 upgrade and hosted-target runbook

This is the operational runbook for Step 1 (P7-02–P7-06). It does not enable
Fortify or Passport account routes. The current direction is ADR-0038 and
ADR-0039: **no local PC is required**, and the current target is a **small VPS**
starting at 2 vCPU / 2 GB RAM with measured scaling headroom up to 4 vCPU /
8 GB RAM. The provider is not selected and no hosted result is claimed without
running the relevant command there. Shared hosting is an optional later target.

## 1. Choose the evidence environment

| Target | What must be true | Particular risks to test |
|---|---|---|
| Small VPS — current target | Start at 2 vCPU / 2 GB RAM; PHP 8.3+, the committed locked vendor tree, MariaDB access, writable application storage, Python 3.11–3.13 with OR-Tools, and a web SAPI that can start the on-demand child process | Web-server/FPM configuration, Python path and environment, firewall/HTTPS, storage ownership, backup location, memory/CPU limits, and a supported deploy/rollback path |
| Shared hosting — optional later | PHP 8.3+ selectable for the site, the committed vendor tree, MariaDB access, writable storage, Python, and a web SAPI that can start the child process | `disable_functions`, CLI versus FPM configuration, `open_basedir`, upload/request limits, file permissions, disk quota, and process timeouts |

A successful CLI check on the VPS does not prove that the web-facing PHP process
can run Python. A successful shared-hosting CLI check, if that later target is
enabled, does not prove that its FPM pool has the same permissions. Test the
path the application actually uses.

## 2. Before changing the application

The versioned target definition is `config/laravel.php`. Its `framework`,
`version`, `minimum_php_version_id`, and `required_extensions` values drive
`tools/target_check.php` through `TargetRequirements`; future target versions
change this configuration rather than authentication logic. The old
`tools/laravel13_check.php` command remains a compatibility alias.

1. Record the target, PHP SAPI/version, extensions, database version, Python
   path/version, and free disk space. Do not put secrets in the evidence file.
2. Back up the MariaDB database and the existing `storage/` release. Keep the
   previous release and its `vendor/` directory available for rollback.
3. Run the read-only probes:

   ```bash
   php -v
   php -m
   php tools/target_check.php
   composer --version
   python3 --version
   ```

   The target probe must exit `0` and print a JSON `PASS` verdict on the target
   being assessed. A WASM response, a 403 response, or a missing extension is
   not a native pass.
4. Run `php tools/hosting_check.php --bench --long --python=/absolute/path/to/python`
   where shell access is supported, or use its token-protected web form on a
   shared host. Save the JSON under `docs/hosting-evidence/` and remove the
   diagnostic probe from the public server afterward.

## 3. Install and lock dependencies

ADR-0039 commits the real `composer.lock` and `vendor/` tree. The GitHub Actions
workflow uses PHP 8.3 and Composer to produce them; ordinary runs use
`composer install`, while a manually dispatched `update` input resolves newer
versions. Never hand-write a lockfile or edit vendor files to make dependency
resolution appear successful.

The workflow has completed successfully and committed the files. Recorded runs
through `53228004843` passed Composer resolution and strict validation, including
the PHP application test step in the later compatibility runs. The latest run
created no further dependency commit. Verify the committed files in an actual
PHP 8.3+ environment with Composer when one is available:

```bash
composer install --no-interaction --no-progress
composer validate --strict
composer audit --locked
```

Do not commit `.env`, credentials, runtime storage, `node_modules`, or generated
frontend assets. If dependency resolution fails, keep the existing application
revertible and record the exact Composer output.

The declared target packages are Laravel 13, Fortify, Passport 13, and Socialite.
Their presence in `composer.json` or `vendor/` is not evidence that Laravel boot
or their routes are safe to expose.

## 4. Apply the additive schema safely

Do not run Laravel's default users/cache/jobs migrations or `passport:install`
against the existing database. Back up first, then use the repository's
forward-only SQL runner:

```bash
php tools/migrate.php --status
php tools/migrate.php
php tools/migrate.php --status
```

Migration `0005` adds nullable `users.email_verified_at`, password-reset
storage, and Passport support tables. It preserves `users.id BINARY(16)`,
nullable email/password storage, roles, and ownership keys. It does not create
default Laravel sessions, cache, or jobs tables. A failed DDL statement can
leave a partial file applied; restore from the backup and add a new migration
rather than editing an applied file.

## 5. Validate the Laravel foundation in staging

Only after the runtime and dependencies are actually available:

```bash
php artisan --version
php artisan about
php artisan route:list
php artisan key:generate
```

`key:generate` writes the local `APP_KEY`; use the target's secret-management
process for a hosted release. Confirm that the legacy `public/index.php` is
still the active dispatch path and that no Fortify login/register/recovery,
Passport `/oauth`, 2FA, passkey, or device-code endpoint has appeared. The
current scaffold intentionally suppresses those package routes.

Then run the dependency-free PHP suite, frontend typecheck/tests/build,
Python tests, migration status, and documentation checks. Record each command
and its actual output. Do not claim a Laravel boot, MariaDB migration, or
hosted end-to-end flow from pure unit tests.

## 6. Target-specific smoke tests

For the small VPS (and shared hosting if that later target is enabled), verify:

- `/` and an existing `/app/...` deep link serve the built interface;
- `/api/health` reports the real database and executed Python probe state;
- an upload and optimisation use the same PHP-to-Python path as production;
- storage writes survive a restart and remain writable by the web user;
- email delivery and OTP expiry are tested only when the later account flow is
  implemented; log mail is not delivery evidence;
- a release rollback restores the previous code, dependencies, and data without
  losing an existing plan.

For the small VPS, verify the web-server/FPM user, Python virtual environment,
HTTPS, memory/CPU limits, and backup/restore procedure. Apply the additional
shared-hosting checks only if that optional target is enabled later.

## 7. Rollback

1. Stop the release from receiving new writes if the target supports it.
2. Restore the previous release directory and its locked `vendor/` tree.
3. Restore the database backup if schema or data changed; do not run a down
   migration against immutable result tables.
4. Restore the previous storage snapshot as needed, preserving user files.
5. Re-run `php tools/migrate.php --status`, `/api/health`, and one known export
   comparison before returning the site to service.

The detailed acceptance criteria and current evidence live in
[`STATUS.md`](STATUS.md) and [`TASKS.md`](TASKS.md).
