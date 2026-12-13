<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DjotImageAltSource6594Test extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function images(): iterable
    {
        yield 'heading reference' => ["# T--x\n\n![T--x][]", "= T–x\n\n![T--x](#T-x)\n"];
        yield 'ellipsis' => ["# wait...\n\n![wait...][]", "= wait…\n\n![wait...](#wait)\n"];
        yield 'mixed dash spellings' => ["# a -- b – c\n\n![a -- b – c][]", "= a – b – c\n\n![a -- b – c](#a-b-c)\n"];
        yield 'nested label' => ['![*a--b*](/u)', "![a--b](/u)\n"];

        yield 'nested image with note' => [
            "![-- – ![x[^n]](v)](u)\n\n[^n]: Note\n",
            "![-- – x](u)\n\n[^n]: Note\n",
        ];

        yield 'empty heading id' => ["#\n\n{id=\"\"}\n# T\n\n[t][T]", "= T\n\n[t](#T)\n"];
    }

    #[DataProvider('images')]
    public function testImageAltKeepsAuthoredPunctuation(string $input, string $expected): void
    {
        self::assertSame($expected, Carve::importDocument($input, ...Opts::import(['from' => 'djot']))->source);
    }
}
