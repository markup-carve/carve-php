<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class DashRescueTest extends TestCase
{
    public function testSuppliedTreesKeepTheLiteralBetweenRuns(): void
    {
        foreach (['x --------------\----', 'x --------------\---\-'] as $line) {
            $source = $line . "\n";
            self::assertSame($source, Carve::write(Carve::parse($source)));
            self::assertSame($source, Carve::format($source));
        }
    }

    public function testPunctuationBetweenRunsKeepsTheSpanForm(): void
    {
        $source = '/x --------------\- !--------\-/ q' . "\n";
        $expected = '{/x --------------\- !--------\-/} q' . "\n";
        self::assertSame($expected, Carve::write(Carve::parse($source)));
        self::assertSame($expected, Carve::format($source));
    }
}
