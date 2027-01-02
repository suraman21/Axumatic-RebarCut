<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Deprecated compatibility name for the original framework-specific evaluator.
 *
 * New targets should use TargetRequirements. Both methods delegate to that
 * version-neutral implementation so existing callers keep the same behaviour.
 *
 * @deprecated Use TargetRequirements for new target versions.
 */
final class Laravel13Requirements
{
    /**
     * @param list<string> $loadedExtensions
     * @param list<string> $requiredExtensions
     * @return list<string>
     */
    public static function missingExtensions(array $loadedExtensions, array $requiredExtensions): array
    {
        return TargetRequirements::missingExtensions($loadedExtensions, $requiredExtensions);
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
        return TargetRequirements::evaluate($phpVersionId, $loadedExtensions, $storageWritable, $target);
    }
}
