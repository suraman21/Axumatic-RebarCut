<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Pure planning logic for tools/migrate.php.
 *
 * Keeping this separate from the runner means the rules that actually matter —
 * forward-only ordering, the naming convention and the "an applied file may
 * never change" guarantee — are unit-testable without a database. The runner
 * is then a thin loop of exec() calls.
 *
 * Expected file name: 0001_uploads_and_schedule.sql
 */
final class MigrationSet
{
    public const NAME_PATTERN = '/^\d{4}_[a-z0-9]+(_[a-z0-9]+)*\.sql$/';

    public static function isValidName(string $name): bool
    {
        return preg_match(self::NAME_PATTERN, $name) === 1;
    }

    /** Checksum of the exact bytes on disk; line endings are not normalised on purpose. */
    public static function checksum(string $sql): string
    {
        return hash('sha256', $sql);
    }

    /**
     * Build the run plan: every file in name order, with its state decided
     * against what schema_migrations recorded.
     *
     * @param  array<string,string> $contents name => exact file contents
     * @param  array<string,string> $applied  name => checksum recorded in schema_migrations
     * @return array{
     *     steps: list<array{name: string, checksum: string, state: string}>,
     *     problems: list<string>,
     *     pending: int,
     *     blocked: bool
     * }
     *     state is one of: pending, applied, changed, invalid.
     *     blocked means the run must not start at all.
     */
    public static function plan(array $contents, array $applied): array
    {
        $names = array_keys($contents);
        sort($names, SORT_STRING);

        $steps = [];
        $problems = [];
        $pending = 0;

        foreach ($names as $name) {
            $step = self::step($name, $contents[$name], $applied[$name] ?? null);
            $steps[] = $step;

            if ($step['state'] === 'invalid') {
                $problems[] = sprintf('%s does not match %s (NNNN_lower_snake_case.sql)', $name, self::NAME_PATTERN);
            } elseif ($step['state'] === 'changed') {
                $problems[] = sprintf(
                    '%s was already applied but its contents changed; add a new migration instead',
                    $name
                );
            } elseif ($step['state'] === 'pending') {
                $pending++;
            }
        }

        return [
            'steps' => $steps,
            'problems' => $problems,
            'pending' => $pending,
            'blocked' => $problems !== [],
        ];
    }

    /**
     * Decide the state of one file against the recorded checksum.
     *
     * @return array{name: string, checksum: string, state: string}
     */
    public static function step(string $name, string $sql, ?string $appliedChecksum): array
    {
        $checksum = self::checksum($sql);

        if (!self::isValidName($name)) {
            return ['name' => $name, 'checksum' => $checksum, 'state' => 'invalid'];
        }
        if ($appliedChecksum === null) {
            return ['name' => $name, 'checksum' => $checksum, 'state' => 'pending'];
        }
        if (!hash_equals($appliedChecksum, $checksum)) {
            return ['name' => $name, 'checksum' => $checksum, 'state' => 'changed'];
        }

        return ['name' => $name, 'checksum' => $checksum, 'state' => 'applied'];
    }
}
