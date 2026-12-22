<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\TestCase;

final class WriterTicket6445Test extends TestCase
{
    public function testLazyCodeSpanBelowTheCapKeepsItsSource(): void
    {
        $source = str_repeat('> ', 195) . "- *[x](u)\na `b0\n- c` d\n";
        $result = Writer::formatWithDiagnostics($source);

        self::assertSame([], $result->diagnostics);
        self::assertSame($source, $result->source);
    }
}
