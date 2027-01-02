<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Configuration-driven checks for a target framework environment.
 *
 * The current target is Laravel 13, but the evaluation logic has no embedded
 * PHP floor or extension list. A future target can supply its own configuration
 * without changing the authentication or optimization code.
 */
final class Laravel13Requirements
{
    /**
     * @param list<string> $loadedExtensions extensions reported by the runtime
     * @param list<string> $requiredExtensions extensions required by the target
     * @return list<string> missing extensions, in the configured order
     */
    public static function missingExtensions(array $loadedExtensions, array $requiredExtensions): array
    {
        // PHP can report extension names with different casing (notably PDO).
        // Match names case-insensitively but retain the configured spelling in
        // diagnostics so missing-extension output remains stable.
        $loaded = [];
        foreach ($loadedExtensions as $extension) {
            $loaded[strtolower($extension)] = true;
        }

        return array_values(array_filter(
            $requiredExtensions,
            static fn (string $extension): bool => !isset($loaded[strtolower($extension)]),
        ));
    }

    /**
     * @param list<string> $loadedExtensions
     * @param array{minimum_php_version_id:int,required_extensions:list<string>} $target
     * @return array{checks: list<array{id:string,name:string,status:string,detail:string}>,ok:bool}
     */
    public static function evaluate(
        int $phpVersionId,
        array $loadedExtensions,
        bool $storageWritable,
        array $target,
    ): array {
        $minimum = $target['minimum_php_version_id'];
        $minimumLabel = self::phpVersionLabel($minimum);
        $missing = self::missingExtensions($loadedExtensions, $target['required_extensions']);
        $phpSupported = $phpVersionId >= $minimum;
        $checks = [
            [
                'id' => 'L1',
                'name' => 'PHP ' . $minimumLabel . ' or newer',
                'status' => $phpSupported ? 'PASS' : 'FAIL',
                'detail' => $phpSupported
                    ? 'PHP version satisfies the target framework floor.'
                    : 'PHP ' . $minimumLabel . ' or newer is required; the current runtime is too old.',
            ],
            [
                'id' => 'L2',
                'name' => 'Target framework and application PHP extensions',
                'status' => $missing === [] ? 'PASS' : 'FAIL',
                'detail' => $missing === []
                    ? 'All required extensions are loaded.'
                    : 'Missing: ' . implode(', ', $missing),
            ],
            [
                'id' => 'L3',
                'name' => 'Writable application storage',
                'status' => $storageWritable ? 'PASS' : 'FAIL',
                'detail' => $storageWritable
                    ? 'The storage directory is writable.'
                    : 'The storage directory is missing or not writable.',
            ],
        ];

        return [
            'checks' => $checks,
            'ok' => $phpSupported && $missing === [] && $storageWritable,
        ];
    }

    private static function phpVersionLabel(int $versionId): string
    {
        return sprintf(
            '%d.%d',
            intdiv($versionId, 10000),
            intdiv($versionId % 10000, 100),
        );
    }
}
