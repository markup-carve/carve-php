<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve-php#7111: djot.js measures indentation from the line start, quote markers included, and a blank line inside a
// fence is code, as djot.js 0.3.2 reads them.
final class DjotQuoteFenceShapes7111Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'shape 1: an indented quote marker inside a fence in a quote is code' => [
                "> ~~~\n      > q\n",
                "> ```\n>     > q\n> ```\n",
            ],
            'shape 2: a blank line in an unclosed fence after a heading item spaces no items' => [
                "2. # h\n   ~~~\n\n1. x\n",
                "{start=2}\n. = h\n\n  ```\n\n  ```\n. x\n",
            ],
            'blank lines in an unclosed fence after a quote item space no items' => [
                "2. > q\n   ```\n\n\n2. x\n",
                "{start=2}\n. > q\n\n  ```\n\n\n  ```\n. x\n",
            ],
            'quote markers right of the fence column stay code, tab included' => [
                "> ```\n    \t> - - -\n> # h\n   > ~~~\n",
                "> ```\n>   \t> - - -\n> # h\n>  > ~~~\n> ```\n",
            ],
            'white space before a quote marker deepens the item content after it' => [
                "- a\n> + | b |\n      > > q\n",
                "- a\n\n> - | b |\n>\n>   > q\n",
            ],
            'a quote marker left of the opener ends the item' => [
                "   > - a\n >   [^n]: x\n",
                "> - a\n\n[^n]: x\n",
            ],
            'a quote line right of a later item continues that item' => [
                "   >  {.c}\n>\t- a\n  >  ~~~\n",
                "> {.c}\n> - a\n>   ~~~\n",
            ],
            'a fence left of a definition closes it and its blank line is code' => [
                "1. \n  : | a |\n    : x\n  ~~~\n\n2. n\n",
                ". :: %%\n  : | a |\n\n    :: x\n    : %%\n\n  ```\n\n  ```\n. n\n",
            ],
            'a fence opened in a nested item paragraph is text, so the blank still spaces the list' => [
                "2. - a\n      ~~~\n  > ~~~\n    # h\n # h\n\n\n1. x\n",
                "{start=2}\n. - a\n    ~~~\n\n  > ```\n  > ```\n\n  = h\n    h\n\n. x\n",
            ],
            'a blank line after the list still leaves it tight' => [
                "2. # h\n   ~~~\n\n1. x\n\npara\n",
                "{start=2}\n. = h\n\n  ```\n\n  ```\n. x\n\npara\n",
            ],
            'a lazy line after a quote item stays in the item' => [
                "> - a\nb\n",
                "> - a\n>   b\n",
            ],
            'a fence opened on an indented opener left of a later marker gives that marker back' => [
                "  > ```\n    > b\n> c\n",
                "> ```\n> > b\n> c\n> ```\n",
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testMatchesDjotJs(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
