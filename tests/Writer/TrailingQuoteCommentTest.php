<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\TestCase;

final class TrailingQuoteCommentTest extends TestCase
{
    public function testCommentAfterClosedQuoteKeepsListOutsideFootnote7643(): void
    {
        $source = "[^n]: x\n\n- ::: >\n  :::\n  %% x\n---a\n^ x";
        $result = Carve::formatWithDiagnostics($source);

        self::assertSame([], $result->codes());
        self::assertSame("[^n]: x\n\n- ::: >\n  :::\n  %% x\n---a\n\\^ x\n", $result->source);
        self::assertSame($result->source, Carve::format($result->source));
        self::assertSame(Carve::render($source), Carve::render($result->source));
    }
}
