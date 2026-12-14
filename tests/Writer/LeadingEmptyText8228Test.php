<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\TestCase;

final class LeadingEmptyText8228Test extends TestCase
{
    public function testAnEmptyDocumentStillFormatsWithoutALoss(): void
    {
        $result = Carve::formatWithDiagnostics('');

        self::assertSame("\n", $result->source);
        self::assertSame([], $result->diagnostics);
    }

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

    public function testAnEmptyHeadingStillReportsItsWrapper(): void
    {
        $result = Writer::writeBlocksWithDiagnostics([
            ['type' => 'heading', 'level' => 2, 'children' => [['type' => 'text', 'value' => '']]],
        ]);

        self::assertSame("\n", $result->source);
        self::assertSame(
            ['structure-unspellable /children/0'],
            array_map(static fn ($entry): string => $entry->code->value . ' ' . $entry->path, $result->diagnostics),
        );
    }

    public function testAnAttributedEmptyParagraphStillReportsItsWrapper(): void
    {
        $result = Writer::writeBlocksWithDiagnostics([
            ['type' => 'paragraph', 'attrs' => ['id' => 'a'], 'children' => [['type' => 'text', 'value' => '']]],
        ]);

        self::assertSame("\n", $result->source);
        self::assertSame(
            ['structure-unspellable /children/0'],
            array_map(static fn ($entry): string => $entry->code->value . ' ' . $entry->path, $result->diagnostics),
        );
    }

    public function testTheEmptyTextInsideAQuoteKeepsItsReadbackFieldLoss(): void
    {
        $result = Writer::writeBlocksWithDiagnostics([
            [
                'type' => 'block_quote',
                'children' => [
                    ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => '']]],
                    ['type' => 'paragraph', 'children' => [['type' => 'code', 'value' => 'x']]],
                ],
            ],
        ]);

        self::assertSame(">\n>\n> `x`\n", $result->source);
        self::assertSame(
            [
                'field-unspellable /children/0/children/0/children/0/value',
                'structure-unspellable /children/0/children/1/children/0',
            ],
            array_map(static fn ($entry): string => $entry->code->value . ' ' . $entry->path, $result->diagnostics),
        );
    }

    public function testEmptyParagraphsAroundContentKeepOnlyTheirOwnLosses(): void
    {
        $empty = ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => '']]];
        $real = ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'x']]];
        $result = Writer::writeBlocksWithDiagnostics([$empty, $real, $empty]);

        self::assertSame("\n\n\nx\n\n\n", $result->source);
        self::assertSame(
            [
                'structure-unspellable /children/0/children/0',
                'structure-unspellable /children/2/children/0',
            ],
            array_map(static fn ($entry): string => $entry->code->value . ' ' . $entry->path, $result->diagnostics),
        );
    }

    public function testEmptyParagraphAtEndOfLooseListKeepsItsLinesAndLeafLoss(): void
    {
        $result = Writer::writeBlocksWithDiagnostics([
            [
                'type' => 'list',
                'marker' => ['kind' => 'bullet', 'char' => '-'],
                'spacing' => 'loose',
                'children' => [
                    [

                        'type' => 'list_item',
                        'children' => [
                            ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'x']]],
                            ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => '']]],
                        ],
                    ],
                ],
            ],
        ]);

        self::assertSame("- x\n\n\n", $result->source);
        self::assertSame(
            [
                'field-unspellable /children/0/spacing',
                'structure-unspellable /children/0/children/0/children/1/children/0',
            ],
            array_map(static fn ($entry): string => $entry->code->value . ' ' . $entry->path, $result->diagnostics),
        );
    }
}
