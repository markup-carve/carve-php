<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * djot.js reads an attribute group as a block of its own, also while it is open, so no lazy line continues it.
 */
final class DjotLazyAttributeGroup7806Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function documents(): iterable
    {
        yield 'item' => ["- {.a\nb=1}\n", "- \\{.a\n\nb=1}\n"];
        yield 'comment in an item' => ["- {% a\nb %}\n", "- {% a\n\nb %}\n"];
        yield 'nested item' => ["- - {.a\nb=1}\n", "- - \\{.a\n\nb=1}\n"];
        yield 'later paragraph of an item' => ["- p\n\n  {.a\nb=1}\n", "- p\n\n  \\{.a\n\nb=1}\n"];
        yield 'item before another' => ["- {.a\nb=1}\n- z\n", "- \\{.a\n\nb=1}\n- z\n"];
        yield 'quote in an item' => ["- > {.a\nb=1}\n", "- > \\{.a\n\nb=1}\n"];
        yield 'item in a quote' => ["> - {.a\n> b=1}\n", "> - \\{.a\n>\n> b=1}\n"];
        yield 'note' => ["[^n]: {.a\nb=1}\n\nx[^n]\n", "[^n]: \\{.a\n\nb=1}\n\nx[^n]\n"];
        yield 'note in an item' => ["- [^n]: {.a\nb=1}\n", "- %%\n\n[^n]: \\{.a\n\nb=1}\n"];
        yield 'note in a quote' => ["> [^n]: {.a\nb=1}\n", ">\n\n[^n]: \\{.a\n\nb=1}\n"];
        yield 'term' => [": {.a\nb=1}\n", ":: {.a\n: %%\n\nb=1}\n"];
        yield 'description' => [": t\n\n  {.a\nb=1}\n", ":: t\n: \\{.a\n\nb=1}\n"];

        yield 'a line that breaks the group makes a paragraph' => ["- {.a\n    b!\nc\n", "- \\{.a\n  b!\n  c\n"];
        yield 'text below text stays lazy' => ["- a\n  {.a\nb\n", "- a\n  \\{.a\n  b\n"];
        yield 'no item below open text' => ["x\n1. {% a\nb\n", "x\n1. {% a\nb\n"];
    }

    #[DataProvider('documents')]
    public function testSource(string $djot, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($djot, ...Opts::import(['from' => 'djot']))->source);
    }
}
