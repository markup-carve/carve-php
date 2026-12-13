<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotWrappedMarkerAttributes6529Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function cases(): iterable
    {
        yield 'bullet' => ["- {.a\n   k=v}\n  p\n", "- {.a k=v}\n  p\n"];
        yield 'id and class' => ["- {#id\n   .c}\n  p\n", "- {#id .c}\n  p\n"];
        yield 'ordered' => ["10. {.a\n     k=v}\n    p\n", "{start=10}\n. {.a k=v}\n  p\n"];
        yield 'quote' => ["> - {.a\n>    k=v}\n>   p\n", "> - {.a k=v}\n>   p\n"];

        yield 'quoted value across a space run' => [
            "- {k=\"foo  \n   bar\"}\n  p\n",
            "- {k=\"foo bar\"}\n  p\n",
        ];
    }

    #[DataProvider('cases')]
    public function testWrappedGroupBesideMarker(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
