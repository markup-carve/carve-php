<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Import;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class HtmlRuby6344Test extends TestCase
{
    public function testEmphasisBeforeRubyUsesItsWrittenBaseAsTheRightNeighbor(): void
    {
        $result = Carve::importDocument('<p><em>e</em><ruby>a<rt>b</rt></ruby></p>');

        self::assertSame("{/e/}a(b)\n", $result->source);
        self::assertSame(
            ['structure-unspellable'],
            array_map(static fn ($diagnostic): string => $diagnostic->code->value, $result->diagnostics),
        );
        self::assertSame('<p><em>e</em>a(b)</p>', Carve::render($result->source));
    }

    public function testPairInsideRubySharesItsMarkBoundaryWithThePrecedingPair(): void
    {
        $result = Carve::importDocument('<p><em>e</em><ruby><em>a</em><rt>b</rt></ruby></p>');

        self::assertSame("{/e/}{/a/}(b)\n", $result->source);
        self::assertSame(
            ['structure-unspellable'],
            array_map(static fn ($diagnostic): string => $diagnostic->code->value, $result->diagnostics),
        );
        self::assertSame('<p><em>e</em><em>a</em>(b)</p>', Carve::render($result->source));
    }
}
