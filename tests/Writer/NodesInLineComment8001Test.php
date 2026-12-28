<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-I-024, C2-W-117: each node that a line comment takes has its own loss, whatever stands in the other blocks.
 */
final class NodesInLineComment8001Test extends TestCase
{
    /**
     * @param array<array<string, mixed>> $blocks
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('trees')]
    public function testReportsEachNodeInTheComment(array $blocks, string $source, array $losses): void
    {
        $tree = Carve::decodeTree((string)json_encode(['type' => 'document', 'astVersion' => '3.0', 'children' => $blocks]));
        $written = Carve::writeWithDiagnostics($tree);

        $this->assertSame($source, $written->source);
        $this->assertSame($losses, array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $written->diagnostics,
        ));
    }

    public function testNamesNoNodeOnTheNextLineOfAWrappedCell(): void
    {
        $math = ['type' => 'math', 'display' => false, 'value' => 'm'];
        $table = self::cell(self::comment('x'), self::comment('y', 'braced'), self::text(' '), $math);
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'children' => [$table]];
        $layout = Carve::parseWithLayout("| a b %% x |\n+ `c` |\n")->layout;
        $written = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode($tree)), layout: $layout);

        $this->assertSame("| %% x{% y %} |\n+ $`m` |\n", $written->source);
        $losses = array_map(static fn (Diagnostic $entry): string => (string)$entry->path, $written->diagnostics);
        $this->assertNotContains('/children/0/children/0/children/0/children/0/children/0/children/2/value', $losses);
        $this->assertNotContains('/children/0/children/0/children/0/children/0/children/0/children/3', $losses);
    }

    /**
     * The children of an extension with a recorded source are not written, so a comment in them takes no closer.
     */
    public function testNamesNoWrapperOfAnExtensionWithARecordedSource(): void
    {
        $wiki = [
            'type' => 'inline_extension',
            'name' => 'carve.wiki',
            'version' => '1',
            'props' => ['target' => 'a'],
            'source' => ['form' => 'inline', 'name' => 'wiki', 'body' => 'a'],
            'fallback' => [self::text('a')],
            'children' => [self::text('a'), self::comment('x')],
        ];
        $tree = [
            'type' => 'document',
            'astVersion' => '3.0',
            'extensions' => [['name' => 'carve.wiki', 'version' => '1', 'required' => false, 'slots' => []]],
            'children' => [self::leaf(['type' => 'strong', 'children' => [$wiki]], self::comment('y '))],
        ];
        $written = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode($tree)));

        $this->assertSame("*:wiki[a]* %% y\n", $written->source);
        $losses = array_map(static fn (Diagnostic $entry): string => (string)$entry->path, $written->diagnostics);
        $this->assertNotContains('/children/0/children/0', $losses);
    }

    /**
     * @return iterable<string, array{array<array<string, mixed>>, string, array<string>}>
     */
    public static function trees(): iterable
    {
        $code = ['type' => 'code', 'value' => 'c'];
        $strong = ['type' => 'strong', 'children' => [self::text('_a')]];
        $quoted = [
            'structure-unspellable /children/1/children/0',
            'field-unspellable /children/1/children/0/children/0/value',
            'structure-unspellable /children/1/children/0/children/1',
            'structure-unspellable /children/1/children/0/children/2',
            'field-unspellable /children/1/children/0/children/2/children/0/value',
            'structure-unspellable /children/1/children/1',
        ];
        foreach (['<===>' => '\<\=\==>', 'w' => 'w'] as $text => $spelled) {
            yield 'beside a link as text and ' . $text => [
                [
                    self::leaf(self::text('[z](u)')),
                    [
                        'type' => 'block_quote',
                        'children' => [
                            self::leaf(self::comment('x'), $code, $strong),
                            self::leaf(self::text(' ')),
                            self::leaf(self::text($text)),
                        ],
                    ],
                ],
                "\\[z](u)\n\n> %% x`c`*_a*\n>\n> " . $spelled . "\n",
                $quoted,
            ];
        }

        $emphasis = ['type' => 'emphasis', 'children' => [self::text('[z](u)'), self::comment('x')]];

        yield 'behind an emphasis in the same paragraph' => [
            [self::leaf($emphasis, $code)],
            "{/\\[z](u) %% x/}`c`\n",
            [
                'structure-unspellable /children/0/children/0',
                'field-unspellable /children/0/children/0/children/1/value',
                'structure-unspellable /children/0/children/1',
            ],
        ];

        $taken = ['field-unspellable /children/0/children/1/value', 'structure-unspellable /children/0/children/2'];

        yield 'beside a comment that loses a blank' => [
            [self::leaf(self::text('a'), self::comment('x'), $code), self::leaf(self::comment('y '))],
            "a %% x`c`\n\n%% y\n",
            [...$taken, 'field-unspellable /children/1/children/0/value'],
        ];

        yield 'behind a braced comment that the line comment takes' => [
            [self::leaf(self::text('a'), self::comment('x'), self::comment('y', 'braced'), $code)],
            "a %% x{% y %}`c`\n",
            [...$taken, 'structure-unspellable /children/0/children/3'],
        ];

        $math = ['type' => 'math', 'display' => false, 'value' => 'm'];
        $annotated = [
            'type' => 'ruby',
            'pairs' => [['type' => 'ruby_pair', 'base' => [self::text('w')], 'annotation' => [$math]]],
        ];

        yield 'behind a text that also stands in a braced comment in front of it' => [
            [self::leaf(self::text('a'), self::comment('x'), self::comment('y', 'braced'), self::text(' y'), $annotated)],
            "a %% x{% y %} yw($`m`)\n",
            [
                ...$taken,
                'field-unspellable /children/0/children/3/value',
                'structure-unspellable /children/0/children/4',
                'field-unspellable /children/0/children/4/pairs/0/base/0/value',
                'structure-unspellable /children/0/children/4/pairs/0/annotation/0',
            ],
        ];

        yield 'behind a code span with attributes and a note' => [
            [
                self::leaf(
                    self::text('a'),
                    self::comment('x'),
                    $code + ['attrs' => ['classes' => ['k']]],
                    ['type' => 'footnote_ref', 'namespace' => 'footnote', 'key' => 'n'],
                    $math,
                ),
            ],
            "a %% x`c`{.k}[^n]$`m`\n",
            [...$taken, 'structure-unspellable /children/0/children/3', 'structure-unspellable /children/0/children/4'],
        ];

        yield 'behind a ruby that holds the comment' => [
            [self::leaf(self::text('a'), self::ruby(self::comment('x')), $code)],
            "ab( %% x)`c`\n",
            [
                'structure-unspellable /children/0/children/1',
                'field-unspellable /children/0/children/1/pairs/0/annotation/0/value',
                'structure-unspellable /children/0/children/2',
            ],
        ];

        $kbd = ['type' => 'inline_extension', 'name' => 'kbd', 'children' => [self::text('a'), self::comment('x')]];

        yield 'behind an extension that holds the comment' => [
            [self::leaf($kbd, self::comment('y', 'braced'), $code)],
            ":kbd[a %% x]{% y %}`c`\n",
            [
                'structure-unspellable /children/0/children/0',
                'structure-unspellable /children/0/children/0/children/1',
                'structure-unspellable /children/0/children/1',
                'structure-unspellable /children/0/children/2',
            ],
        ];

        $keys = ['type' => 'inline_extension', 'name' => 'kbd', 'children' => [self::comment('y')]];

        yield 'behind an empty comment that the comment in an extension takes' => [
            [self::leaf(self::text('a'), $keys, self::comment(''), self::text('w'), $code)],
            "a:kbd[ %% y] %%w`c`\n",
            [
                'structure-unspellable /children/0/children/1',
                'structure-unspellable /children/0/children/1/children/0',
                'structure-unspellable /children/0/children/2',
                'field-unspellable /children/0/children/3/value',
                'structure-unspellable /children/0/children/4',
            ],
        ];

        $break = ['type' => 'soft_break'];
        $parted = ['type' => 'emphasis', 'children' => [self::text('a '), $break, $break]];

        yield 'behind a paragraph that reads back as other text' => [
            [self::leaf($parted), self::leaf(self::text('`q'), self::comment('x'), $code)],
            "{/a\n\n/}\n\n\\`q %% x`c`\n",
            [
                'structure-unspellable /children/0/children/0/children/2',
                'structure-unspellable /children/1',
                'field-unspellable /children/1/children/1/value',
                'structure-unspellable /children/1/children/2',
            ],
        ];

        yield 'behind a cell whose comment takes another one' => [
            [self::cell(self::comment(''), self::comment('y ')), self::leaf(self::comment('y'), $code, $break, self::text('a'))],
            "| %% %% y |\n\n%% y`c`\na\n",
            [
                'field-unspellable /children/0/children/0/children/0/children/0/children/0/children/0/value',
                'structure-unspellable /children/0/children/0/children/0/children/0/children/0/children/1',
                'field-unspellable /children/0/children/0/children/0/children/0/children/0/children/1/value',
                'structure-unspellable /children/1/children/0',
                'structure-unspellable /children/1/children/1',
            ],
        ];

        $cell = '/children/1/children/0/children/0/children/0/children/0/children/';

        yield 'in a cell beside a lost block' => [
            [self::comment('y', 'braced'), self::cell(self::comment('y '), $break, self::ruby($math))],
            "{% y %}\n\n| %% y b($`m`) |\n",
            [
                'structure-unspellable /children/0',
                "field-unspellable {$cell}0/value",
                "structure-unspellable {$cell}1",
                "structure-unspellable {$cell}2",
                "field-unspellable {$cell}2/pairs/0/base/0/value",
                "structure-unspellable {$cell}2/pairs/0/annotation/0",
            ],
        ];

        $image = ['type' => 'image', 'src' => '', 'alt' => 'q', 'namespace' => 'link', 'key' => "i\nj", 'refForm' => 'full'];

        yield 'none behind a key with a line feed' => [
            [self::leaf(self::text('a'), self::comment('x'), $image + ['attrs' => ['classes' => ['k']]], $code)],
            "a %% x![q][i\nj]{.k}`c`\n",
            $taken,
        ];

        yield 'behind blanks at the start of an empty comment' => [
            [self::leaf(self::text('a'), self::comment(''), self::text(' '), $code), self::leaf(self::comment('y '))],
            "a %% `c`\n\n%% y\n",
            [
                'field-unspellable /children/0/children/1/value',
                'field-unspellable /children/0/children/2/value',
                'structure-unspellable /children/0/children/3',
                'field-unspellable /children/1/children/0/value',
            ],
        ];

        yield 'behind an empty comment in another one' => [
            [self::leaf(self::text('a'), self::comment('x'), self::comment(''), self::text(' w'), $code)],
            "a %% x %% w`c`\n",
            [
                'field-unspellable /children/0/children/1/value',
                'structure-unspellable /children/0/children/2',
                'field-unspellable /children/0/children/3/value',
                'structure-unspellable /children/0/children/4',
            ],
        ];

        yield 'behind a symbol' => [
            [self::leaf(self::text('a'), self::comment('x'), ['type' => 'symbol', 'name' => 'n'], $code)],
            "a %% x:n:`c`\n",
            [...$taken, 'structure-unspellable /children/0/children/3'],
        ];

        $line = ['type' => 'line', 'children' => [self::text('a'), self::comment('x'), self::comment('x 2', 'braced'), $code]];

        yield 'none in a line block, which leaves the comment out' => [
            [['type' => 'line_block', 'children' => [$line]]],
            "::: |\na{% x 2 %}`c`\n:::\n",
            ['structure-unspellable /children/0/children/0/children/1'],
        ];

        $broken = [
            'type' => 'strong',
            'children' => [self::text('a'), self::comment('x'), self::ruby(['type' => 'soft_break'], self::text('d'))],
        ];

        yield 'no node that closes on a later line' => [
            [self::leaf($broken)],
            "*a %% xb(\nd)*\n",
            [
                'field-unspellable /children/0/children/0/children/1/value',
                'structure-unspellable /children/0/children/0/children/2',
                'field-unspellable /children/0/children/0/children/2/pairs/0/base/0/value',
            ],
        ];

        yield 'none behind the line of the comment' => [
            [
                self::leaf(self::text('[z](u)'), self::comment('x'), $code, ['type' => 'soft_break'], $code),
                self::leaf($code, self::text('<===>')),
            ],
            "\\[z](u) %% x`c`\n`c`\n\n`c`\\<\\=\\=\\=\\>\n",
            $taken,
        ];
    }

    /**
     * @param array<string, mixed> ...$children
     *
     * @return array<string, mixed>
     */
    private static function leaf(array ...$children): array
    {
        return ['type' => 'paragraph', 'children' => $children];
    }

    /**
     * @param array<string, mixed> ...$children
     *
     * @return array<string, mixed>
     */
    private static function cell(array ...$children): array
    {
        $paragraph = ['type' => 'cell_paragraph', 'children' => $children];
        $cell = ['type' => 'table_cell', 'header' => false, 'children' => [$paragraph]];
        $body = ['type' => 'table_body', 'children' => [['type' => 'table_row', 'children' => [$cell]]]];

        return ['type' => 'table', 'columns' => [['type' => 'table_column']], 'children' => [$body]];
    }

    /**
     * @param array<string, mixed> ...$annotation
     *
     * @return array<string, mixed>
     */
    private static function ruby(array ...$annotation): array
    {
        return [
            'type' => 'ruby',
            'pairs' => [['type' => 'ruby_pair', 'base' => [self::text('b')], 'annotation' => $annotation]],
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }

    /**
     * @return array<string, string>
     */
    private static function comment(string $value, string $form = 'line'): array
    {
        return ['type' => 'comment', 'form' => $form, 'value' => $value];
    }
}
