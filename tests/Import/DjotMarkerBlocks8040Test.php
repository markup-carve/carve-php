<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Import\ImportResult;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Blocks on a definition marker, quotes in task items and lazy lines, read as in djot.js 0.3.2.
 */
final class DjotMarkerBlocks8040Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function cases(): iterable
    {
        yield 'the later reference definition wins' => ["[go][x]\n\n: [x]: first\n  - [x]: second\n", "[go](second)\n\n:: %%\n: - %%\n"];
        yield 'the later note wins' => ["go[^x]\n\n: [^x]: first\n  - [^x]: second\n", "go[^x]\n\n:: %%\n: - %%\n\n[^x]: second\n"];
        yield 'a fence in the column of a bare marker is a sibling' => [
            "- :\n  ~~~=html\n  hello\n  ~~~\n",
            "- :: %%\n  : %%\n\n  ```=html\n  hello\n  ```\n",
        ];

        yield 'a raw block that a bare marker owns' => [
            "1. : x\n :\n   ~~~=html\n   code\n   ~~~\n",
            ". :: x\n  : %%\n  :: %%\n  : ```=html\n    code\n    ```\n",
        ];

        yield 'a group above a reference definition' => [":\n  {.c}\n  [link]: url\n\nx[link][]\n", ":: %%\n: %%\n\nx[link](url){.c}\n"];
        yield 'a note follows its definition list' => [": [^n]: note\n\nafter[^n]\n", ":: %%\n: %%\n\n[^n]: note\n\nafter[^n]\n"];
        yield 'paragraphs after a closed fence in a task quote' => [
            "- [ ]\n  > - ~~~\n  >   x\n  >   ~~~\n  >\n  > a\n  >\n  > b\n",
            "- [ ] > - ```\n  >   x\n  >   ```\n  >\n  > a\n  >\n  > b\n",
        ];

        yield 'a refused group in a list item' => ["- a\n{name}\n", "- a\n  {name}\n"];
        yield 'a refused group in a term' => [": a\n{name}\n", ":: a\n   {name}\n: %%\n"];
        yield 'a refused group in a description' => [": a\n\n  b\n{a b}\nz\n", ":: a\n: b\n  {a b}\n  z\n"];
        yield 'a group ends a list' => ["- a\n{.c}\nz\n", "- a\n\n{.c}\nz\n"];
        yield 'braces in a quoted value' => [": {k=\"{}\"}\n  # h\n", ":: %%\n: {k=\"{}\"}\n  = h\n"];
        yield 'a group over two lines' => [": {.a\n    .b}\n  # h\n", ":: %%\n: {.a .b}\n  = h\n"];
        yield 'a line after the term below a definition' => [": [x]: u\n  y\nz\n", ":: y\n   z\n: %%\n"];
        yield 'an empty quote in a marker note' => [": [^n]: >\ny\n", ":: %%\n: %%\n\n[^n]: >\n\ny\n"];
        yield 'terms in a task item' => ["- [ ] : a\n    : b\n", "- [ ] :: a\n      : %%\n      :: b\n      : %%\n"];
        yield 'a group between terms in a task item' => [
            "- [ ] : a\n    {.x}\n    : b\n",
            "- [ ] :: a\n      : %%\n\n\n\n  {.x}\n  :: b\n  : %%\n",
        ];

        yield 'a lazy line after a row in quote text' => ["> x\n> | c |\nlazy\n", "> x\n> \\| c |\n> lazy\n"];
        yield 'a lazy line after a row in note text' => ["a[^m]\n\n[^m]: x\n  | c |\npara\n", "a[^m]\n\n[^m]: x\n  \\| c |\n  para\n"];
        yield 'a quote marker before a group in code' => ["> ~~~\n  > {.d}\n> ~~~\n", "> ```\n> > {.d}\n> ```\n"];
        yield 'a quote marker before a refused group in code' => ["> ~~~\n  > {d}\n> ~~~\n", "> ```\n> > {d}\n> ```\n"];
        yield 'a quote marker alone in code' => ["> ~~~\n  >\n> ~~~\n", "> ```\n> >\n> ```\n"];
        yield 'a quote marker with blanks in code' => ["> ~~~\n   > \n> ~~~\n", "> ```\n>  > \n> ```\n"];
        yield 'a quote marker in an open fence' => ["> ~~~\n  >\n", "> ```\n> >\n> ```\n"];
        yield 'an indented quote marker before a definition' => ["> : a\n>\n  > : b\n", "> :: a\n> : :: b\n>   : %%\n"];
        yield 'an indented quote marker before a definition in an item' => [
            "- > : a\n  >\n    > : b\n",
            "- > :: a\n  > : :: b\n  >   : %%\n",
        ];

        yield 'a first quote marker that is indented' => ["  > : a\n>\n>   : b\n", "> :: a\n> : %%\n> :: b\n> : %%\n"];
        yield 'white space behind the text of an item' => ["- a\t \t \t \nb\n", "- a\n  b\n"];
        yield 'white space behind a term' => [": a\t \t \t \nb\n", ":: a\n   b\n: %%\n"];
        yield 'white space behind a marked line' => [": [x]: u\n  y\n- a\t \t \t \nb\n", ":: y\n: %%\n\n- a\n  b\n"];
    }

    #[DataProvider('cases')]
    public function testDjotReading(string $input, string $expected): void
    {
        self::assertSame($expected, self::import($input)->source);
    }

    public function testGroupWithoutBlockIsReported(): void
    {
        $result = self::import(":\n  {.c}\n");

        self::assertSame(":: %%\n: %%\n", $result->source);
        $codes = array_map(static fn (Diagnostic $loss): string => $loss->code->value, $result->diagnostics);
        self::assertSame(['import-attribute-dropped'], $codes);
    }

    /**
     * No white space behind the text of an item may read as the mark of a definition item.
     */
    public function testWhiteSpaceBehindItems(): void
    {
        $input = $expected = '';
        for ($length = 1; $length <= 9; $length++) {
            for ($number = 0; $number < 2 ** $length; $number++) {
                $input .= '- a' . strtr(sprintf('%0' . $length . 'b', $number), '01', " \t") . "\nb\n";
                $expected .= "- a\n  b\n";
            }
        }

        self::assertSame($expected . "\n:: %%\n: %%\n", self::import($input . "\n: [x]: u\n")->source);
    }

    private static function import(string $input): ImportResult
    {
        return Carve::importDocument($input, ...Opts::import(['from' => 'djot']));
    }
}
