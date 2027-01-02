<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Inline;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Linearity;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-122, C2-I-124: a `<` in prose reads no further than the first character that no autolink holds.
 */
final class LessThanSignsLinearityTest extends TestCase
{
    public function testParseIsLinear(): void
    {
        $small = self::source(2000);
        $large = self::source(16000);
        $excess = Linearity::excess(static fn () => Carve::parse($small), static fn () => Carve::parse($large), 8, 1);

        $this->assertLessThanOrEqual(Linearity::LIMIT, $excess);
    }

    private static function source(int $signs): string
    {
        return str_repeat('α < β < 1,', intdiv($signs, 2)) . "x > 0.\n";
    }
}
