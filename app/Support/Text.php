<?php

declare(strict_types=1);

namespace App\Support;

/**
 * String helpers for data that came from a spreadsheet.
 *
 * Two reasons this exists instead of inline calls:
 *  - `mb_*` is required in production but not present in every PHP build the
 *    test suite runs on (php-wasm has no mbstring), and silently returning ""
 *    from a missing function is worse than a byte-safe fallback;
 *  - every string that reaches a view or a log line goes through the same
 *    trim / control-character strip / length cap, so a cell containing a NUL or
 *    a 5 000-character remark cannot break a page or a JSON payload.
 */
final class Text
{
    /** Trim, drop C0 control characters (except tab/newline), cap the length. */
    public static function clean(mixed $value, int $max = 255): string
    {
        if (!is_scalar($value)) {
            return '';
        }
        $text = (string) $value;
        // A leading BOM or a stray CR makes a header unfindable; normalise them.
        $text = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $text);
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text) ?? '';
        return self::cut(trim($text), $max);
    }

    /** Cap to `$max` characters, never slicing a UTF-8 sequence in half. */
    public static function cut(string $text, int $max): string
    {
        if ($max <= 0) {
            return '';
        }
        if (function_exists('mb_substr')) {
            return mb_substr($text, 0, $max);
        }
        if (strlen($text) <= $max) {
            return $text;
        }
        // No mbstring (a real cPanel configuration): walk UTF-8 sequences and
        // stop after `$max` characters. Trimming bytes back off a substr would
        // drop the whole character — cut('Ø12', 1) became '' rather than 'Ø'.
        $cut = '';
        $characters = 0;
        $length = strlen($text);
        for ($index = 0; $index < $length && $characters < $max; $characters++) {
            $byte = ord($text[$index]);
            $size = match (true) {
                $byte < 0x80 => 1,
                $byte < 0xE0 => 2,
                $byte < 0xF0 => 3,
                default => 4,
            };
            $chunk = substr($text, $index, $size);
            if (strlen($chunk) !== $size || preg_match('//u', $chunk) !== 1) {
                break; // truncated or invalid: stop before it, never emit half a character
            }
            $cut .= $chunk;
            $index += $size;
        }

        return $cut;
    }

    /**
     * Read a config value that should be a list of strings/ints.
     *
     * @param list<int>|list<string> $default
     * @return list<mixed>
     */
    public static function listOf(mixed $value, array $default = []): array
    {
        if (!is_array($value)) {
            return array_values($default);
        }
        return array_values(array_filter($value, static fn ($item): bool => is_scalar($item)));
    }
}
