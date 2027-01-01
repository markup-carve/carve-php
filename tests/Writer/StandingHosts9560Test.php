<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-124: a block that reads back beside a lost one has no report of its own (CC-9560).
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 */
final class StandingHosts9560Test extends TestCase
{
    /**
     * @param array<array<string, DecodedValue>> $blocks
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('trees')]
    public function testOnlyWhatDoesNotReadBackIsReported(array $blocks, string $source, array $losses): void
    {
        self::assertWritten(['children' => $blocks], $source, $losses);
    }

    public function testATableBeforeALostExtensionWithATableIsNotReported(): void
    {
        $lost = ['level' => 1] + self::node('heading', ['type' => 'ruby', 'pairs' => []]);
        $extension = [
            'type' => 'block_extension',
            'name' => 'x.y',
            'version' => '1',
            'children' => [],
            'fallback' => [self::table('z')],
        ];

        self::assertWritten(
            [
                'children' => [$lost, self::captioned('b') + self::table('a'), $extension],
                'extensions' => [['name' => 'x.y', 'version' => '1', 'required' => false, 'slots' => []]],
            ],
            "| a |\n^ b\n\n| z |\n",
            ['structure /0', 'field /1/caption/0/attrs', 'structure /2'],
        );
    }

    /**
     * @param array<string, DecodedValue> $fields The fields of the document.
     * @param string $source
     * @param array<string> $losses
     */
    private static function assertWritten(array $fields, string $source, array $losses): void
    {
        $tree = json_encode(['type' => 'document', 'astVersion' => '3.0'] + $fields, JSON_THROW_ON_ERROR);
        $written = Carve::writeWithDiagnostics(Carve::decodeTree($tree));

        self::assertSame($source, $written->source);
        self::assertSame($losses, array_map(
            static fn (Diagnostic $entry): string => str_replace('-unspellable', '', $entry->code->value)
                . ' ' . str_replace('/children', '', (string)$entry->path),
            $written->diagnostics,
        ));
    }

    /**
     * @return iterable<string, array{array<array<string, DecodedValue>>, string, array<string>}>
     */
    public static function trees(): iterable
    {
        $lost = ['level' => 1] + self::node('heading', ['type' => 'ruby', 'pairs' => []]);
        $named = ['caption' => self::node('caption', ['attrs' => ['id' => 'x']] + self::paragraph('b'))];
        $table = $named + self::table('a');

        yield 'CC-9560: a table in a quote' => [
            [self::node('block_quote', $lost, $table)],
            "> | a |\n> ^ b\n",
            ['structure /0/0', 'field /0/1/caption/0/attrs'],
        ];

        yield 'a table in a div' => [
            [self::node('div', $lost, $table)],
            ":::\n| a |\n^ b\n:::\n",
            ['structure /0/0', 'field /0/1/caption/0/attrs'],
        ];

        yield 'a table at the top level' => [
            [$lost, $table],
            "| a |\n^ b\n",
            ['structure /0', 'field /1/caption/0/attrs'],
        ];

        yield 'a code block' => [
            [$lost, $named + ['type' => 'code_block', 'value' => "x\n"]],
            "```\nx\n```\n^ b\n",
            ['structure /0', 'field /1/caption/0/attrs'],
        ];

        yield 'the caption of a quote' => [
            [$lost, $named + self::node('block_quote', self::paragraph('q'))],
            "> q\n^ b\n",
            ['structure /0', 'field /1/caption/0/attrs'],
        ];

        yield 'a table without a caption beside a cell that loses its break' => [
            [$lost, self::table('b', ['type' => 'soft_break'])],
            "| b  |\n",
            ['structure /0', 'structure /1/0/0/0/0/1'],
        ];

        yield 'a caption with a blank at the end' => [
            [$lost, ['caption' => self::node('caption', ['attrs' => ['id' => 'x']] + self::paragraph('b '))] + self::table('a')],
            "| a |\n^ b\n",
            ['structure /0', 'field /1/caption/0/attrs'],
        ];

        yield 'a caption with a blank text at the end' => [
            [$lost, self::captioned('b', ' ') + self::table('a')],
            "| a |\n^ b\n",
            ['structure /0', 'field /1/caption/0/attrs'],
        ];

        yield 'a caption with a lost node behind a dropped blank text' => [
            [
                $lost, [

                    'caption' => self::node('caption', self::node(
                        'paragraph',
                        ['type' => 'text', 'value' => 'b'],
                        ['type' => 'text', 'value' => ' '],
                        ['type' => 'soft_break'],
                        ['type' => 'ruby', 'pairs' => []],
                        ['type' => 'text', 'value' => 'c'],
                    )),
                ] + self::table('a'),
            ],
            "| a |\n^ b\n  c\n",
            ['structure /0', 'structure /1/caption/0/3'],
        ];

        yield 'a caption with a lost blank in the first of two texts' => [
            [$lost, self::captioned(' b', 'c') + self::table('a')],
            "| a |\n^  bc\n",
            ['structure /0', 'field /1/caption/0/attrs', 'field /1/caption/0/0/value'],
        ];

        $texts = self::node('paragraph', ['type' => 'text', 'value' => 'a'], ['type' => 'text', 'value' => 'b', 'dir' => 'rtl']);
        $directed = ['caption' => self::node('caption', ['attrs' => ['id' => 'x']] + $texts)];

        yield 'a caption with a named loss in the second of two texts' => [
            [$lost, $directed + self::table('a')],
            "| a |\n^ ab\n",
            ['structure /0', 'field /1/caption/0/attrs', 'field /1/caption/0/1/dir'],
        ];

        yield 'not the caption of a quote with a loss in the second of two texts that nothing else names' => [
            [$lost, $directed + self::node('block_quote', self::paragraph('q'))],
            "> q\n^ ab\n",
            ['structure /0', 'field /1/caption', 'field /1/caption/0/attrs'],
        ];

        yield 'not a table with a loss that nothing else names' => [
            [$lost, ['metadata' => ['title' => [['type' => 'text', 'value' => 'q']]]] + $table],
            "| a |\n^ b\n",
            ['structure /0', 'structure /1', 'field /1/caption/0/attrs'],
        ];

        $strong = self::node('paragraph', self::node('strong', ['type' => 'text', 'value' => 's']), ['type' => 'text', 'value' => '']);

        yield 'a table with an empty text behind a mark in its caption' => [
            [$lost, ['caption' => self::node('caption', $strong)] + self::table('a')],
            "| a |\n^ *s*\n",
            ['structure /0', 'structure /1/caption/0/1'],
        ];
    }

    /**
     * A caption field with an id that is lost.
     *
     * @return array<string, DecodedValue>
     */
    private static function captioned(string ...$texts): array
    {
        $children = array_map(static fn (string $text): array => ['type' => 'text', 'value' => $text], array_values($texts));

        return ['caption' => self::node('caption', ['attrs' => ['id' => 'x']] + self::node('paragraph', ...$children))];
    }

    /**
     * @param string $text
     * @param array<string, DecodedValue> ...$behind
     *
     * @return array<string, DecodedValue>
     */
    private static function table(string $text, array ...$behind): array
    {
        $content = self::node('cell_paragraph', ['type' => 'text', 'value' => $text], ...$behind);
        $cell = ['header' => false] + self::node('table_cell', $content);

        return ['columns' => [['type' => 'table_column']]]
            + self::node('table', self::node('table_body', self::node('table_row', $cell)));
    }

    /**
     * @return array<string, DecodedValue>
     */
    private static function paragraph(string $text): array
    {
        return self::node('paragraph', ['type' => 'text', 'value' => $text]);
    }

    /**
     * @param string $type
     * @param array<string, DecodedValue> ...$children
     *
     * @return array<string, DecodedValue>
     */
    private static function node(string $type, array ...$children): array
    {
        return ['type' => $type, 'children' => array_values($children)];
    }
}
