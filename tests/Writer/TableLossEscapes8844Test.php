<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Diagnostics\Diagnostic;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-088, C2-W-117: a loss in a cell hides no missing escape and no other loss of the table (carve#8844).
 */
final class TableLossEscapes8844Test extends TestCase
{
    /**
     * @var string
     */
    private const ROWS = '/children/0/children/0/children/';

    /**
     * @return array<string, mixed>
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }

    /**
     * @return array<string, mixed>
     */
    private static function code(string $value): array
    {
        return ['type' => 'code', 'value' => $value];
    }

    /**
     * @return array<string, mixed>
     */
    private static function comment(string $form, string $value): array
    {
        return ['type' => 'comment', 'form' => $form, 'value' => $value];
    }

    /**
     * @return array<string, mixed>
     */
    private static function link(): array
    {
        return ['type' => 'link', 'href' => 'a`b', 'children' => [self::text('x')]];
    }

    /**
     * @param array<array<array<string, mixed>>> ...$rows
     *
     * @return array<string, mixed>
     */
    private static function table(array ...$rows): array
    {
        $cell = static fn (array $children): array => [
            'type' => 'table_cell',
            'header' => false,
            'children' => [
                ['type' => 'cell_paragraph', 'children' => $children],
            ],
        ];
        $row = static fn (array $cells): array => ['type' => 'table_row', 'children' => array_map($cell, $cells)];

        return [
            'type' => 'table',
            'columns' => array_fill(0, count($rows[0]), ['type' => 'table_column']),
            'children' => [
                ['type' => 'table_body', 'children' => array_map($row, $rows)],
            ],
        ];
    }

    /**
     * @param array<string, mixed> ...$blocks
     *
     * @return array<string, mixed>
     */
    private static function document(array ...$blocks): array
    {
        return ['type' => 'document', 'astVersion' => '3.0', 'children' => $blocks];
    }

    /**
     * @return iterable<string, array{array<array<string, mixed>>, string, array<string>}>
     */
    public static function losses(): iterable
    {
        $raw = ['type' => 'raw_inline', 'format' => 'html', 'value' => "a\nb"];
        $x = self::text('x');
        $y = self::text('y');

        yield 'a line feed in a text' => [[self::text("a\nb")], 'a b', ['0/value']];
        yield 'a line feed in a code span' => [[self::code("a\nb")], '`a b`', ['0/value']];
        yield 'a line feed in a raw span' => [[$raw], '`a b`{=html}', ['0/value']];
        yield 'a line comment in front of a text' => [[$x, self::comment('line', 'q'), $y], 'x %% qy', ['1/value', '2/value']];
        yield 'a comment that holds its closer' => [
            [$x, self::comment('braced', 'q %} r'), $y],
            'x{% q %} r %}y',
            ['1/value', '2/value'],
        ];

        yield 'an attribute' => [[$x + ['attrs' => ['id' => 'b']]], 'x', ['0/attrs']];
        yield 'a break at the end' => [[$x, ['type' => 'soft_break']], 'x', ['1']];
        yield 'a break at the start' => [[['type' => 'soft_break'], $x], 'x', ['0']];
    }

    /**
     * @param array<array<string, mixed>> $cell
     * @param string $source
     * @param array<string> $paths
     */
    #[DataProvider('losses')]
    public function testTheOtherCellsKeepTheirEscapes(array $cell, string $source, array $paths): void
    {
        $note = self::text('`c` ^[n]');
        $escaped = '| \`c\` ^\[n] | `v` |';

        $result = (new Writer())->writeWithDiagnostics(self::document(self::table([[$note], [self::code('v')], $cell])));
        self::assertSame("$escaped $source |\n", (string)preg_replace('/ {2,}/', ' ', $result->source));
        $at = self::ROWS . '0/children/2/children/0/children/';
        self::assertSame(array_map(static fn (string $path): string => $at . $path, $paths), self::paths($result->diagnostics));

        $table = self::table([[$note], [self::code('v')]], [$cell, [self::code('w')]]);
        $result = (new Writer())->writeWithDiagnostics(self::document($table));
        self::assertStringStartsWith("$escaped\n", $result->source);
    }

    public function testALostCellInAnotherRowKeepsItsLine(): void
    {
        $tree = self::document(self::table(
            [[self::text('`c` ^[n]')], [self::code('v')]],
            [[self::link()], [self::code('x|y')]],
        ));
        $result = (new Writer())->writeWithDiagnostics($tree);
        self::assertSame('| \`c\` ^\[n] | `v` |' . "\n" . '| [x](a`b) | `x|y` |' . "\n", $result->source);
        self::assertNotSame([], $result->diagnostics);
        foreach (self::paths($result->diagnostics) as $path) {
            self::assertStringStartsWith(self::ROWS . '1/', (string)$path);
        }
    }

    public function testEachContentThatARowTakesInIsReported(): void
    {
        $result = (new Writer())->writeWithDiagnostics(self::document(self::table([[self::link()], [self::code('x|y')]])));
        self::assertSame('| [x](a`b) | `x|y` |' . "\n", $result->source);
        self::assertContains(self::ROWS . '0/children/1/children/0/children/0', self::paths($result->diagnostics));
    }

    public function testALossAroundTheTableHidesNoEscape(): void
    {
        $table = self::table([[self::text('`c'), ['type' => 'soft_break'], self::text('b')], [self::text('[a](u) `c')]]);
        $children = [['type' => 'paragraph', 'children' => [self::text('i')]], $table];
        $list = ['type' => 'definition_list', 'children' => [['type' => 'definition_description', 'children' => $children]]];
        $html = Carve::render((new Writer())->writeWithDiagnostics(self::document($list))->source);
        self::assertStringContainsString('<td>`c b</td>', $html);
        self::assertStringContainsString('<td>[a](u) `c</td>', $html);
    }

    public function testADelimitedTableKeepsItsLineFeeds(): void
    {
        $table = self::table([[self::text("a\nb")], [self::text('c')]]);
        $result = (new Writer())->writeWithDiagnostics(self::document($table));
        self::assertSame("{table header-rows=0}\n```csv\n\"a\nb\",c\n```\n", $result->source);
        self::assertSame([], $result->diagnostics);
    }

    public function testARowInAQuoteKeepsItsPrefix(): void
    {
        $table = self::table([
            [self::text('`c` ^[n]')],
            [self::code('v')],
            [self::text('x'), self::comment('line', 'q'), self::text('y')],
        ]);
        $quote = ['type' => 'block_quote', 'children' => [$table, $table]];
        $result = (new Writer())->writeWithDiagnostics(self::document($quote));
        self::assertSame(2, substr_count($result->source, '> | \`c\` ^\[n] | `v` | x %% qy |' . "\n"));
    }

    /**
     * @return array<string, mixed>
     */
    private static function lossy(): array
    {
        return self::comment('line', 'a ');
    }

    public function testAnEmptyCellHidesNoEscape(): void
    {
        $note = [self::text('`c` ^[n]')];
        $table = self::table([$note, [], $note], [[self::text('q')], [self::lossy()], [self::text('p')]]);
        $result = (new Writer())->writeWithDiagnostics(self::document($table));
        self::assertSame('| \`c\` ^\[n] | | \`c\` ^\[n] |' . "\n| q | %% a | p |\n", $result->source);
        self::assertSame([self::ROWS . '1/children/1/children/0/children/0/value'], self::paths($result->diagnostics));
    }

    public function testACommentBelowTheRowsStays(): void
    {
        $note = [self::text('`c` ^[n]')];
        $table = self::table([$note, $note], [[self::text('q')], [self::lossy()]]);
        $table['children'][] = self::comment('line', 'after');
        $result = (new Writer())->writeWithDiagnostics(self::document($table));
        self::assertSame('| \`c\` ^\[n] | \`c\` ^\[n] |' . "\n| q | %% a |\n%% after\n", $result->source);
    }

    public function testARowOverTwoLinesIsWrittenAgainInAQuotedList(): void
    {
        $note = self::text('`c` ^[n]');
        $table = self::table(
            [[self::text('q')], [self::lossy()]],
            [[$note, ['type' => 'hard_break'], self::text('b')], [$note]],
        );
        $item = ['type' => 'list_item', 'children' => [$table]];
        $list = ['type' => 'list', 'marker' => ['kind' => 'bullet', 'char' => '-'], 'spacing' => 'tight', 'children' => [$item]];
        $quote = ['type' => 'block_quote', 'children' => [$list]];
        $result = (new Writer())->writeWithDiagnostics(self::document($quote));
        self::assertSame("> - | q | %% a |\n>   " . '| \`c\` ^\[n]\ | \`c\` ^\[n] |' . "\n>   + b | |\n", $result->source);
        self::assertCount(1, $result->diagnostics);
    }

    public function testTheSecondOfTwoCodeSpansIsReportedAlone(): void
    {
        $result = (new Writer())->writeWithDiagnostics(self::document(self::table([[self::code('a'), self::code('b')]])));
        self::assertSame("| `ab` |\n", $result->source);
        self::assertSame([self::ROWS . '0/children/0/children/0/children/1'], self::paths($result->diagnostics));
    }

    public function testASpanInAnotherRowKeepsNoRowFromBeingWrittenAgain(): void
    {
        $note = [self::text('`c` ^[n]')];
        $table = self::table([[self::link()], [self::code('x|y')], $note], [$note, [self::text('_u_')], $note]);
        $spanning = [

            'type' => 'table_cell',
            'header' => false,
            'colspan' => 2,
            'children' => [
                ['type' => 'cell_paragraph', 'children' => [self::text('q')]],
            ],
        ];
        $mark = ['type' => 'table_cell', 'header' => false, 'span' => 'colspan', 'children' => []];
        $last = [

            'type' => 'table_cell',
            'header' => false,
            'children' => [
                ['type' => 'cell_paragraph', 'children' => [self::text('w')]],
            ],
        ];
        $table['children'][0]['children'][] = ['type' => 'table_row', 'children' => [$spanning, $mark, $last]];
        $result = (new Writer())->writeWithDiagnostics(self::document($table));
        self::assertStringContainsString("\n" . '| \`c\` ^\[n] | \_u_ | \`c\` ^\[n] |' . "\n| q | < | w |\n", $result->source);
    }

    public function testTheRowsBelowATallCellKeepItsMark(): void
    {
        $note = [self::text('`c` ^[n]')];
        $table = self::table([$note, $note], [$note], [$note], [$note, [self::link()]]);
        $table['children'][0]['children'][0]['children'][0]['rowspan'] = 3;
        $result = (new Writer())->writeWithDiagnostics(self::document($table));
        $cell = '\`c\` ^\[n]';
        self::assertStringStartsWith("| {$cell} | {$cell} |\n| ^ | {$cell} |\n| ^ | {$cell} |\n| {$cell} |", $result->source);
    }

    public function testTheBlanksInFrontOfASoftBreakAreDropped(): void
    {
        $table = self::table([[self::text('a '), ['type' => 'soft_break'], self::text('b')], [self::text('c')]]);
        $result = (new Writer())->writeWithDiagnostics(self::document($table));
        self::assertSame("| a b | c |\n", $result->source);
        self::assertSame([self::ROWS . '0/children/0/children/0/children/1'], self::paths($result->diagnostics));
    }

    public function testAnAlignedTableStaysAligned(): void
    {
        $note = [self::text('`c` ^[n]')];
        $table = self::table([$note, $note], [[self::text('q')], [self::lossy()]]);
        $result = (new Writer())->writeWithDiagnostics(self::document($table), null, ['alignTables' => true]);
        self::assertSame('| \`c\` ^\[n] | \`c\` ^\[n] |' . "\n| q           | %% a        |\n", $result->source);
    }

    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $diagnostics
     *
     * @return array<string|null>
     */
    private static function paths(array $diagnostics): array
    {
        return array_map(static fn (Diagnostic $entry): ?string => $entry->path, $diagnostics);
    }
}
