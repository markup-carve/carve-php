<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class WriterReadbackContextTest extends TestCase
{
    public function testLazyCodeInQuotedItem7568(): void
    {
        $result = Carve::formatWithDiagnostics("> - `\n- `");
        self::assertSame([], $result->codes());
        self::assertSame("> - `\n- `\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testLazyCodeInFootnote7568(): void
    {
        $result = Carve::formatWithDiagnostics("[^x]: x\n- ```\n- ```");
        self::assertSame([], $result->codes());
        self::assertSame("[^x]: x\n- ```\n- ```\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }

    public function testParenthesesAfterNote7597(): void
    {
        $result = Carve::formatWithDiagnostics('^[\\[]()');
        self::assertSame([], $result->codes());
        self::assertSame("^[\\[]()\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
    }
}
