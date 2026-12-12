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
        ];
    }

    #[DataProvider('cases')]
    public function testFenceEndsWithQuote(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
