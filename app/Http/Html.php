<?php

declare(strict_types=1);

namespace App\Http;

/**
 * Serves the built single-page front end.
 *
 * The bundle in public/assets/ is generated (git-ignored, `npm run build`), so
 * this class has to cope with two realities: the normal case where the build
 * exists, and a fresh clone on a shared host where it does not. The second case
 * must not be a blank page or a PHP warning — it is a readable instruction page.
 */
final class Html
{
    public const HTML_HEADERS = [
        'Content-Type' => 'text/html; charset=utf-8',
        'Cache-Control' => 'no-store',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
    ];

    /**
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    public static function spa(string $publicDir): array
    {
        $file = rtrim($publicDir, '/\\') . '/assets/index.html';

        if (!is_file($file)) {
            return self::notBuilt('public/assets/index.html is missing');
        }

        $html = file_get_contents($file);
        if (!is_string($html) || trim($html) === '') {
            return self::notBuilt('public/assets/index.html is empty');
        }

        return ['status' => 200, 'headers' => self::HTML_HEADERS, 'body' => $html];
    }

    /**
     * Page shown when the front end has not been built. Deliberately plain and
     * self-contained: no external CSS, no fonts, no JavaScript.
     *
     * @return array{status:int,headers:array<string,string>,body:string}
     */
    public static function notBuilt(string $reason): array
    {
        // Even though every current caller passes a fixed string, escape it: a
        // future caller might pass a path from configuration or a header.
        $reason = htmlspecialchars($reason, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Axumatic RebarCut — front end not built</title>
<style>
  :root { color-scheme: light; }
  body { margin: 0; background: #f6f7fb; color: #0a1020; font: 16px/1.6 ui-sans-serif, system-ui, "Segoe UI", Roboto, sans-serif; }
  main { max-width: 660px; margin: 8vh auto; padding: 32px; background: #fff; border: 1px solid #e4e7f0; border-radius: 18px; box-shadow: 0 24px 48px -32px rgba(10,16,32,.35); }
  h1 { margin: 0 0 8px; font-size: 1.5rem; letter-spacing: -.02em; }
  p { margin: 0 0 14px; color: #5a6580; }
  code { background: #eef1ff; color: #1b34c4; padding: 2px 6px; border-radius: 5px; font-family: ui-monospace, Menlo, Consolas, monospace; font-size: .88em; }
  pre { background: #0a1020; color: #e9edf7; padding: 14px 16px; border-radius: 10px; overflow-x: auto; font-size: .86rem; }
  .badge { display: inline-block; margin-bottom: 16px; padding: 4px 10px; border-radius: 999px; background: #fdf3e3; color: #b4690e; font-size: .76rem; font-weight: 600; }
  a { color: #1b34c4; }
</style>
</head>
<body>
<main>
  <span class="badge">Front end not built</span>
  <h1>The API is running — the interface has not been built yet</h1>
  <p>Reason: <code>{$reason}</code>.</p>
  <p>The React bundle is generated, not committed. Build it once:</p>
  <pre>npm install
npm run build</pre>
  <p>On Windows the project script does it for you together with every other dependency:</p>
  <pre>powershell -ExecutionPolicy Bypass -File scripts\\setup.ps1</pre>
  <p>The API is already usable without the interface: <a href="/api/health">/api/health</a> and <a href="/api/error-catalog">/api/error-catalog</a>.</p>
</main>
</body>
</html>
HTML;

        return ['status' => 200, 'headers' => self::HTML_HEADERS, 'body' => $html];
    }
}
