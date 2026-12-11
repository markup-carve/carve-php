<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\TestCase;

final class WriterTicket6445Test extends TestCase
{
    public function testRefusedCodeSpanReportsAdjacentStructuralLossAtCap(): void
    {
        $source = str_repeat('> ', 195) . "- *[x](u)\na `b0\n- c` d\n";
        $result = Writer::formatWithDiagnostics($source);

        self::assertSame(
            ['structure-unspellable', 'field-unspellable'],
            array_map(static fn ($entry): string => $entry->code->value, $result->diagnostics),
        );
        self::assertStringContainsString('- c` d', $result->source);
    }
}
