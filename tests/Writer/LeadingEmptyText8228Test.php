<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\TestCase;

final class LeadingEmptyText8228Test extends TestCase
{
    public function testTheEmptyTextLeafKeepsItsLineAndOwnsTheLoss(): void
    {
        $result = Writer::writeBlocksWithDiagnostics([
            ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => '']]],
            ['type' => 'paragraph', 'children' => [['type' => 'code', 'value' => 'x']]],
        ]);

        self::assertSame("\n\n\n`x`\n", $result->source);
        self::assertSame(
            ['structure-unspellable /children/0/children/0'],
            array_map(static fn ($entry): string => $entry->code->value . ' ' . $entry->path, $result->diagnostics),
        );
    }

    public function testAnEmptyTextParagraphAfterContentKeepsItsOrdinaryGap(): void
    {
        $result = Writer::writeBlocksWithDiagnostics([
            ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'lead']]],
            ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => '']]],
            ['type' => 'paragraph', 'children' => [['type' => 'code', 'value' => 'x']]],
        ]);

        self::assertSame("lead\n\n\n\n`x`\n", $result->source);
        self::assertSame(
            ['structure-unspellable /children/1/children/0'],
            array_map(static fn ($entry): string => $entry->code->value . ' ' . $entry->path, $result->diagnostics),
        );
    }
}
