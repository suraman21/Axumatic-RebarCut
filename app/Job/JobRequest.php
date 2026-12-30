<?php

declare(strict_types=1);

namespace App\Job;

use App\Import\ImportException;

/**
 * Cutting parameters chosen in the UI — above all the stock length the buyer
 * actually stocks ("12 m bars"), which is the question the app exists to answer.
 *
 * Ranges are deliberately wide but finite: 1–30 m covers every rebar stock
 * length in use, and the kerf/trim bounds stop a typo (kerf 5 000) from turning
 * a valid schedule into "nothing fits".
 */
final class JobRequest
{
    public const MIN_STOCK_MM = 1_000;
    public const MAX_STOCK_MM = 30_000;
    public const MAX_KERF_MM = 50;
    public const MAX_TRIM_MM = 500;
    public const MAX_MIN_REUSABLE_MM = 5_000;

    /** Presets the UI offers; anything else is still accepted as a custom value. */
    public const STOCK_PRESETS_MM = [6_000, 9_000, 12_000, 15_000];

    public function __construct(
        public readonly int $stockLenMm,
        public readonly int $kerfMm,
        public readonly int $trimMm,
        public readonly int $minReusableMm,
    ) {
    }

    /**
     * Build from untrusted request input, falling back to the configured
     * defaults. Any number that is present must pass the range checks.
     *
     * @param array<string,mixed> $input
     */
    public static function fromInput(array $input, int $defaultKerf = 5, int $defaultTrim = 20, int $defaultMinReusable = 1000): self
    {
        $stock = self::intOr($input['stock_len_mm'] ?? null, 12_000);
        $kerf = self::intOr($input['kerf_mm'] ?? null, $defaultKerf);
        $trim = self::intOr($input['trim_mm'] ?? null, $defaultTrim);
        $minReusable = self::intOr($input['min_reusable_offcut_mm'] ?? null, $defaultMinReusable);

        return self::checked($stock, $kerf, $trim, $minReusable);
    }

    public static function checked(int $stock, int $kerf, int $trim, int $minReusable): self
    {
        if ($stock < self::MIN_STOCK_MM || $stock > self::MAX_STOCK_MM) {
            throw new ImportException(
                'E2005',
                sprintf('Stock length %s mm is outside 1 000–30 000 mm.', self::format($stock))
            );
        }
        if ($kerf < 0 || $kerf > self::MAX_KERF_MM) {
            throw new ImportException('E2005', sprintf('Kerf must be between 0 and %d mm.', self::MAX_KERF_MM));
        }
        if ($trim < 0 || $trim > self::MAX_TRIM_MM) {
            throw new ImportException('E2005', sprintf('End trim must be between 0 and %d mm.', self::MAX_TRIM_MM));
        }
        if ($minReusable < 0 || $minReusable > self::MAX_MIN_REUSABLE_MM) {
            throw new ImportException(
                'E2005',
                sprintf('The minimum reusable offcut must be between 0 and %d mm.', self::MAX_MIN_REUSABLE_MM)
            );
        }
        if ($trim * 2 >= $stock) {
            throw new ImportException('E2005', 'End trim is too large for the chosen stock length.');
        }
        if ($minReusable > intdiv($stock, 2)) {
            throw new ImportException('E2005', 'The minimum reusable offcut cannot exceed half a stock bar.');
        }
        return new self($stock, $kerf, $trim, $minReusable);
    }

    /** Usable length of one stock bar after end trim. */
    public function usableMm(): int
    {
        return $this->stockLenMm - $this->trimMm;
    }

    /** @return array<string,int> */
    public function toArray(): array
    {
        return [
            'stock_len_mm' => $this->stockLenMm,
            'kerf_mm' => $this->kerfMm,
            'trim_mm' => $this->trimMm,
            'min_reusable_offcut_mm' => $this->minReusableMm,
        ];
    }

    private static function intOr(mixed $value, int $default): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^\s*-?\d+\s*$/', $value) === 1) {
            return (int) trim($value);
        }
        if (is_float($value) && floor($value) === $value) {
            return (int) $value;
        }
        return $default;
    }

    public static function format(int $value): string
    {
        return number_format($value, 0, '.', ' ');
    }
}
