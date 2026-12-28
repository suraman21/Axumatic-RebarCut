<?php

declare(strict_types=1);

use App\Http\Json;
use Tests\Assert;

return [
    'success wraps data and sets 200' => static function (): void {
        $response = Json::success(['a' => 1]);
        Assert::same(200, $response['status']);
        Assert::same('application/json; charset=utf-8', $response['headers']['Content-Type']);
        $decoded = json_decode($response['body'], true);
        Assert::same(['data' => ['a' => 1]], $decoded);
    },

    'error takes its status and message from the catalog' => static function (): void {
        $response = Json::error('E3002');
        Assert::same(429, $response['status']);
        $decoded = json_decode($response['body'], true);
        Assert::same('E3002', $decoded['error']['code']);
        Assert::contains('Another optimisation', $decoded['error']['message']);
    },

    'error accepts an override message and correlation id' => static function (): void {
        $response = Json::error('E2003', 'Row 42 is invalid.', ['row' => 42], 'abc123');
        $decoded = json_decode($response['body'], true);
        Assert::same('Row 42 is invalid.', $decoded['error']['message']);
        Assert::same(42, $decoded['error']['details']['row']);
        Assert::same('abc123', $decoded['error']['correlation_id']);
    },

    'generated correlation ids look like short hex tokens' => static function (): void {
        $id = Json::correlationId();
        Assert::same(12, strlen($id));
        Assert::true(ctype_xdigit($id), 'expected hex characters');
    },

    'unicode and slashes are not escaped' => static function (): void {
        $response = Json::success(['path' => 'C:/dev/rebar', 'label' => 'Ø12']);
        Assert::contains('C:/dev/rebar', $response['body']);
        Assert::contains('Ø12', $response['body']);
    },

    'empty details encode as a JSON object, not an array' => static function (): void {
        $response = Json::error('E1001');
        Assert::contains('"details":{}', $response['body']);
    },
];
