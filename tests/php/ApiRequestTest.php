<?php

declare(strict_types=1);

use App\Http\ApiResponse;
use App\Http\Json;
use App\Http\Request;
use App\Http\RequestException;
use App\Import\ImportException;
use App\Process\ProcessException;
use Tests\Assert;

/** A readable stream holding $contents, as php://input would. */
function body_stream(string $contents)
{
    $handle = fopen('php://memory', 'r+b');
    fwrite($handle, $contents);
    rewind($handle);
    return $handle;
}

return [
    'a json body is decoded' => static function (): void {
        $body = Request::jsonBody('application/json', body_stream('{"upload_id":"abc","stock_len_mm":12000}'));
        Assert::same('abc', $body['upload_id']);
        Assert::same(12000, $body['stock_len_mm']);
    },

    'a json body with a charset parameter is accepted' => static function (): void {
        $body = Request::jsonBody('application/json; charset=utf-8', body_stream('{"a":1}'));
        Assert::same(1, $body['a']);
    },

    'an empty json body is an empty array' => static function (): void {
        Assert::same([], Request::jsonBody('application/json', body_stream('')));
        Assert::same([], Request::jsonBody('application/json', body_stream('   ')));
    },

    'html form posts are refused, not parsed' => static function (): void {
        // This is what makes an upload/optimise endpoint safe from a cross-site
        // <form> until sessions and CSRF tokens land.
        foreach (['application/x-www-form-urlencoded', 'multipart/form-data', 'text/plain', ''] as $type) {
            $thrown = Assert::throws(static fn () => Request::jsonBody($type, body_stream('{"a":1}')));
            Assert::same('E2008', $thrown->errorCode, 'type: ' . $type);
        }
    },

    'invalid json is refused' => static function (): void {
        foreach (['not json', '{"a":', '[1,2,3]', '"string"'] as $payload) {
            $thrown = Assert::throws(static fn () => Request::jsonBody('application/json', body_stream($payload)));
            Assert::same('E2008', $thrown->errorCode, 'payload: ' . $payload);
        }
    },

    'an oversized body is refused before decoding' => static function (): void {
        $big = '{"a":"' . str_repeat('x', Request::MAX_BODY_BYTES) . '"}';
        $thrown = Assert::throws(static fn () => Request::jsonBody('application/json', body_stream($big)));
        Assert::same('E2008', $thrown->errorCode);
        Assert::contains('too large', $thrown->detail);
    },

    'same-origin checks allow curl and refuse other hosts' => static function (): void {
        Assert::true(Request::sameOrigin(null, '127.0.0.1:8080'), 'no Origin = curl');
        Assert::true(Request::sameOrigin('http://127.0.0.1:8080', '127.0.0.1:8080'));
        Assert::true(Request::sameOrigin('https://rebar.example.com', 'rebar.example.com'));
        Assert::false(Request::sameOrigin('https://evil.example', '127.0.0.1:8080'));
        Assert::false(Request::sameOrigin('null', '127.0.0.1:8080'));
    },

    'the guard turns catalogued failures into error envelopes' => static function (): void {
        $ok = ApiResponse::guard(static fn (): array => ['plan' => ['bars_needed' => 23]], 201);
        Assert::same(201, $ok['status']);
        $decoded = json_decode($ok['body'], true);
        Assert::same(23, $decoded['data']['plan']['bars_needed']);

        $refused = ApiResponse::guard(static function (): array {
            throw new ImportException('E3001', 'row 4 needs 14 500 mm', ['minimum_stock_len_mm' => 15000]);
        });
        Assert::same(422, $refused['status']);
        $error = json_decode($refused['body'], true)['error'];
        Assert::same('E3001', $error['code']);
        Assert::same('row 4 needs 14 500 mm', $error['details']['detail']);
        Assert::same(15000, $error['details']['context']['minimum_stock_len_mm']);
        Assert::true($error['message'] !== '' && !str_contains($error['message'], 'row 4'), 'the headline stays generic');
    },

    'a malformed request keeps its code' => static function (): void {
        $response = ApiResponse::guard(static function (): array {
            throw new RequestException('E2008', 'not json');
        });
        Assert::same(422, $response['status']);
        Assert::same('E2008', json_decode($response['body'], true)['error']['code']);
    },

    'a storage failure is reported as E4001 and never leaks its message' => static function (): void {
        $response = ApiResponse::guard(static function (): array {
            throw new RuntimeException('/var/www/storage/schedules is not writable');
        });
        Assert::same(507, $response['status']);
        $error = json_decode($response['body'], true)['error'];
        Assert::same('E4001', $error['code']);
        Assert::false(str_contains($response['body'], 'var/www'), 'paths stay out of the response');
        Assert::true(($error['correlation_id'] ?? '') !== '');
    },

    'an engine that will not start is E3005, not a full disk' => static function (): void {
        // ProcessException extends RuntimeException, so before this branch the
        // storage catch-all answered E4001 (507, "storage full") for a missing
        // interpreter — sending people to look at the wrong thing entirely.
        foreach ([
            'guard' => static fn (callable $fn): array => ApiResponse::guard($fn),
            'guardDownload' => static fn (callable $fn): array => ApiResponse::guardDownload($fn),
        ] as $name => $guard) {
            $response = $guard(static function (): array {
                throw new ProcessException('The Python interpreter is not configured. Set PYTHON_BIN in .env.');
            });
            $error = json_decode($response['body'], true)['error'];
            Assert::same(503, $response['status'], $name);
            Assert::same('E3005', $error['code'], $name);
            Assert::contains('PYTHON_BIN', (string) $error['details']['detail'], $name);
        }
    },

    'the busy answer tells the browser how long to wait' => static function (): void {
        $response = ApiResponse::guard(static function (): array {
            throw new ImportException('E3002', 'already running');
        });
        $error = json_decode($response['body'], true)['error'];
        Assert::same(429, $response['status']);
        Assert::same('E3002', $error['code']);
        Assert::true((int) $error['details']['retry_after_s'] > 0, 'a 429 without a wait hint is a guess');
    },

    'refuse builds a coded error without an exception' => static function (): void {
        $response = ApiResponse::refuse('E2008', 'Cross-site upload refused.');
        Assert::same(422, $response['status']);
        Assert::same('Cross-site upload refused.', json_decode($response['body'], true)['error']['details']['detail']);
        Assert::same(Json::class, Json::class);
    },
];
