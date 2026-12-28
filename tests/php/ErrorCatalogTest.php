<?php

declare(strict_types=1);

use App\Support\ErrorCatalog;
use Tests\Assert;

return [
    'every catalogued code has an http status and a message' => static function (): void {
        $codes = ErrorCatalog::codes();
        Assert::true(count($codes) >= 15, 'expected at least 15 codes');
        foreach ($codes as $code) {
            Assert::true(ErrorCatalog::has($code), 'has() for ' . $code);
            $status = ErrorCatalog::httpStatus($code);
            Assert::true($status >= 400 && $status <= 599, 'status range for ' . $code);
            Assert::true(trim(ErrorCatalog::message($code)) !== '', 'message for ' . $code);
        }
    },

    'the codes the architecture depends on are present' => static function (): void {
        foreach (['E1001', 'E1002', 'E2002', 'E3001', 'E3002', 'E3003', 'E3004', 'E3005', 'E4001', 'E5001'] as $code) {
            Assert::true(ErrorCatalog::has($code), 'missing ' . $code);
        }
    },

    'busy and timeout map to 429 and 504' => static function (): void {
        Assert::same(429, ErrorCatalog::httpStatus('E3002'));
        Assert::same(504, ErrorCatalog::httpStatus('E3003'));
        Assert::same(413, ErrorCatalog::httpStatus('E1002'));
    },

    'unknown codes degrade to 500 with a generic message' => static function (): void {
        Assert::false(ErrorCatalog::has('E0000'));
        Assert::same(500, ErrorCatalog::httpStatus('E0000'));
        Assert::contains('logged', ErrorCatalog::message('E0000'));
    },
];
