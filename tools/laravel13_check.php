<?php

/**
 * Backward-compatible entry point for the version-neutral target probe.
 *
 * New target versions should use tools/target_check.php. This file remains so
 * existing Laravel 13 runbooks and automation continue to work unchanged.
 */

declare(strict_types=1);

require __DIR__ . '/target_check.php';
