<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Any `[list=…]` value makes an ordered list (C2-T-077), as carve-js does; only a number sets its start.
 */
final class BbcodeListValueTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function lists(): iterable
    {
        yield 'word' => ['[list=foo][*]a[/list]', ". a\n"];
        yield 'space' => ['[list= ][*]a[/list]', ". a\n"];
        yield 'quoted' => ['[list="x"][*]a[/list]', ". a\n"];
        yield 'negative' => ['[list=-3][*]a[/list]', ". a\n"];
        yield 'one' => ['[list=1][*]a[/list]', ". a\n"];
        yield 'start' => ['[list=05][*]a[/list]', "{start=5}\n. a\n"];
        yield 'letter' => ['[list=a][*]a[/list]', "a. a\n"];
        yield 'empty' => ['[list=][*]a[/list]', "- a\n"];
        yield 'bare' => ['[list][*]a[/list]', "- a\n"];
    }

    #[DataProvider('lists')]
    public function testListValue(string $input, string $expected): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'bbcode']));
        $this->assertSame($expected, $result->source);
        $this->assertSame([], $result->diagnostics);
    }
}
