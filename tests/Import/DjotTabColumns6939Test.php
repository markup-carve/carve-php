<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve-php#6939, carve#7836: djot.js 0.3.2 counts a leading tab as one column, also inside list items and notes.
final class DjotTabColumns6939Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'two tabs are not past the nested marker' => [
                "- a\n\n  - b\n\n\t\tc\n",
                "- a\n  - b\n\n  c\n",
            ],
            'tab before the nested marker' => [
                "- a\n\n\t- b\n\n  c\n",
                "- a\n  - b\n\n    c\n",
            ],
            'tab at the list column after a blank' => [
                " - li\n- n\n\n\tx\n",
                "- li\n- n\n\nx\n",
            ],
            'nested list in a quote' => [
                "> - a\n>\n> \t- b\n>\n> \t\tc\n",
                "> - a\n>   - b\n>\n>     c\n",
            ],
            'code in an item keeps its tab' => [
                "- a\n\n  ```\n  \treturn\n  ```\n",
                "- a\n\n  ```\n  \treturn\n  ```\n",
            ],
            'code under a tab fence keeps the tabs past the fence column' => [
                "- a\n\n\t```\n\t\tx\n\t```\n",
                "- a\n\n  ```\n  \tx\n  ```\n",
            ],
            'code with a blank line keeps its tabs' => [
                "- a\n\n  ```\n  \tx\n\n  \ty\n  ```\n",
                "- a\n\n  ```\n  \tx\n\n  \ty\n  ```\n",
            ],
            'raw block in an item keeps its tab' => [
                "- a\n\n\t``` =html\n\t\t<b>\n\t```\n",
                "- a\n\n  ```=html\n  \t<b>\n  ```\n",
            ],
            'note with a one-column list' => [
                "[^n]: a\n\n - b\n\n  c\n\nx[^n]\n",
                "[^n]: a\n\n  - b\n\n    c\n\nx[^n]\n",
            ],
            'note with tab-indented list' => [
                "[^n]: a\n\n\t- b\n\n\t\tc\n\nx[^n]\n",
                "[^n]: a\n\n  - b\n\n    c\n\nx[^n]\n",
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testImport(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
