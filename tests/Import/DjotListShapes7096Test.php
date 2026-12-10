<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve-php#7096: heading items, fences in nested items, `+` lines after a table, indented heading lines and list
// spacing, as djot.js 0.3.2 reads them.
final class DjotListShapes7096Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'shape 1: a heading item ends its list at an unindented line' => [
                "a) # h\n 1) | a |\nm\n  1) x\n",
                "a) = h\n\n   1) | a |\n\nm\n1) x\n",
            ],
            'shape 2: blank lines inside a fence in a nested item' => [
                "- > q\n   1. ~~~\n\n\n  * ```\n| a |\n- m\n",
                "- > q\n\n  . ```\n\n\n    ```\n\n  - ```\n    ```\n\n| a |\n\n- m\n",
            ],
            'shape 3: tab-indented item after a quote in an item' => [
                "- > q\n  a\n\t+ ***\n\n  10. d\n",
                "- > q\n  > a\n\n  - ***\n\n    {start=10}\n    . d\n",
            ],
            'blank lines in a fence after a quote in an item' => [
                "- > q\n  ```\n\n\n  x\n",
                "- > q\n\n  ```\n\n\n  x\n  ```\n",
            ],
            'a plus line after a table row opens a list item' => [
                "| a |\n+ | b |\n",
                "| a |\n\n- | b |\n",
            ],
            'a plus line under a table in an item' => [
                "- | a |\n + | b |\n",
                "- | a |\n\n  - | b |\n",
            ],
            'an indented heading line of the same level continues the heading' => [
                "- # h\n      # h\n",
                "- = h\n    h\n",
            ],
            'an indented heading line of another level opens a heading' => [
                "# h\n      ## x\n",
                "= h\n\n== x\n",
            ],
            'a deeper heading line of another level after a continued heading opens a heading' => [
                "## h\n  ## x\n     # - - -\n",
                "== h\n   x\n\n= - - -\n",
            ],
            'a break-shaped item after a blank keeps the list tight' => [
                "- a\n\n- - -\n",
                "- a\n- - - %%\n",
            ],
            'an empty item opening a list on the next line keeps the list tight' => [
                "1. t\n\n2. \n   1. x\n",
                ". t\n. 1. x\n",
            ],
            'an empty item followed by text after a blank is loose' => [
                "1. t\n\n2. \n   x\n",
                ". t\n\n. x\n",
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testMatchesDjotJs(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
