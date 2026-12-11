<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088: repeated text at a paired opener takes its written-content position during the kind rounds.
 */
final class CompareRange6787Test extends TestCase
{
    public function testTheRepeatedPairPrefixDoesNotSettleBeforeTheCaretRound(): void
    {
        $source = "{^\\{\\^\\{^^}{^{^{^^{^{^x^}^}^}^}^}^}\n";
        $expected = "{^\\{^\\{\\^^}{^{^{^^{^{^x^}^}^}^}^}^}\n";

        self::assertSame($expected, Carve::format($source));
        self::assertSame($expected, Carve::write(Carve::parse($source)));
        self::assertEquals(Carve::parse($source), Carve::parse($expected));
    }
}
