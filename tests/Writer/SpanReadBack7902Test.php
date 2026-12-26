<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117: a span or a block extension hides no loss elsewhere in the document (carve-php#7902).
 */
final class SpanReadBack7902Test extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }

    /**
     * @param array<string, mixed> $fields
     * @param array<string, mixed> ...$content
     *
     * @return array<string, mixed>
     */
    private static function cell(array $fields, array ...$content): array
    {
        $children = isset($fields['span']) ? [] : [['type' => 'cell_paragraph', 'children' => $content]];

        return ['type' => 'table_cell', 'header' => false, 'children' => $children] + $fields;
    }

    /**
     * @param array<array<string, mixed>> ...$rows The cells of each row.
     *
     * @return array<string, mixed>
     */
    private static function table(array ...$rows): array
    {
        $row = static fn (array $cells): array => ['type' => 'table_row', 'children' => $cells];

        return [
            'type' => 'table',
            'columns' => [['type' => 'table_column'], ['type' => 'table_column']],
            'children' => [['type' => 'table_body', 'children' => array_map($row, $rows)]],
        ];
    }

    /**
     * @param array<string, mixed> $document
     * @param string $source
     * @param array<string> $losses
     */
    private static function assertWritten(array $document, string $source, array $losses): void
    {
        $tree = Carve::decodeTree(json_encode($document + ['type' => 'document', 'astVersion' => '3.0'], JSON_THROW_ON_ERROR));
        $written = (new Writer())->writeWithDiagnostics($tree);
        $reports = array_map(
            static fn (Diagnostic $entry): string => $entry->code->value . ' ' . $entry->path,
            $written->diagnostics,
        );

        self::assertSame([$source, $losses], [$written->source, $reports]);
    }

    /**
     * A line comment that takes in the text behind it.
     *
     * @return array<array<string, mixed>>
     */
    private static function loss(): array
    {
        return [['type' => 'comment', 'form' => 'line', 'value' => 'co'], self::text('text')];
    }

    /**
     * @return array<string, mixed>
     */
    private static function paragraph(string $value): array
    {
        return ['type' => 'paragraph', 'children' => [self::text($value)]];
    }

    /**
     * @return array<string, mixed>
     */
    private static function lossParagraph(): array
    {
        return ['type' => 'paragraph', 'children' => self::loss()];
    }

    /**
     * @return array<string>
     */
    private static function reports(string $path): array
    {
        return ["structure-unspellable $path/children/0", "field-unspellable $path/children/1/value"];
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, array<string>}>
     */
    public static function spans(): iterable
    {
        $q = self::text('q');
        $colspan = [self::cell(['colspan' => 2], $q), self::cell(['span' => 'colspan'])];
        $first = self::reports('/children/0');
        $second = self::reports('/children/1');

        yield 'in front' => [self::lossParagraph(), self::table($colspan), "%% cotext\n\n| q | < |\n", $first];
        yield 'behind' => [self::table($colspan), self::lossParagraph(), "| q | < |\n\n%% cotext\n", $second];
        yield 'count without a mark' => [
            self::lossParagraph(), self::table([self::cell(['colspan' => 2], $q)]), "%% cotext\n\n| q | < |\n", $first,
        ];

        $rows = [[self::cell(['rowspan' => 2], $q), self::cell([], $q)], [self::cell(['span' => 'rowspan']), self::cell([], $q)]];

        yield 'row span' => [self::lossParagraph(), self::table(...$rows), "%% cotext\n\n| q | q |\n| ^ | q |\n", $first];
        yield 'row span without a mark' => [
            self::lossParagraph(), self::table($rows[0], [$rows[1][1]]), "%% cotext\n\n| q | q |\n| ^ | q |\n", $first,
        ];
    }

    /**
     * @param array<string, mixed> $before
     * @param array<string, mixed> $behind
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('spans')]
    public function testLossBesideTheTableIsReported(array $before, array $behind, string $source, array $losses): void
    {
        self::assertWritten(['children' => [$before, $behind]], $source, $losses);
    }

    /**
     * A count without a mark reads back with one (C2-A-161), which is no loss.
     */
    public function testCountWithoutMarkIsNoLoss(): void
    {
        $table = self::table(
            [self::cell(['colspan' => 2], self::text('`a` *b*'))],
            [self::cell(['rowspan' => 2], self::text('c')), self::cell([], self::text('d'))],
            [self::cell([], self::text('e'))],
        );

        self::assertWritten(['children' => [$table]], "| \\`a\\` \\*b* | < |\n| c | d |\n| ^ | e |\n", []);
    }

    /**
     * The row span ends where a cell of the next row covers its column, so that count alone is lost.
     */
    public function testCountUnderAnOverlappingSpanIsReported(): void
    {
        $table = self::table(
            [self::cell([], self::text('a')), self::cell(['rowspan' => 2], self::text('r'))],
            [self::cell(['colspan' => 2], self::text('w'))],
        );

        self::assertWritten(
            ['children' => [$table]],
            "| a | r |\n| w | < |\n",
            ['field-unspellable /children/0/children/0/children/0/children/1/rowspan'],
        );
    }

    /**
     * A mark in a later row would join nothing, and as a text it would move the cells behind it.
     */
    public function testAnOverlappedRowSpanGetsNoMarkInALaterRow(): void
    {
        $table = self::table(
            [self::cell([], self::text('a')), self::cell(['rowspan' => 2], self::text('r'))],
            [self::cell(['colspan' => 2], self::text('w'))],
            [self::cell([], self::text('x')), self::cell([], self::text('y'))],
        );

        self::assertWritten(
            ['children' => [$table]],
            "| a | r |\n| w | < |\n| x | y |\n",
            ['field-unspellable /children/0/children/0/children/0/children/1/rowspan'],
        );
    }

    /**
     * A `<` without a cell before it joins nothing, so it covers no column.
     */
    public function testAMarkThatStartsARowEndsNoRowSpan(): void
    {
        $table = ['columns' => array_fill(0, 3, ['type' => 'table_column'])] + self::table(
            [self::cell(['rowspan' => 2], self::text('a')), self::cell([], self::text('b')), self::cell([], self::text('c'))],
            [self::cell(['span' => 'colspan']), self::cell([], self::text('d'))],
        );

        self::assertWritten(
            ['children' => [$table]],
            "| a | b | c |\n| ^ | < | d |\n",
            ['field-unspellable /children/0/children/0/children/1/children/0/span'],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private static function extension(): array
    {
        return [
            'type' => 'block_extension',
            'name' => 'x.y',
            'version' => '1',
            'children' => [],
            'fallback' => [self::paragraph('q')],
            'source' => ['form' => 'div', 'name' => 'foo', 'body' => "q\n"],
        ];
    }

    /**
     * C2-X-023: the source of a block extension reads back as its core block.
     *
     * @return iterable<string, array{list<array<string, mixed>>, string, array<string>}>
     */
    public static function extensions(): iterable
    {
        $div = "::: foo\nq\n:::\n";

        yield 'no loss' => [[self::extension()], $div, []];
        yield 'behind' => [[self::extension(), self::lossParagraph()], $div . "\n%% cotext\n", self::reports('/children/1')];
        yield 'in front' => [[self::lossParagraph(), self::extension()], "%% cotext\n\n" . $div, self::reports('/children/0')];

        // The writer cannot give this body back, so the fallback is written.
        $refused = ['source' => ['form' => 'div', 'name' => 'foo', 'body' => "  *q\n\n\n"]] + self::extension();
        $other = ['type' => 'div', 'attrs' => ['classes' => ['foo']], 'children' => [self::paragraph('other')]];

        yield 'written as a fallback of the same name' => [
            [['fallback' => [$other]] + $refused, self::paragraph('q'), self::paragraph("a\n\nb")],
            "::: foo\nother\n:::\n\nq\n\na\n\nb\n",
            ['structure-unspellable /children/0', 'field-unspellable /children/2/children/0/value'],
        ];

        yield 'behind one that is not written' => [
            [$refused, self::extension()], "q\n\n" . $div, ['structure-unspellable /children/0'],
        ];

        yield 'in a list' => [
            [
                [
                    'type' => 'list',
                    'marker' => ['kind' => 'bullet', 'char' => '-'],
                    'spacing' => 'tight',
                    'children' => [['type' => 'list_item', 'children' => [self::lossParagraph(), self::extension()]]],
                ],
            ],
            "- %% cotext\n\n  ::: foo\n  q\n  :::\n",
            self::reports('/children/0/children/0/children/0'),
        ];
    }

    /**
     * @param list<array<string, mixed>> $blocks
     * @param string $source
     * @param array<string> $losses
     */
    #[DataProvider('extensions')]
    public function testLossBesideABlockExtensionIsReported(array $blocks, string $source, array $losses): void
    {
        $declared = [['name' => 'x.y', 'version' => '1', 'required' => false, 'slots' => ['children', 'fallback']]];

        self::assertWritten(['extensions' => $declared, 'children' => $blocks], $source, $losses);
    }
}
