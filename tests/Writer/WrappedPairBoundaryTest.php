<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class WrappedPairBoundaryTest extends TestCase
{
    public function testFirstFragmentUsesThePrecedingInlineBoundary(): void
    {
        foreach (['#d', '@name'] as $name) {
            $expected = "| {$name}\\=k= |\n+ b |\n";
            self::assertSame($expected, Carve::format("|{$name}=k=|\n+b|"));
            self::assertSame($expected, Carve::format($expected));
        }
    }
}
