<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Test\Support\WrittenAs;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088, C2-W-092 (markup-carve/carve#8727): each line of a missing node that would end it takes a backslash, also
 * behind another one.
 */
final class ContentLines8727Test extends TestCase
{
    /**
     * @return iterable<string, array{0: string, 1: string, 2?: string}>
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
            // The exact source: `WrittenAs` takes the line `1. r` for a list item that needs no repair.
            "== [a\n   \\# h\n   \\| x \\|\n   1\\. r\n   \\| x \\|]{.k}\n",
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
    public function testEachLineThatEndsTheNodeTakesItsBackslash(string $html, string $source, ?string $imported = null): void
    {
        $result = Carve::importDocument($html, ...Opts::import(['from' => 'html']));

        WrittenAs::assert($imported ?? $source, $result->source);
        self::assertSame($result->source, Carve::format($result->source));
        $codes = array_map(static fn ($diagnostic): string => $diagnostic->code->value, $result->diagnostics);
        self::assertSame([], array_values(array_filter($codes, static fn (string $code): bool => str_ends_with($code, '-unspellable'))));
        self::assertSame($source, Carve::format($source));
    }

    /**
     * @return iterable<string, array{0: string, 1: string, 2?: string}>
     */
    public static function wholeLines(): iterable
    {
        yield 'the row ends behind the span' => ["<h2><span class=k>a\n| x |</span> |</h2>", "== [a\n   \\| x |]{.k} |\n"];

        yield 'the row ends behind two nodes' => [
            "<h2><b><span class=k>a\n| x |</span></b> |</h2>",
            "== *[a\n   \\| x |]{.k}* |\n",
            "== {*[a\n   \\| x |]{.k}*} |\n",
        ];

        yield 'a row behind a code fence' => [
            "<h2><span class=k>a\n```\n| x |</span> |</h2>",
            "== [a\n   \\```\n   \\| x |]{.k} |\n",
        ];

        yield 'a break line that goes on' => [
            "<h2><span class=k>a\n| x |\n***<br>b</span></h2>",
            "== [a\n   \\| x |\n   ***\\\n   b]{.k}\n",
        ];
    }

    #[DataProvider('wholeLines')]
    public function testReadsTheWholeLine(string $html, string $source, ?string $imported = null): void
    {
        $this->testEachLineThatEndsTheNodeTakesItsBackslash($html, $source, $imported);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function bareLines(): iterable
    {
        yield 'the closer behind it' => ["== [a\n   \\| x |\n   ***]{.k}\n"];
        yield 'the closers of two nodes behind it' => ["== [x /a\n   \\| x |\n   ***/]{.k}\n"];
        yield 'the fence around it' => ["- ::: note\n  == [a\n     1. r\n     \\| x |\n     b]{.k}\n  :::\n"];
    }

    #[DataProvider('bareLines')]
    public function testLeavesALineBareThatOpensNoBlock(string $source): void
    {
        self::assertSame($source, Carve::format($source));
    }
}
