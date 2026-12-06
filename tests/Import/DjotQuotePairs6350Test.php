<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotQuotePairs6350Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'forced opener' => ['x{"a"y', "x“a“y\n"],
            'adjacent quotes' => ['x""y', "x““y\n"],
            'plain pair' => ['x"a"y', "x“a”y\n"],
            'forced closer' => ['x"a"}y', "x“a”y\n"],
            'separate links' => ['x[a"b](u)[a"b](u)', "x[a“b](u)[a“b](u)\n"],
        ];
    }

    #[DataProvider('cases')]
    public function testQuotePairsFollowDjot(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
