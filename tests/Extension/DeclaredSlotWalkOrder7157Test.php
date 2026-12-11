<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Extension;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Extension\Details;
use MarkupCarve\Carve\Options;
use PHPUnit\Framework\TestCase;

final class DeclaredSlotWalkOrder7157Test extends TestCase
{
    public function testDecodedSlotsKeepTheirDeclaredWalkOrder(): void
    {
        $source = "::: details \"T x[^n]\"\nsee x[^n]\n:::\n\n[^n]: The note.\n";
        $options = new Options(extensions: [Details::bundle()]);
        $parsed = Carve::parse($source, $options);
        $expected = Carve::render($source, $options);

        self::assertStringContainsString('<summary>T x<a id="fnref1"', $expected);
        self::assertSame($expected, Carve::render($parsed, $options));
        self::assertSame($expected, Carve::render(Carve::decodeTree(Carve::encodeTree($parsed)), $options));
    }
}
