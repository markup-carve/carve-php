<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\TestCase;

final class WriterTicket6446Test extends TestCase
{
    public function testCodeSpanLineAtCapNeedsNoEscapeOrLoss(): void
    {
        $source = str_repeat('> ', 199) . "- *[x](u)\na `b0\n* c` d\n";
        $result = Writer::formatWithDiagnostics($source);

        self::assertSame([], $result->diagnostics);
        self::assertStringStartsWith(str_repeat('> ', 199) . '- *[x](u)', $result->source);
    }

    public function testNestedListFramesCountTowardBlockCap(): void
    {
        $source = str_repeat('> ', 194) . "- > - *[x](u)\na `b0\n- c` d\n";
        $result = Writer::formatWithDiagnostics($source);

        self::assertSame([], $result->diagnostics);
        self::assertStringContainsString('- c` d', $result->source);
    }

    public function testDefinitionListFrameCountsTowardBlockCap(): void
    {
        $quotes = str_repeat('> ', 197);
        $source = $quotes . ":: t\n" . $quotes . ": a `b\n- c` d\n";
        $result = Writer::formatWithDiagnostics($source);

        self::assertSame([], $result->diagnostics);
        self::assertStringContainsString('- c` d', $result->source);
    }
}
