# Laravel 13 upgrade and hosted-target runbook

This is the operational runbook for the Laravel foundation and target upgrade.
It does not enable Fortify or Passport account routes. The current direction is
ADR-0038 and ADR-0039: **no local PC is required**, and the current target is a
**small VPS** starting at 2 vCPU / 2 GB RAM with measured scaling headroom up to
4 vCPU / 8 GB RAM. The provider is not selected and no hosted result is claimed
without running the relevant command there. Shared hosting is an optional later
target.

## 1. Choose the evidence environment

| Target | What must be true | Particular risks to test |
|---|---|---|
| Small VPS — current target | Start at 2 vCPU / 2 GB RAM; PHP 8.3+, the committed locked vendor tree, MariaDB access, writable application storage, Python 3.11–3.13 with OR-Tools, and a web SAPI that can start the on-demand child process | Web-server/FPM configuration, Python path and environment, firewall/HTTPS, storage ownership, backup location, memory/CPU limits, and a supported deploy/rollback path |
| Shared hosting — optional later | PHP 8.3+ selectable for the site, the committed vendor tree, MariaDB access, writable storage, Python, and a web SAPI that can start the child process | `disable_functions`, CLI versus FPM configuration, `open_basedir`, upload/request limits, file permissions, disk quota, and process timeouts |

A successful CLI check on the VPS does not prove that the web-facing PHP process
can run Python. A successful shared-hosting CLI check, if that later target is
enabled, does not prove that its FPM pool has the same permissions. Test the
path the application actually uses.

## 2. Back up and record the baseline

1. Record the target, PHP SAPI/version, extensions, database version, Python
   path/version, and free disk space. Do not put secrets in the evidence file.
2. Back up the MariaDB database and the existing `storage/` release. Keep the
   previous release and its `vendor/` directory available for rollback. Record
   backup locations and hashes without including credentials.
3. Record the current dependency state before editing constraints:

   ```bash
   composer --version
   composer show --locked
   git status --short
   git diff -- composer.json composer.lock
   ```

   Keep the previous `composer.json`, `composer.lock`, and `vendor/` release so
   the upgrade remains revertible.

## 3. Pass the actual staging/cPanel host gate

Run this gate on the staging/cPanel target using PHP 8.3 or newer. Actions and
PHP-WASM results are useful repository checks, but they are not a substitute for
this target evidence.

The versioned target definition is `config/laravel.php`. Its `framework`,
`version`, `minimum_php_version_id`, and `required_extensions` values drive the
readiness evaluator. The requested command below uses the compatibility entry
point; it delegates to the version-neutral `tools/target_check.php` implementation.

```bash
php -v
php -m
php tools/laravel13_check.php > YYYY-MM-DD-laravel13-check.json
echo "exit=$?"
php tools/hosting_check.php --bench --long --python=/absolute/path/to/python > YYYY-MM-DD-hosting-check.json
echo "exit=$?"
composer --version
```

Save the unedited JSON output under `docs/hosting-evidence/` and write a decision
note with the actual result. A failed probe should also be saved for diagnosis;
it is a NO-GO result, not something to hide or rewrite.

The host gate passes only when all of these are confirmed on that target:

- **PHP and extensions:** the probe reports PHP 8.3+ and every configured
  extension is loaded; writable application storage is confirmed.
- **Composer and vendor deployment:** the committed lockfile installs successfully,
  `vendor/autoload.php` exists, strict validation passes, and the intended locked
  package versions are present.
- **Apache routing:** the document root, rewrite rules, front controller, deep
  links, and `/up` behave as intended for the environment being tested. The
  legacy live `/up` 404 is expected only while the legacy `public/index.php`
  front controller is active; it is not a Laravel `/up` pass or failure.
- **Email:** a test message is delivered to a staging mailbox when email is part
  of the current gate. Log mail or a queued message is not delivery evidence.
  Do not enable later Fortify/OTP flows merely to perform this check.
- **`proc_open`:** the hosting probe proves that the same web-facing PHP SAPI can
  start the on-demand child process. A CLI-only `proc_open` pass is insufficient.

Stop before dependency changes if any required gate is missing or failing.

## 4. Review and update Composer dependencies after the host gate

The requested target constraints are **Laravel `^13.0`, Fortify `^1.45.0`, and
Passport `^13.15.0`**. Review the current `composer.json` before editing: its
constraint may be narrower or different from the requested target. Fortify and
Passport already have those constraints in the current repository. After the host
gate passes, set `laravel/framework` to `^13.0` if it is not already that
constraint; do not change the lockfile before that gate.

After the host gate passes, review the available updates and current lockfile on
PHP 8.3+:

```bash
composer outdated --direct
composer audit --locked
composer validate --strict
```

Review the proposed `composer.json` constraint changes and the resulting lockfile
diff. Then resolve the requested packages with Composer, for example:

```bash
composer update laravel/framework laravel/fortify laravel/passport \
  --with-all-dependencies --no-interaction --no-progress
composer validate --strict
composer audit --locked
composer show --locked
```

Generate and commit the real `composer.lock` and `vendor/` tree through Composer
or the locked Actions workflow. Never hand-write the lockfile or edit vendor
files to make resolution appear successful. Review `git diff -- composer.json
composer.lock` for unrelated upgrades and keep the previous release available for
rollback. If resolution fails, restore the previous lockfile/vendor tree and
record the exact Composer output.

The declared target packages are Laravel 13, Fortify, Passport 13, and Socialite.
Their presence in `composer.json` or `vendor/` is not evidence that Laravel boot
or their routes are safe to expose.

## 5. Apply the additive schema safely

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

## 6. Run staging tests and review cache/configuration

Only after the runtime and dependencies are actually available:

```bash
php artisan --version
php artisan about
php artisan route:list
php artisan key:generate
```

`key:generate` writes the local `APP_KEY`; use the target's secret-management
process for a hosted release. Confirm the intended front controller and that no
Fortify login/register/recovery, Passport `/oauth`, 2FA, passkey, or device-code
endpoint has appeared. The current scaffold intentionally suppresses those
package routes.

Run the dependency-free PHP suite, frontend typecheck/tests/build, Python tests,
migration status, and documentation checks. Exercise the staging HTTP routes,
including Apache deep links, `/api/health`, email delivery when required, and the
PHP-to-Python path through the web SAPI. Record each command and its actual
output. Do not claim a Laravel boot, MariaDB migration, hosted end-to-end flow,
or email delivery from pure unit tests.

Review `config/`, target-specific environment values through the secret manager,
and the file session/cache/synchronous-queue configuration. Clear stale framework
caches before staging tests:

```bash
php artisan config:clear
php artisan route:clear
php artisan view:clear
```

After the tests pass, rebuild caches only if the target supports them and rerun
`route:list` and `/api/health`. Do not introduce Redis, a daemon, Cron, or a
resident worker as part of this review.

## 7. Roll back safely

1. Stop the release from receiving new writes if the target supports it.
2. Restore the previous release directory and its locked `vendor/` tree.
3. Restore the database backup if schema or data changed; do not run a down
   migration against immutable result tables.
4. Restore the previous storage snapshot as needed, preserving user files.
5. Re-run `php tools/migrate.php --status`, `/api/health`, and one known export
   comparison before returning the site to service.

## 8. Update the documentation and release record

- Save raw probe output under `docs/hosting-evidence/` without editing it, and
  add the corresponding decision note.
- Update `docs/STATUS.md` and `docs/TASKS.md` with the actual commands, outputs,
  commit references, and any remaining blockers. Update this runbook if the
  procedure changes.
- Commit the Composer-generated `composer.lock` and `vendor/` changes together
  with the reviewed constraint changes; do not commit `.env`, credentials,
  runtime storage, `node_modules`, or generated frontend assets.
- Do not mark the host-gate or dependency-update steps done from Actions, WASM,
  or unit tests alone.

The detailed acceptance criteria and current evidence live in
[`STATUS.md`](STATUS.md) and [`TASKS.md`](TASKS.md).
