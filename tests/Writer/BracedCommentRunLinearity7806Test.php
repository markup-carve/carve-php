<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Linearity;
use PHPUnit\Framework\TestCase;

final class BracedCommentRunLinearity7806Test extends TestCase
{
    public function testARunOfBracedCommentsIsWrittenInLinearTime(): void
    {
        $small = Carve::parse(str_repeat('{%%}', 400) . "\n");
        $large = Carve::parse(str_repeat('{%%}', 400 * 16) . "\n");

        $excess = Linearity::excess(static fn () => Carve::write($small), static fn () => Carve::write($large), 16, 1);

        $this->assertLessThanOrEqual(Linearity::LIMIT, $excess);
    }
}
