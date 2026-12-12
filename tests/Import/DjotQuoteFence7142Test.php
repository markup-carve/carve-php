<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Djot fences close with their quote when the next line lacks that quote's marker.
 */
final class DjotQuoteFence7142Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'code fence after list' => [
                "> > 1. a\n> > ~~~\n> x\n",
                "> > . a\n> >\n> > ```\n> > ```\n>\n> x\n",
            ],
            'div after list' => [
                "    > - a\n   >\t:::\nx\n",
                "> - a\n>\n> :::\n>\n> :::\n\nx\n",
            ],
            'bare outer quote after nested list fence' => [
                "      > * 10. > ```\n\t> >\n",
                "> - {start=10}\n>   . > ```\n>     > ```\n>\n> >\n",
            ],
            'unclosed quoted fence spaces sibling list items' => [
                "1) - # h\n   > ~~~\n\n1) x\n",
                "1) - = h\n\n   > ```\n   > ```\n\n2) x\n",
            ],
            'underindented list after definition stays with enclosing item' => [
                "1. : x\n : x\n\n  - x\n",
                ". :: x\n  : %%\n  :: x\n  : %%\n\n  - x\n",
            ],
            'ordinary fenced quote keeps next item tight' => [
                "1) - a\n    > ```\n\n1) x\n",
                "1) - a\n     >\n2) x\n",
            ],
            'raw fenced quote keeps next item tight' => [
                "1) - a\n    > ```=html\n\n1) x\n",
                "1) - a\n     > `=html`\n2) x\n",
            ],
            'list marker in an open quoted paragraph remains text' => [
                "> a\n> - b\n> ~~~\nx\n",
                "> a\n> - b\n> ~~~\n> x\n",
            ],
            'description owns its indented sublist' => [
                "- : x\n  : y\n\n   * x\n",
                "- :: x\n  : %%\n  :: y\n  : - x\n",
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testFenceEndsWithQuote(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
