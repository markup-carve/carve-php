<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Test\Support\WriterTree;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\TestCase;

final class CodeLineBreak7991Test extends TestCase
{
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
    }
}
