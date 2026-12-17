<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class CaretHardBreakTest extends TestCase
{
    public function testHardBreakCountsAsContentAfterTextCaret(): void
    {
        foreach (['', "\n", "\nb\n"] as $tail) {
            $expected = '\\^ \\' . ($tail === '' ? "\n" : $tail);
            self::assertSame($expected, Carve::format('^ \\' . $tail));
            self::assertSame($expected, Carve::format($expected));
        }
    }
}
