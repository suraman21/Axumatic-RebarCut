<?php

declare(strict_types=1);

use App\Http\Html;
use Tests\Assert;

/** Build a throwaway public dir so the tests never depend on a real build. */
function htmlFixturePublicDir(string $withIndexHtml): string
{
    $dir = sys_get_temp_dir() . '/rebarcut-html-' . bin2hex(random_bytes(4));
    @mkdir($dir . '/assets', 0777, true);
    if ($withIndexHtml !== '') {
        file_put_contents($dir . '/assets/index.html', $withIndexHtml);
    }
    return $dir;
}

return [
    'serves the built bundle as HTML' => static function (): void {
        $dir = htmlFixturePublicDir('<!doctype html><div id="root"></div>');
        $response = Html::spa($dir);

        Assert::same(200, $response['status']);
        Assert::same('text/html; charset=utf-8', $response['headers']['Content-Type']);
        Assert::same('no-store', $response['headers']['Cache-Control']);
        Assert::contains('<div id="root">', $response['body']);
    },

    'an unbuilt front end is an instruction page, not a blank screen' => static function (): void {
        $dir = htmlFixturePublicDir('');
        $response = Html::spa($dir);

        Assert::same(200, $response['status'], 'the API is up, so the page must load');
        Assert::same('text/html; charset=utf-8', $response['headers']['Content-Type']);
        Assert::contains('<!doctype html>', $response['body']);
        Assert::contains('npm run build', $response['body']);
        Assert::contains('/api/health', $response['body']);
        Assert::contains('setup.ps1', $response['body']);
    },

    'an empty bundle file falls back instead of serving nothing' => static function (): void {
        $dir = htmlFixturePublicDir("   \n");
        $response = Html::spa($dir);
        Assert::contains('Front end not built', $response['body']);
    },

    'the fallback escapes its reason' => static function (): void {
        // A future caller may pass a path or header value; it must not become markup.
        $response = Html::notBuilt('<script>alert(1)</script>');
        Assert::false(str_contains($response['body'], '<script>alert(1)</script>'), 'reason was not escaped');
        Assert::contains('&lt;script&gt;', $response['body']);
    },

    'HTML responses are never cacheable' => static function (): void {
        // The bundle name is hashed, so a cached HTML page would pin an old hash
        // forever. no-store is the rule for every HTML response this class emits.
        Assert::same('no-store', Html::spa(htmlFixturePublicDir('<!doctype html>'))['headers']['Cache-Control']);
        Assert::same('no-store', Html::notBuilt('x')['headers']['Cache-Control']);
        Assert::same('nosniff', Html::HTML_HEADERS['X-Content-Type-Options']);
    },
];
