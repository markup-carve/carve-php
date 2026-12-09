<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

// carve-php#7018: djot.js 0.3.2 keeps the columns of a description's lines relative, also past a one-column line.
final class DjotDescriptionColumns7018Test extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function cases(): array
    {
        return [
            'one-column list with a deeper line' => [
                ": a\n\n - b\n\n  c\n",
                ":: a\n: - b\n\n    c\n",
            ],
            'tab-indented list with a deeper line' => [
                ": a\n\n\t- b\n\n\t\tc\n",
                ":: a\n: - b\n\n    c\n",
            ],
            'one-column quote' => [
                ": a\n\n > q\n  > r\n",
                ":: a\n: > q\n  > r\n",
            ],
            'only the description with a one-column line moves' => [
                ": a\n\n - b\n\n  c\n: d\n\n  - e\n\n  f\n",
                ":: a\n: - b\n\n    c\n:: d\n: - e\n\n  f\n",
            ],
            'description in a list item' => [
                "- li\n\n  : a\n\n   - b\n\n    c\n",
                "- li\n\n  :: a\n  : - b\n\n      c\n",
            ],
        ];
    }

    #[DataProvider('cases')]
    public function testImport(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
