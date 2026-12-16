<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class DefinitionParagraphRepairTest extends TestCase
{
    public function testTheBareGroupDecidesAllTheParagraphEscapes(): void
    {
        $source = "  [^1]: - a\n - x\n";
        $expected = "[^1]\\: - a\n\\- x\n";
        self::assertSame($expected, Carve::format($source));
        self::assertSame($expected, Carve::format($expected));
        self::assertSame($expected, Carve::write(Carve::parse($source)));
        self::assertSame("[^1]\\: a\n- x\n", Carve::format("  [^1]: a\n - x\n"));
    }
}
