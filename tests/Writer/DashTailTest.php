<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class DashTailTest extends TestCase
{
    public function testRegroupingDashesLeavesFollowingPunctuationAlone(): void
    {
        foreach (['x -------\-!', 'x -------\-a---\-!', '/x -------\-!/ q', '> - x -------\-?'] as $line) {
            $source = $line . "\n";
            self::assertSame($source, Carve::format($source));
            self::assertSame($source, Carve::write(Carve::parse($source)));
        }
    }
}
