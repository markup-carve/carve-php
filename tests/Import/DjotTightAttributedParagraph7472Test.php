<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotTightAttributedParagraph7472Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function tightLists(): iterable
    {
        yield 'a heading' => ["- # h\n  {.c}\n  p\n- n\n", "- = h\n\n  {.c}\n  p\n- n\n"];
        yield 'a code block' => ["- ```\n  x\n  ```\n  {.c}\n  p\n- n\n", "- ```\n  x\n  ```\n\n  {.c}\n  p\n- n\n"];
        yield 'a nested list' => ["- a\n\n  - li\n\n  {.c}\n  p\n- n\n", "- a\n  - li\n\n  {.c}\n  p\n- n\n"];
        yield 'a heading of an ordered item' => ["1. # h\n   {.c}\n   p\n2. n\n", ". = h\n\n  {.c}\n  p\n. n\n"];
        yield 'a heading of a task item' => ["- [ ] a\n- [x] # h\n  {.c}\n  p\n", "- [ ] a\n- [x] = h\n\n  {.c}\n  p\n"];
        yield 'a heading of a quoted item' => ["> - # h\n>   {.c}\n>   p\n> - n\n", "> - = h\n>\n>   {.c}\n>   p\n> - n\n"];
    }

    #[DataProvider('tightLists')]
    public function testAttributedParagraphKeepsTheListTight(string $input, string $expected): void
    {
        $result = Carve::importDocument($input, ...Opts::import(['from' => 'djot']));
        self::assertSame($expected, $result->source);
        self::assertSame([], $result->diagnostics);
    }

    public function testLooseListStaysLoose(): void
    {
        $source = "- = h\n\n  {.c}\n  p\n\n- n\n";
        self::assertSame($source, Carve::importDocument("- # h\n  {.c}\n  p\n\n- n\n", ...Opts::import(['from' => 'djot']))->source);
    }
}
