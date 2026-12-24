<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088, C2-W-092 (markup-carve/carve#8727): each line of a missing node that would end it takes a backslash, also
 * behind another one.
 */
final class ContentLines8727Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function inputs(): iterable
    {
        yield 'a colon fence behind a code fence' => [
            "<h2><span class=k>a\n```\n::: d</span></h2>",
            "== [a\n   \\```\n   \\::: d]{.k}\n",
        ];

        yield 'list markers in an item' => [
            "<ul><li><h3><span class=k>a\n1. r\n1. r</span></h3></li></ul>",
            "- === [a\n      1\\. r\n      1\\. r]{.k}\n",
        ];

        yield 'table rows around a line that opens nothing there' => [
            "<h2><span class=k>a\n# h\n| x |\n1. r\n| x |</span></h2>",
            "== [a\n   # h\n   \\| x |\n   1. r\n   \\| x |]{.k}\n",
        ];

        yield 'a term' => [
            "<dl><dt><span class=k>a\n```\n::: d</span></dt><dd>d</dd></dl>",
            ":: [a\n   \\```\n   \\::: d]{.k}\n: d\n",
        ];

        yield 'a line comment in a nested node' => [
            "<h2><span class=k>x <b>a\n```\n%% c</b></span></h2>",
            "== [x *a\n   \\```\n   \\%% c*]{.k}\n",
        ];
    }

    #[DataProvider('inputs')]
    public function testEachLineThatEndsTheNodeTakesItsBackslash(string $html, string $source): void
    {
        $result = Carve::importDocument($html, ...Opts::import(['from' => 'html']));

        self::assertSame($source, $result->source);
        $codes = array_map(static fn ($diagnostic): string => $diagnostic->code->value, $result->diagnostics);
        self::assertSame([], array_values(array_filter($codes, static fn (string $code): bool => str_ends_with($code, '-unspellable'))));
        self::assertSame($source, Carve::format($source));
    }
}
