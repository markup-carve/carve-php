<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Test\Support\WriterTree;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\TestCase;

final class CodeLineBreak7991Test extends TestCase
{
    public function testOrderedLineInTopParagraphKeepsItsLineFeed(): void
    {
        $tree = [
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [

                    'type' => 'paragraph',
                    'children' => [
                        ['type' => 'text', 'value' => 'p '],
                        ['type' => 'code', 'value' => "x\n1. y"],
                    ],
                ],
            ],
        ];
        $result = Writer::writeWithDiagnostics(WriterTree::document($tree));

        self::assertSame("p `x\n1. y`\n", $result->source);
        self::assertSame([], $result->codes());
    }

    public function testOrderedLineInQuoteKeepsItsLineFeed(): void
    {
        $tree = [
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [
                    'type' => 'block_quote',
                    'children' => [
                        [
                            'type' => 'paragraph',
                            'children' => [
                                ['type' => 'text', 'value' => 'p '],
                                ['type' => 'code', 'value' => "x\n1. y"],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $result = Writer::writeWithDiagnostics(WriterTree::document($tree));

        self::assertSame("> p `x\n> 1. y`\n", $result->source);
        self::assertSame([], $result->codes());
    }

    public function testOrderedLineInsideCodeKeepsTheList(): void
    {
        $tree = [
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [
                    'type' => 'list',
                    'marker' => ['kind' => 'bullet', 'char' => '-'],
                    'spacing' => 'tight',
                    'children' => [
                        [
                            'type' => 'list_item',
                            'children' => [
                                [
                                    'type' => 'paragraph',
                                    'children' => [
                                        ['type' => 'text', 'value' => 'a'],
                                        ['type' => 'soft_break'],
                                        ['type' => 'text', 'value' => '1. '],
                                        ['type' => 'code', 'value' => "\n1. "],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $result = Writer::writeWithDiagnostics(WriterTree::document($tree));

        self::assertSame("- a\n  1\\. ` 1. `\n", $result->source);
        self::assertSame(['field-unspellable'], $result->codes());
        self::assertSame('/children/0/children/0/children/0/children/3/value', $result->diagnostics[0]->path);

        $tree['children'][0]['children'][0]['children'][0]['children'][3]['value'] = "x\nhello. y";
        $plainWord = Writer::writeWithDiagnostics(WriterTree::document($tree));
        self::assertSame("- a\n  1\\. `x\n  hello. y`\n", $plainWord->source);
        self::assertSame([], $plainWord->codes());

        $tree['children'][0]['children'][0]['children'][0]['children'][3]['value'] = "x\n2. y";
        $laterStart = Writer::writeWithDiagnostics(WriterTree::document($tree));
        self::assertSame("- a\n  1\\. `x\n  2. y`\n", $laterStart->source);
        self::assertSame([], $laterStart->codes());

        $tree['children'][0]['children'][0]['children'][0]['children'][3]['value'] = "first\nsecond\n%% x";
        $commentLine = Writer::writeWithDiagnostics(WriterTree::document($tree));
        self::assertSame("- a\n  1\\. `first\n  second %% x`\n", $commentLine->source);
        self::assertSame(['field-unspellable'], $commentLine->codes());
    }
}
