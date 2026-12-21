<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class LiteralCaretRoundTripTest extends TestCase
{
    public function testCaretInsideLiteralPipeTextStaysBare(): void
    {
        $first = Carve::formatWithDiagnostics("> - x\n- | ^ |");
        self::assertSame("> - x\n>   \\- \\| ^ |\n", $first->source);
        self::assertSame([], $first->diagnostics);

        $second = Carve::formatWithDiagnostics($first->source);
        self::assertSame($first->source, $second->source);
        self::assertSame([], $second->diagnostics);
    }
}
