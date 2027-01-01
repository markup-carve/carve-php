<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117: what the source of a tree does not hold has a report, also beside another loss.
 */
final class SilentLosses7806Test extends TestCase
{
    /**
     * @param array<array<string, mixed>> $blocks
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('trees')]
    public function testEachLossHasAReport(array $blocks, string $source, array $losses): void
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
     * C2-W-075: of two references with one key, the text tells which one is lost.
     */
    public function testAnImportNamesTheLostOneOfTwoReferencesWithOneKey(): void
    {
        $broken = [self::text('a'), ['type' => 'soft_break'], self::text('b')];
        foreach (
            [
                ['c', [self::text('x')], [self::text('c')], "[x]\n\n[c]\n\n[c]: /u\n", 0],
                ['c', [self::text('c')], [self::text('x')], "[c]\n\n[x]\n\n[c]: /u\n", 1],
                ['a b', $broken, [self::text('ab')], "[a\nb]\n\n[ab]\n\n[a b]: /u\n", 1],
                ['a b', [self::text('ab')], $broken, "[ab]\n\n[a\nb]\n\n[a b]: /u\n", 0],
            ] as [$key, $first, $second, $source, $lost]
        ) {
            $link = ['type' => 'link', 'key' => $key, 'namespace' => 'link', 'refForm' => 'shortcut'];
            $tree = Carve::decodeTree((string)json_encode([
                'type' => 'document',
                'astVersion' => '3.0',
                'children' => [
                    self::paragraph([...$link, 'children' => $first]),
                    self::paragraph([...$link, 'children' => $second]),
                    ['type' => 'link_reference_definition', 'key' => $key, 'namespace' => 'link', 'href' => '/u'],
                ],
            ]));
            $written = Writer::writeWithDiagnostics($tree, null, [], false);

            $this->assertSame($source, $written->source);
            $this->assertSame(
                ["structure-unspellable /children/$lost/children/0"],
                array_map(static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path, $written->diagnostics),
            );
        }
    }

    /**
     * C2-W-075: the write of an import reads the keys back without the comparison of a supplied tree.
     */
    public function testAnImportReportsALostReferenceBesideAChangedKey(): void
    {
        $key = static fn (string $form, string $text): array => self::paragraph(
            ['type' => 'link', 'key' => 'c', 'namespace' => 'link', 'refForm' => $form, 'children' => [self::text($text)]],
        );
        $define = static fn (string $name): array => [
            'type' => 'link_reference_definition',
            'key' => $name,
            'namespace' => 'link',
            'href' => '/u',
        ];
        $tree = Carve::decodeTree((string)json_encode([

            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                self::paragraph(self::text("\r")), $key('shortcut', 'x'), $key('collapsed', 'a'), $define('a'), $define('c'),
            ],
        ]));
        $written = Writer::writeWithDiagnostics($tree, null, [], false);

        $this->assertSame("\r\n\n[x]\n\n[a][]\n\n[a]: /u\n\n[c]: /u\n", $written->source);
        $this->assertSame([
            'field-unspellable /children/0/children/0/value',
            'structure-unspellable /children/1/children/0',
            'field-unspellable /children/2/children/0/key',
        ], array_map(static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path, $written->diagnostics));
    }

    /**
     * @return iterable<string, array{array<array<string, mixed>>, string, array<string>}>
     */
    public static function trees(): iterable
    {
        $break = ['type' => 'soft_break'];
        $caption = 'structure-unspellable /children/0/caption';

        yield 'run of breaks in a line of a caption' => [
            [self::captioned(self::node('line_block', [self::node('line', [self::text('c'), $break, $break])]))],
            "> a\n^ c\n",
            [
                $caption . '/children/0',
                $caption . '/children/0/children/0',
                $caption . '/children/0/children/0/children/1',
                $caption . '/children/0/children/0/children/2',
            ],
        ];

        yield 'run of breaks in a description of a caption' => [
            [
                self::captioned(self::node('definition_list', [
                    self::node('definition_term', [self::text('c')]),
                    self::node('definition_description', [self::paragraph(self::text('d'), $break, $break)]),
                ])),
            ],
            "> a\n^ c d\n",
            [
                $caption . '/children/0',
                $caption . '/children/0/children/0',
                $caption . '/children/0/children/1',
                $caption . '/children/0/children/1/children/0',
                $caption . '/children/0/children/1/children/0/children/1',
                $caption . '/children/0/children/1/children/0/children/2',
            ],
        ];

        $cell = '/children/0/children/0/children/0/children/0';
        $code = ['type' => 'code_block', 'title' => [self::text("a\nb")], 'value' => "x\n"];

        yield 'line feed in the title of a code block in a cell' => [
            [self::table(1, self::cell([$code], ['valign' => 'baseline']))],
            "| a b x |\n",
            [
                'structure-unspellable ' . $cell,
                'field-unspellable ' . $cell . '/valign',
                'field-unspellable ' . $cell . '/children/0/title/0/value',
            ],
        ];

        yield 'line feed in the title of a code block in a quoted field' => [
            [self::table(1, self::cell([$code]))],
            "{table header-rows=0}\n```csv\n\"a\nb x\"\n```\n",
            ['structure-unspellable ' . $cell],
        ];

        yield 'CR LF in a paragraph of a quoted field' => [
            [self::table(1, self::cell([self::paragraph(self::text("b\r\nc"))]))],
            "{table header-rows=0}\n```csv\n\"b\r\nc\"\n```\n",
            ['structure-unspellable ' . $cell, 'field-unspellable ' . $cell . '/children/0/children/0/value'],
        ];

        $comment = ['type' => 'comment', 'form' => 'line', 'value' => 'c'];
        $row = self::cell([self::node('cell_paragraph', [self::text('a')])]);
        $short = self::table(2, $row);
        $short['columns'][0]['valign'] = 'baseline';

        yield 'column that no row has beside a lost alignment' => [
            [$short],
            "| a |\n",
            ['field-unspellable /children/0/columns', 'field-unspellable /children/0/columns/0/valign'],
        ];

        $short['children'][0]['children'] = [$comment, ...$short['children'][0]['children']];

        yield 'column that no row has below a comment' => [
            [$short],
            "%% c\n| a |\n",
            [
                'structure-unspellable /children/0',
                'field-unspellable /children/0/columns',
                'field-unspellable /children/0/columns/0/valign',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }

    /**
     * @param string $type
     * @param array<array<string, mixed>> $children
     *
     * @return array<string, mixed>
     */
    private static function node(string $type, array $children): array
    {
        return ['type' => $type, 'children' => $children];
    }

    /**
     * @param array<string, mixed> ...$children
     *
     * @return array<string, mixed>
     */
    private static function paragraph(array ...$children): array
    {
        return self::node('paragraph', $children);
    }

    /**
     * @param array<string, mixed> ...$blocks
     *
     * @return array<string, mixed>
     */
    private static function captioned(array ...$blocks): array
    {
        return self::node('block_quote', [self::paragraph(self::text('a'))]) + ['caption' => self::node('caption', $blocks)];
    }

    /**
     * @param array<array<string, mixed>> $blocks
     * @param array<string, string> $fields
     *
     * @return array<string, mixed>
     */
    private static function cell(array $blocks, array $fields = []): array
    {
        return self::node('table_cell', $blocks) + ['header' => false] + $fields;
    }

    /**
     * @param int $columns
     * @param array<string, mixed> ...$cells
     *
     * @return array<string, mixed>
     */
    private static function table(int $columns, array ...$cells): array
    {
        return self::node('table', [self::node('table_body', [self::node('table_row', $cells)])])
            + ['columns' => array_fill(0, $columns, ['type' => 'table_column'])];
    }
}
