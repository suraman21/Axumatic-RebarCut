<?php

declare(strict_types=1);

use Tests\Assert;

/**
 * The hosting probe is the one artefact that decides the architecture, and it is
 * the one artefact no test can execute: every gate it checks needs a real
 * `proc_open`, which the agent's PHP has not got. So these tests hold the shape
 * of the file instead — that it still has two front doors, that the shell door
 * asks for nothing a terminal cannot give, and that its output is one JSON
 * document rather than a page.
 *
 * The real run happens on the host, and its JSON is the evidence.
 */
$source = static function (): string {
    $path = __DIR__ . '/../../tools/hosting_check.php';
    Assert::true(is_file($path), 'the hosting probe is missing');

    return (string) file_get_contents($path);
};

return [
    'the probe has a shell door that needs no token, and a page door that does' => static function () use ($source): void {
        $code = $source();

        // Shell access is the authorisation: anyone who can run PHP inside the
        // account already owns what the token protects. A page request still
        // needs the token, and the placeholder still refuses to serve.
        Assert::contains("\$isCli = PHP_SAPI === 'cli';", $code);
        Assert::contains('if (!$isCli && (!hash_equals(ACCESS_TOKEN', $code);
        Assert::contains("ACCESS_TOKEN === 'CHANGE-ME-BEFORE-UPLOAD'", $code);
    },

    'the shell spells the query string the way a terminal does' => static function () use ($source): void {
        $code = $source();

        // --bench, --long and --python=… must reach exactly the gates that
        // &bench=1, &long=1 and &python=… reach, or a shell run and a page run
        // would answer different questions.
        Assert::contains("'/^--(python|bench|long)(?:=(.*))?$/'", $code);
        Assert::contains('$_GET[$m[1]] = $m[2] ?? \'1\';', $code);
        foreach (['bench', 'long', 'python'] as $flag) {
            Assert::true(
                strpos($code, "isset(\$_GET['" . $flag . "'])") !== false
                    || strpos($code, "\$_GET['" . $flag . "'] ?? null") !== false,
                'the --' . $flag . ' flag never reaches the gate that reads it'
            );
        }
        Assert::contains('hosting_check.py', $code);
        Assert::contains('--bench-pieces=5000', $code);
    },

    'a shell run prints one JSON document and nothing else on stdout' => static function () use ($source): void {
        $code = $source();

        // The JSON is what gets committed as evidence, so it must not be mixed
        // with the readable table (stderr) and must be emitted before any HTML.
        $jsonAt = strpos($code, 'echo json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)');
        $htmlAt = strpos($code, "header('Content-Type: text/html; charset=utf-8');");
        Assert::true($jsonAt !== false, 'the shell run does not print the payload');
        Assert::true($htmlAt !== false, 'the page branch is gone');
        Assert::true($jsonAt < $htmlAt, 'the page markup would be emitted before the shell exits');

        // Exit code: a failed gate must not look like success to a script.
        Assert::contains('exit($fails === [] ? 0 : 1);', $code);

        // STDERR is a CLI-only constant; the table must not fatal on a SAPI
        // that does not define it.
        Assert::contains("defined('STDERR') && is_resource(STDERR)", $code);
        Assert::contains("@file_put_contents('php://stderr', \$table)", $code);
    },

    'the payload says where it came from, so evidence is not a guess' => static function () use ($source): void {
        $code = $source();

        foreach (["'ran_at' => gmdate('c')", "'sapi' => PHP_SAPI", "'php_binary' => PHP_BINARY", "'verdict' => \$verdict"] as $needle) {
            Assert::contains($needle, $code);
        }
    },

    'a shell run does not PASS a limit only the web SAPI honours' => static function () use ($source): void {
        $code = $source();

        // G4–G6 are read from the ini, and cPanel keeps a separate php.ini for
        // the CLI. A shell run must flag them rather than hand back a PASS the
        // web request will not honour.
        Assert::contains("in_array(\$gate['id'], ['G4', 'G5', 'G6'], true)", $code);
        Assert::contains("\$gate['sapi_specific'] = true;", $code);
        Assert::contains('read from the CLI php.ini; confirm the web value', $code);
    },
];
