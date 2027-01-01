<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088, C2-W-117, C2-W-124: in a write with a loss every text that has a spelling keeps its escape, and each loss is
 * reported once, at the node or field that does not read back.
 */
final class GeneratedLosses7806Test extends TestCase
{
    /**
     * @param array<array<string, mixed>> $blocks
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('trees')]
    public function testWritesTheTextAndReportsTheLoss(array $blocks, string $source, array $losses): void
    {
        $tree = Carve::decodeTree((string)json_encode(['type' => 'document', 'astVersion' => '3.0', 'children' => $blocks]));
        $written = Carve::writeWithDiagnostics($tree);

        $this->assertSame($source, $written->source);
        $this->assertSame($losses, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $written->diagnostics,
        ));
    }

    /**
     * @return iterable<string, array{array<array<string, mixed>>, string, array<string>}>
     */
    public static function trees(): iterable
    {
        yield 'small caps with two empty texts' => [
            [
                [
                    'type' => 'paragraph',
                    'children' => [
                        [
                            'type' => 'small_caps',
                            'children' => [['type' => 'text', 'value' => ''], ['type' => 'text', 'value' => '']],
                        ],
                        ['type' => 'strong', 'children' => [['type' => 'text', 'value' => 'x']]],
                    ],
                ],
            ],
            "*x*\n",
            ['structure-unspellable /children/0/children/0'],
        ];

        yield 'paragraph between two that write nothing' => [
            [
                [
                    'type' => 'block_quote',
                    'children' => [
                        ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'z']]],
                        ['type' => 'paragraph', 'children' => [['type' => 'strong', 'children' => []]]],
                        ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'y']]],
                        ['type' => 'paragraph', 'children' => [['type' => 'strong', 'children' => []]]],
                        [
                            'type' => 'block_quote',
                            'children' => [['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'z']]]],
                        ],
                    ],
                ],
            ],
            "> z\n>\n>\n>\n> y\n>\n>\n>\n> > z\n",
            [
                'structure-unspellable /children/0/children/1/children/0',
                'structure-unspellable /children/0/children/3/children/0',
            ],
        ];

        yield 'code span behind another span' => [
            [
                [
                    'type' => 'line_block',
                    'children' => [
                        [
                            'type' => 'line',
                            'children' => [
                                [
                                    'type' => 'underline',
                                    'children' => [
                                        ['type' => 'math', 'display' => false, 'value' => 'c d'],
                                        ['type' => 'code', 'value' => "c\n\nd"],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            "::: |\n{_\$`c d``c  d`_}\n:::\n",
            [
                'field-unspellable /children/0/children/0/children/0/children/0/value',
                'structure-unspellable /children/0/children/0/children/0/children/1',
            ],
        ];

        yield 'break that ends its block behind one that reads as nothing' => [
            [
                ['type' => 'paragraph', 'children' => [['type' => 'soft_break']]],
                [
                    'type' => 'paragraph',
                    'children' => [['type' => 'text', 'value' => "[z](u)\r"], ['type' => 'soft_break']],
                ],
            ],
            "\n\n\n\\[z](u)\r\n",
            [
                'structure-unspellable /children/0/children/0',
                'field-unspellable /children/1/children/0/value',
                'structure-unspellable /children/1/children/1',
            ],
        ];

        yield 'metadata of an empty text in a heading' => [
            [
                [
                    'type' => 'heading',
                    'level' => 2,
                    'children' => [
                        ['type' => 'text', 'value' => '', 'metadata' => ['title' => [['type' => 'text', 'value' => 'q']]]],
                        ['type' => 'text', 'value' => 'a'],
                    ],
                ],
            ],
            "== a\n",
            ['field-unspellable /children/0/children/0/metadata'],
        ];

        yield 'paragraph behind a lost extension and a line comment' => [
            [
                [
                    'type' => 'paragraph',
                    'children' => [
                        ['type' => 'text', 'value' => 'a'],
                        ['type' => 'comment', 'form' => 'line', 'value' => 'x'],
                        [
                            'type' => 'inline_extension',
                            'name' => 'kbd',
                            'children' => [['type' => 'comment', 'form' => 'line', 'value' => 'y']],
                        ],
                    ],
                ],
                [
                    'type' => 'paragraph',
                    'children' => [
                        ['type' => 'text', 'value' => 'a'],
                        ['type' => 'comment', 'form' => 'line', 'value' => 'c'],
                        ['type' => 'code', 'value' => 'c'],
                    ],
                ],
            ],
            "a %% x:kbd[ %% y]\n\na %% c`c`\n",
            [
                'field-unspellable /children/0/children/1/value',
                'structure-unspellable /children/0/children/2',
                'structure-unspellable /children/0/children/2/children/0',
                'field-unspellable /children/1/children/1/value',
                'structure-unspellable /children/1/children/2',
            ],
        ];

        yield 'CR LF in an autolink' => [
            [
                [
                    'type' => 'paragraph',
                    'children' => [['type' => 'text', 'value' => 'p '], ['type' => 'autolink', 'href' => "https://a.b/\r\nc"]],
                ],
            ],
            "p <https://a.b/\r\nc>\n",
            ['structure-unspellable /children/0/children/1'],
        ];

        yield 'CR LF in a symbol' => [
            [
                [
                    'type' => 'paragraph',
                    'children' => [['type' => 'text', 'value' => 'p '], ['type' => 'symbol', 'name' => "a\r\nb"]],
                ],
            ],
            "p :a\r\nb:\n",
            ['structure-unspellable /children/0/children/1'],
        ];

        yield 'blank behind a left-out comment' => [
            [
                [
                    'type' => 'block_quote',
                    'children' => [
                        [
                            'type' => 'line_block',
                            'children' => [
                                [
                                    'type' => 'line',
                                    'children' => [
                                        ['type' => 'text', 'value' => 'c', 'lang' => 'de'],
                                        ['type' => 'comment', 'form' => 'line', 'value' => 'x'],
                                        ['type' => 'text', 'value' => ' '],
                                        ['type' => 'hard_break'],
                                        ['type' => 'comment', 'form' => 'line', 'value' => 'y'],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            "> ::: |\n> c \\\n%% y\n> :::\n",
            [
                'field-unspellable /children/0/children/0/children/0/children/0/lang',
                'structure-unspellable /children/0/children/0/children/0/children/1',
            ],
        ];
    }
}
