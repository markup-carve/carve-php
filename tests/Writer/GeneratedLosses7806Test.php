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
        $comment = ['type' => 'comment', 'form' => 'braced', 'value' => '%}'];
        $value = 'field-unspellable /children/0/children/0/value';

        yield 'code behind a comment that ends early, in front of a break' => [
            [
                [
                    'type' => 'paragraph',
                    'children' => [
                        $comment,
                        ['type' => 'code', 'value' => 'x'],
                        ['type' => 'soft_break'],
                        ['type' => 'text', 'value' => 'y'],
                    ],
                ],
            ],
            "{% %} %}`x`\ny\n",
            [$value],
        ];

        $cell = '/children/0/children/0/children/0/children/0/children/0/children/1';
        $row = static fn (string $before, array $node): array => [
            [
                'type' => 'table',
                'columns' => [['type' => 'table_column'], ['type' => 'table_column']],
                'children' => [
                    [

                        'type' => 'table_body',
                        'children' => [
                            [

                                'type' => 'table_row',
                                'children' => array_map(
                                    static fn (array $content): array => [
                                        'type' => 'table_cell',
                                        'header' => false,
                                        'children' => [['type' => 'cell_paragraph', 'children' => $content]],
                                    ],
                                    [
                                        [['type' => 'text', 'value' => $before], $node, ['type' => 'text', 'value' => ' y']],
                                        [['type' => 'text', 'value' => 'w']],
                                    ],
                                ),
                            ],
                        ],
                    ],
                ],
            ],
        ];

        yield 'a tag with a pipe keeps its row and the name in front of the pipe' => [
            $row('x ', ['type' => 'tag', 'name' => 'a|b']), "| x #a y | w |\n", ['field-unspellable ' . $cell . '/name'],
        ];

        yield 'a mention with a pipe behind a hyphen' => [
            $row('x ', ['type' => 'mention', 'kind' => 'user', 'target' => 'a-|b']),
            "| x @a y | w |\n", ['field-unspellable ' . $cell . '/target'],
        ];

        yield 'a tag that starts with a pipe stays as text' => [
            $row('x ', ['type' => 'tag', 'name' => '|b']), "| x #\\|b y | w |\n", ['structure-unspellable ' . $cell],
        ];

        yield 'a tag with a pipe behind a letter stays as text' => [
            $row('x', ['type' => 'tag', 'name' => 'a|b']), "| x#a\\|b y | w |\n", ['structure-unspellable ' . $cell],
        ];

        yield 'a symbol with a pipe keeps its row' => [
            $row('x ', ['type' => 'symbol', 'name' => 'a|b']), "| x :a\\|b: y | w |\n", ['structure-unspellable ' . $cell],
        ];

        $lost = ['type' => 'symbol', 'name' => 'a b'];
        $other = ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'a'], $lost]];
        $beside = 'structure-unspellable /children/1/children/1';

        yield 'a child that reads as text, beside a loss in another block' => [
            [
                [
                    'type' => 'paragraph',
                    'children' => [['type' => 'text', 'value' => 'x '], $lost, ['type' => 'text', 'value' => 'c']],
                ],
                $other,
            ],
            "x :a b:c\n\na:a b:\n",
            ['structure-unspellable /children/0/children/1', $beside],
        ];

        yield 'a child that reads as text behind a lost blank of a heading' => [
            [
                ['type' => 'heading', 'level' => 1, 'children' => [['type' => 'text', 'value' => ' '], $lost]],
                $other,
            ],
            "=  :a b:\n\na:a b:\n",
            [$value, 'structure-unspellable /children/0/children/1', $beside],
        ];

        yield 'two children that read as text stay the loss of their block' => [
            [
                ['type' => 'paragraph', 'children' => [$lost, ['type' => 'text', 'value' => ' '], $lost]],
                $other,
            ],
            ":a b: :a b:\n\na:a b:\n",
            ['structure-unspellable /children/0', $beside],
        ];

        yield 'text behind a comment that ends early, with a line feed of its own' => [
            [['type' => 'paragraph', 'children' => [$comment, ['type' => 'text', 'value' => "x\ny"]]]],
            "{% %} %}x\ny\n",
            [$value, 'field-unspellable /children/0/children/1/value'],
        ];

        $cell = [
            'type' => 'table_cell',
            'header' => false,
            'children' => [['type' => 'cell_paragraph', 'children' => [['type' => 'emphasis', 'children' => [$comment]]]]],
        ];

        yield 'mark of a cell that holds only a comment that ends early' => [
            [
                [
                    'type' => 'table',
                    'columns' => [['type' => 'table_column']],
                    'children' => [['type' => 'table_body', 'children' => [['type' => 'table_row', 'children' => [$cell]]]]],
                    'caption' => [
                        'type' => 'caption',
                        'children' => [['type' => 'paragraph', 'children' => [['type' => 'strong', 'children' => [$comment]]]]],
                    ],
                ],
            ],
            "| {/{% %} %}/} |\n^ {*{% %} %}*}\n",
            [
                'field-unspellable /children/0/children/0/children/0/children/0/children/0/children/0/children/0/value',
                'field-unspellable /children/0/caption/children/0/children/0/children/0/value',
            ],
        ];

        yield 'text behind a comment that ends early, in front of a break' => [
            [
                [
                    'type' => 'paragraph',
                    'children' => [
                        $comment,
                        ['type' => 'text', 'value' => 'x'],
                        ['type' => 'soft_break'],
                        ['type' => 'text', 'value' => 'y'],
                    ],
                ],
            ],
            "{% %} %}x\ny\n",
            [$value, 'field-unspellable /children/0/children/1/value'],
        ];

        yield 'columns of a table without rows, beside a comment' => [
            [
                [
                    'type' => 'table',
                    'columns' => [['type' => 'table_column']],
                    'children' => [['type' => 'table_body', 'children' => [['type' => 'comment', 'form' => 'line', 'value' => 'c']]]],
                ],
            ],
            "{table body-rows=0}\n```csv\n```\n",
            ['field-unspellable /children/0/columns', 'structure-unspellable /children/0/children/0/children/0'],
        ];

        $cell = [

            'type' => 'table_cell',
            'header' => false,
            'children' => [
                ['type' => 'cell_paragraph', 'children' => [['type' => 'text', 'value' => 'a']]],
            ],
        ];

        yield 'comment in front of the rows of a table that ends with a blank' => [
            [
                [
                    'type' => 'table',
                    'columns' => [['type' => 'table_column']],
                    'children' => [
                        [
                            'type' => 'table_body',
                            'children' => [
                                ['type' => 'comment', 'form' => 'line', 'value' => 'c '],
                                ['type' => 'table_row', 'children' => [$cell]],
                            ],
                        ],
                    ],
                ],
            ],
            "%% c\n| a |\n",
            ['structure-unspellable /children/0', 'field-unspellable /children/0/children/0/children/0/value'],
        ];

        yield 'comment in front of the rows of a table that holds only a blank' => [
            [
                [
                    'type' => 'table',
                    'columns' => [['type' => 'table_column']],
                    'children' => [
                        [
                            'type' => 'table_body',
                            'children' => [
                                ['type' => 'comment', 'form' => 'line', 'value' => ' '],
                                ['type' => 'table_row', 'children' => [$cell]],
                            ],
                        ],
                    ],
                ],
            ],
            "%%\n| a |\n",
            ['structure-unspellable /children/0', 'field-unspellable /children/0/children/0/children/0/value'],
        ];

        $break = ['type' => 'soft_break'];

        yield 'breaks of a lost heading behind the content of a caption' => [
            [
                [
                    'type' => 'block_quote',
                    'children' => [['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'a']]]],
                    'caption' => [
                        'type' => 'caption',
                        'children' => [
                            ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => 'b']]],
                            ['type' => 'heading', 'level' => 1, 'children' => [$break, $break, ['type' => 'emphasis', 'children' => []]]],
                        ],
                    ],
                ],
            ],
            "> a\n^ b\n",
            [
                'structure-unspellable /children/0/caption',
                'structure-unspellable /children/0/caption/children/1',
                'structure-unspellable /children/0/caption/children/1/children/0',
                'structure-unspellable /children/0/caption/children/1/children/1',
            ],
        ];

        $blank = ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => ' x']]];
        $snippet = [
            'type' => 'paragraph',
            'attrs' => ['id' => 'a'],
            'children' => [['type' => 'snippet_use', 'name' => 'v', 'mode' => 'inline']],
        ];

        yield 'attributes above a snippet that stands alone' => [
            [$blank, $snippet],
            " x\n\n{#a}\n{{ \$v }}\n",
            [
                'field-unspellable /children/0/children/0/value',
                'field-unspellable /children/1/attrs',
                'structure-unspellable /children/1/children/0',
            ],
        ];

        yield 'attributes above a snippet, beside a paragraph with the same attributes' => [
            [['type' => 'paragraph', 'attrs' => ['id' => 'a'], 'children' => [['type' => 'text', 'value' => ' x']]], $snippet],
            "{#a}\n x\n\n{#a}\n{{ \$v }}\n",
            [
                'field-unspellable /children/0/children/0/value',
                'structure-unspellable /children/1/children/0',
            ],
        ];

        foreach (['a' => false, '> b' => true, '# b' => true] as $line => $isMoved) {
            yield 'attributes above a line comment with `' . $line . '` behind it' => [
                [
                    [
                        'type' => 'paragraph',
                        'attrs' => ['id' => 'a'],
                        'children' => [
                            ['type' => 'comment', 'form' => 'line', 'value' => 'k'],
                            ['type' => 'text', 'value' => "a\n" . $line],
                        ],
                    ],
                ],
                "{#a}\n%% ka\n" . $line . "\n",
                [
                    ...($isMoved ? ['field-unspellable /children/0/attrs'] : []),
                    'field-unspellable /children/0/children/0/value',
                    'field-unspellable /children/0/children/1/value',
                ],
            ];
        }

        yield 'row behind a soft break in front of a lost CR' => [
            [
                [
                    'type' => 'paragraph',
                    'children' => [
                        ['type' => 'text', 'value' => 'x'],
                        ['type' => 'soft_break'],
                        ['type' => 'text', 'value' => "| a |\r"],
                    ],
                ],
            ],
            "x\n\\| a |\r\n",
            ['field-unspellable /children/0/children/2/value'],
        ];

        yield 'row behind a break and in front of a lost CR' => [
            [
                [
                    'type' => 'paragraph',
                    'children' => [['type' => 'soft_break'], ['type' => 'text', 'value' => "| t |\r"]],
                ],
            ],
            "\\| t |\r\n",
            ['structure-unspellable /children/0/children/0', 'field-unspellable /children/0/children/1/value'],
        ];

        yield 'heading behind a lost CR' => [
            [
                [
                    'type' => 'paragraph',
                    'children' => [
                        ['type' => 'text', 'value' => "\r"],
                        ['type' => 'soft_break'],
                        ['type' => 'text', 'value' => "== h\r"],
                    ],
                ],
            ],
            "\r\n\\== h\r\n",
            [
                'field-unspellable /children/0/children/0/value',
                'field-unspellable /children/0/children/2/value',
            ],
        ];

        yield 'reference behind a lost break in a caption' => [
            [
                [
                    'type' => 'table',
                    'columns' => [['type' => 'table_column']],
                    'caption' => [
                        'type' => 'caption',
                        'children' => [
                            [
                                'type' => 'paragraph',
                                'children' => [['type' => 'soft_break'], ['type' => 'text', 'value' => ' [a][k]']],
                            ],
                        ],
                    ],
                    'children' => [
                        [
                            'type' => 'table_body',
                            'children' => [
                                [
                                    'type' => 'table_row',
                                    'children' => [
                                        [
                                            'type' => 'table_cell',
                                            'header' => false,
                                            'children' => [
                                                ['type' => 'cell_paragraph', 'children' => [['type' => 'text', 'value' => 'a']]],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
                ['type' => 'link_reference_definition', 'key' => 'k', 'namespace' => 'link', 'href' => '/u'],
            ],
            "| a |\n^  \\[a]\\[k]\n\n[k]: /u\n",
            [
                'structure-unspellable /children/0/caption/children/0/children/0',
                'field-unspellable /children/0/caption/children/0/children/1/value',
            ],
        ];

        yield 'reference without a definition in front of a link' => [
            [
                [
                    'type' => 'paragraph',
                    'children' => [
                        ['type' => 'text', 'value' => ' [text][nope]'],
                        [
                            'type' => 'link',
                            'key' => 'ref',
                            'namespace' => 'link',
                            'refForm' => 'full',
                            'href' => 'u',
                            'children' => [
                                [
                                    'type' => 'image',
                                    'key' => 'ref',
                                    'namespace' => 'link',
                                    'refForm' => 'full',
                                    'src' => 'u',
                                    'alt' => 'i',
                                ],
                            ],
                        ],
                    ],
                ],
                ['type' => 'link_reference_definition', 'key' => 'ref', 'namespace' => 'link', 'href' => 'u'],
                ['type' => 'link_reference_definition', 'key' => 'two', 'namespace' => 'link', 'href' => 'u'],
            ],
            "\\[text]\\[nope][![i][ref]][ref]\n\n[ref]: u\n\n[two]: u\n",
            ['field-unspellable /children/0/children/0/value'],
        ];

        yield 'definition with the target of a lost one' => [
            [
                ['type' => 'link_reference_definition', 'key' => 'n]', 'namespace' => 'link', 'href' => '/n'],
                ['type' => 'paragraph', 'children' => [['type' => 'text', 'value' => "a\n\n[b]: /n"]]],
            ],
            "[n]]: /n\n\na\n\n\\[b]: /n\n",
            ['structure-unspellable /children/0', 'field-unspellable /children/1/children/0/value'],
        ];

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

        yield 'quote behind a lost break' => [
            [
                [
                    'type' => 'paragraph',
                    'children' => [['type' => 'soft_break'], ['type' => 'text', 'value' => '> q']],
                ],
            ],
            "\\> q\n",
            ['structure-unspellable /children/0/children/0'],
        ];

        yield 'list marker behind two soft breaks' => [
            [
                [
                    'type' => 'paragraph',
                    'children' => [
                        ['type' => 'text', 'value' => 'a'],
                        ['type' => 'soft_break'],
                        ['type' => 'soft_break'],
                        ['type' => 'text', 'value' => '- i'],
                    ],
                ],
            ],
            "a\n\n\\- i\n",
            ['structure-unspellable /children/0/children/2'],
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

        yield 'raw block that loses its format and its value' => [
            [['type' => 'raw_block', 'format' => 'a b', 'value' => 'x']],
            "```=a b\nx\n```\n",
            ['field-unspellable /children/0/value', 'field-unspellable /children/0/format'],
        ];

        yield 'pipe in front of a code span with joined lines' => [
            [
                [
                    'type' => 'paragraph',
                    'children' => [['type' => 'text', 'value' => '|'], ['type' => 'code', 'value' => "a\n|x|\nz"]],
                ],
            ],
            "\\|`a |x|\nz`\n",
            ['field-unspellable /children/0/children/1/value'],
        ];
    }
}
