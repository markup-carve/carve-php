<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Block boundaries read as in djot.js 0.3.2, with version 0.1.39 of the Djot library.
 */
final class DjotParser8040Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function cases(): iterable
    {
        yield 'a line after a fence in a quote is no lazy line' => [
            "> # h\n> ~~~\noutside\n",
            "> = h\n>\n> ```\n> ```\n\noutside\n",
        ];

        yield 'an open attribute group ends a heading' => ["# h\n{.c\nx\n", "= h\n\n\\{.c\nx\n"];
        yield 'a tab separates a heading marker' => ["#\tH\n", "= H\n"];
        yield 'a group above a heading in a definition' => [": {.c}\n  # h\n", ":: %%\n: {.c}\n  = h\n"];
        yield 'a group above a list in a definition' => [": {.c}\n  - x\n", ":: %%\n: {.c}\n  - x\n"];
        yield 'a group above a block in a later definition' => [
            ": a\n\n  b\n: {.c}\n  # h\n",
            ":: a\n: b\n:: %%\n: {.c}\n  = h\n",
        ];

        yield 'a line that an empty note does not hold' => ["x[^n]\n\n :\n  [^n]:\n\ty\n", "x[^n]\n\n:: %%\n: %%\n\ny\n\n[^n]: %%\n"];
    }

    #[DataProvider('cases')]
    public function testDjotReading(string $input, string $expected): void
    {
        self::assertSame($expected, self::import($input));
    }

    public function testLongFenceCloses(): void
    {
        $fence = str_repeat('`', 70000);

        self::assertSame("```\ncode\n```\n\nafter\n", self::import($fence . "\ncode\n" . $fence . "\nafter\n"));
    }

    private static function import(string $input): string
    {
        return Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source;
    }
}
