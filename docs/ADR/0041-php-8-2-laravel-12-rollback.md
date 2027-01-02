# ADR-0041: PHP 8.2 and Laravel 12 compatibility rollback

**Status:** accepted; supersedes the runtime portions of ADR-0034, ADR-0037,
ADR-0038, and ADR-0039 while leaving ADR-0040's anonymous-workspace decision intact

**Date:** 2026-12-28

**Deciders:** user request for the old working PHP runtime

**Affects:** Composer constraints and lockfile, Laravel target probe, CSRF middleware compatibility, dependency CI, and runtime setup documentation

## Context

Laravel 13 requires PHP 8.3 or newer, while the previous working application
runtime was PHP 8.2. The user requested a rollback to that working PHP version,
not a rollback of the later landing-page, anonymous-workspace, or other
unrelated changes. The last pre-Laravel-13 `composer.json` also declared
`php: >=8.2`.

## Decision

1. Restore the root PHP constraint to `>=8.2` and use Laravel `^12.0`, the
   Laravel major line compatible with PHP 8.2. The generated lockfile pins
   Laravel `12.78.0`.
2. Retain Fortify `1.45.0`, Passport `13.15.0`, and Socialite `5.33.0`; their
   declared constraints support Laravel 12 and PHP 8.2. Do not revert unrelated
   later application or frontend changes.
3. Set the versioned target probe to Laravel `12` with minimum PHP version ID
   `80200`, and run the dependency workflow on PHP 8.2. The Windows doctor
   minimum is PHP 8.2 as well.
4. Continue to generate `composer.lock` and `vendor/` with Composer through the
   existing Actions workflow. Ordinary runs use `composer install`; dependency
   updates require the explicit update path. Never hand-edit generated files.
5. Retain `app/Support/Laravel13Requirements.php` and
   `tools/laravel13_check.php` only as deprecated compatibility interfaces for
   existing automation. New code and runbooks use `TargetRequirements` and
   `tools/target_check.php`; removing those interfaces would require generated
   autoload changes and is outside this scoped rollback.
6. Use Laravel 12's `ValidateCsrfToken` for `BearerAwareCsrf` and the legacy
   migration-route exemption. This preserves browser CSRF protection and the
   Bearer-call exception without the Laravel 13 `PreventRequestForgery` class.

## Consequences

**Positive:** The repository again supports the old PHP 8.2 runtime while
preserving the later product and workspace work. Actions reproduces the lockfile
and vendor tree on PHP 8.2, and the PHP-WASM sandbox passes the application and
feature suites.

**Negative / accepted costs:** Laravel 13-only functionality is not available.
A PHP 8.2 web SAPI, MariaDB, Python, and the selected VPS still require their
own target validation; repository tests do not prove hosted compatibility.

**Neutral:** Earlier Laravel 13 and PHP 8.3+ records remain historical evidence.
This ADR supersedes their current-runtime guidance, not their historical
contents. ADR-0039 continues to govern Composer-generated dependency delivery.

## Alternatives considered

| Alternative | Why rejected |
|---|---|
| Keep Laravel 13 and PHP 8.3 | It does not satisfy the requested PHP 8.2 rollback. |
| Restore the entire pre-Laravel application | It would discard later unrelated work; the selected rollback is PHP 8.2-compatible dependencies instead. |
| Change only the PHP constraint while retaining Laravel 13 | Laravel 13 would remain incompatible with PHP 8.2. |

## Evidence

- `composer.json`, `composer.lock`, and `config/laravel.php` declare PHP
  `>=8.2`, Laravel `^12.0`, and Laravel `12` respectively.
- GitHub Actions run `53284370216` resolved and committed the PHP 8.2 lockfile
  and vendor tree; run `53284455592` passed the normal locked install, PHP
  application tests, and `composer validate --strict`.
- PHP-WASM 8.2.37 ran `tests/php/run.php`: **327 tests / 2,491 assertions / 0
  failures**, and PHPUnit passed **58 tests / 333 assertions / 0 failures**.
  Both `tools/target_check.php` and `tools/laravel13_check.php` returned a
  Laravel 12 `PASS` verdict with the same three gates in that sandbox. These are
  sandbox results, not hosted PHP 8.2 validation.
- PHP-WASM 8.2.37 booted Laravel `12.78.0`; `artisan route:list --except-vendor`
  found 46 routes, and both front-controller smoke modes passed with degraded
  health using an isolated test environment. `artisan about` could not complete
  because WASM lacks `proc_open`; it is not a target pass.
- PHP syntax checked **183 files / 0 failures** in PHP-WASM 8.2.37. Frontend
  typecheck, **13/13 frontend tests**, and the production build also passed.
- The locked direct versions are Laravel `12.78.0`, Fortify `1.45.0`, Passport
  `13.15.0`, Socialite `5.33.0`, PhpSpreadsheet `5.14.0`, and Dompdf `3.1.6`.
