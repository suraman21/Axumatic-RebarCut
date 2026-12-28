<?php

declare(strict_types=1);

use App\Support\Text;
use Tests\Assert;

return [
    'clean trims, strips control characters and caps length' => static function (): void {
        Assert::same('F1', Text::clean("  F1 \n", 10));
        Assert::same('ab', Text::clean("a\x00b", 10));
        Assert::same('abc', Text::clean('abcdef', 3));
        Assert::same('', Text::clean(null));
        Assert::same('', Text::clean(['array'], 10));
        Assert::same('1', Text::clean(1, 5));
    },

    'clean normalises windows newlines and non-breaking spaces' => static function (): void {
        Assert::same("a\nb", Text::clean("a\r\nb", 10));
        Assert::same('a b', Text::clean("a\u{00A0}b", 10));
    },

    'cut never splits a multi-byte character' => static function (): void {
        $text = 'Ø12 Ø16';
        $cut = Text::cut($text, 1);
        Assert::same(1, preg_match('//u', $cut), 'result must stay valid UTF-8');
        Assert::same('Ø', $cut);
    },

    'listOf returns defaults for non-lists and filters scalars' => static function (): void {
        // Scalars pass through untouched (config values may legitimately be
        // strings); only arrays and nulls are dropped.
        Assert::same([6, '8'], Text::listOf([6, '8', ['x'], null], [1]));
        Assert::same([1], Text::listOf('nope', [1]));
        Assert::same([], Text::listOf(null));
    },
];
