<?php

declare(strict_types=1);

use App\Import\ImportException;
use App\Job\JobRequest;
use Tests\Assert;

return [
    'twelve metre stock is the default and matches a preset' => static function (): void {
        $request = JobRequest::fromInput([]);
        Assert::same(12000, $request->stockLenMm);
        Assert::same(5, $request->kerfMm);
        Assert::same(20, $request->trimMm);
        Assert::same(1000, $request->minReusableMm);
        Assert::same(11980, $request->usableMm());
        Assert::true(in_array($request->stockLenMm, JobRequest::STOCK_PRESETS_MM, true));
        Assert::same([6000, 9000, 12000, 15000], JobRequest::STOCK_PRESETS_MM);
    },

    'form values arrive as strings and are still accepted' => static function (): void {
        $request = JobRequest::fromInput([
            'stock_len_mm' => '6000',
            'kerf_mm' => '3',
            'trim_mm' => '10',
            'min_reusable_offcut_mm' => '500',
        ]);
        Assert::same(6000, $request->stockLenMm);
        Assert::same(3, $request->kerfMm);
        Assert::same(10, $request->trimMm);
        Assert::same(500, $request->minReusableMm);
    },

    'an explicit zero kerf or zero offcut is kept, not replaced by the default' => static function (): void {
        $request = JobRequest::fromInput(['kerf_mm' => 0, 'min_reusable_offcut_mm' => 0, 'trim_mm' => 0]);
        Assert::same(0, $request->kerfMm);
        Assert::same(0, $request->minReusableMm);
        Assert::same(0, $request->trimMm);
        Assert::same(12000, $request->usableMm(), 'no trim means the full bar is usable');
    },

    'unusable values fall back to the defaults rather than crashing' => static function (): void {
        $request = JobRequest::fromInput(['stock_len_mm' => 'twelve', 'kerf_mm' => ['x'], 'trim_mm' => 12.5]);
        Assert::same(12000, $request->stockLenMm);
        Assert::same(5, $request->kerfMm);
        Assert::same(20, $request->trimMm);
    },

    'out-of-range settings are refused with a catalogue code' => static function (): void {
        $cases = [
            'stock too short' => [999, 5, 20, 1000],
            'stock too long' => [30001, 5, 20, 1000],
            'negative kerf' => [12000, -1, 20, 1000],
            'kerf too wide' => [12000, 51, 20, 1000],
            'trim too wide' => [12000, 5, 501, 1000],
            'trim eats the bar' => [1000, 5, 500, 100],
            'offcut longer than half a bar' => [12000, 5, 20, 6001],
        ];

        foreach ($cases as $label => [$stock, $kerf, $trim, $offcut]) {
            $thrown = Assert::throws(
                static fn () => JobRequest::checked($stock, $kerf, $trim, $offcut),
                $label . ' should be refused'
            );
            Assert::same(ImportException::class, $thrown::class, $label);
            Assert::same('E2005', $thrown->errorCode, $label);
            Assert::true($thrown->detail !== '', $label . ' needs a detail line');
        }
    },

    'a six metre bar and a fifteen metre bar are both valid' => static function (): void {
        Assert::same(6000, JobRequest::checked(6000, 0, 0, 0)->stockLenMm);
        Assert::same(15000, JobRequest::checked(15000, 50, 500, 5000)->stockLenMm);
    },

    'toArray mirrors the job contract field names' => static function (): void {
        Assert::same(
            [
                'stock_len_mm' => 9000,
                'kerf_mm' => 5,
                'trim_mm' => 20,
                'min_reusable_offcut_mm' => 1000,
            ],
            JobRequest::checked(9000, 5, 20, 1000)->toArray()
        );
    },
];
