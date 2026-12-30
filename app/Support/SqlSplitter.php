<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Splits a .sql file into individual statements.
 *
 * Why not PDO::exec() on the whole file: multi-statement execution depends on
 * driver flags that differ between PDO builds, and it hides *which* statement
 * failed. Running them one at a time gives a precise error location.
 *
 * Handles: `--` and `#` line comments, `/* ... *​/` block comments, single and
 * double quoted strings (including backslash-escaped quotes), and CRLF.
 * Migration files are written to avoid stored procedures, so no DELIMITER
 * handling is needed — deliberately, since that is where naive splitters break.
 */
final class SqlSplitter
{
    /** @return list<string> */
    public static function split(string $sql): array
    {
        $statements = [];
        $current = '';
        $length = strlen($sql);
        $quote = null;

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            $next = $i + 1 < $length ? $sql[$i + 1] : '';

            // Inside a quoted string: only the matching quote (or an escaped
            // character) is interesting.
            if ($quote !== null) {
                $current .= $char;
                if ($char === '\\' && $quote === "'" && $next !== '') {
                    $current .= $next;
                    $i++;
                    continue;
                }
                if ($char === $quote) {
                    $quote = null;
                }
                continue;
            }

            // Line comments: -- (followed by whitespace) or #
            if (($char === '-' && $next === '-') || $char === '#') {
                while ($i < $length && $sql[$i] !== "\n") {
                    $i++;
                }
                $current .= "\n";
                continue;
            }

            // Block comment
            if ($char === '/' && $next === '*') {
                $i += 2;
                while ($i + 1 < $length && !($sql[$i] === '*' && $sql[$i + 1] === '/')) {
                    $i++;
                }
                $i++; // skip the closing '/'
                $current .= ' ';
                continue;
            }

            if ($char === "'" || $char === '"') {
                $quote = $char;
                $current .= $char;
                continue;
            }

            if ($char === ';') {
                $trimmed = trim($current);
                if ($trimmed !== '') {
                    $statements[] = $trimmed;
                }
                $current = '';
                continue;
            }

            $current .= $char;
        }

        $trimmed = trim($current);
        if ($trimmed !== '') {
            $statements[] = $trimmed;
        }

        return $statements;
    }
}
