<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Test\Support\Opts;
use MarkupCarve\Carve\Writer\Writer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-L-035: a row whose generated continuation rows would hold more than 10,000 empty cells writes their breaks as spaces
 * (carve#8807). C2-W-088: the texts behind a lost break or blank of a cell keep their escapes (carve#8805).
 */
final class TableRowLimit8807Test extends TestCase
{
    /**
     * @var list<string>
     */
    private const TOKENS = ['*x*', '[z](u)', '#t', '~s~', '^[n]', '`c`', '{=h=}', '/e/', '<http://a.b/>'];

    /**
     * @return array<string, mixed>
     */
    private static function text(string $value): array
    {
        return ['type' => 'text', 'value' => $value];
    }

    /**
     * @param list<list<array<string, mixed>>> ...$rows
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

        return [

            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [
                    'type' => 'table',
                    'columns' => array_fill(0, count($rows[0]), ['type' => 'table_column']),
                    'children' => [
                        [

                            'type' => 'table_body',
                            'children' => array_map(static fn (array $row): array => [
                                'type' => 'table_row',
                                'children' => array_map($cell, $row),
                            ], $rows),
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function breaks(int $count): array
    {
        $nodes = [self::text('a')];
        for ($at = 0; $at < $count; $at++) {
            array_push($nodes, ['type' => 'hard_break'], self::text('a'));
        }

        return $nodes;
    }

    /**
     * @return list<list<array<string, mixed>>>
     */
    private static function blank(int $count): array
    {
        return array_fill(0, $count, [['type' => 'code', 'value' => 'v']]);
    }

    /**
     * @return array{int, int} The continuation rows and the lost nodes.
     */
    private static function written(array $tree): array
    {
        $result = (new Writer())->writeWithDiagnostics($tree);

        return [substr_count("\n" . $result->source, "\n+"), count($result->diagnostics)];
    }

    public function testARowKeepsTenThousandEmptyCellsAndIsJoinedAboveThem(): void
    {
        self::assertSame([100, 0], self::written(self::table([self::breaks(100), ...self::blank(100)])));
        self::assertSame([0, 100], self::written(self::table([self::breaks(100), ...self::blank(101)])));
        self::assertSame([0, 100], self::written(self::table([...self::blank(101), self::breaks(100)])));
    }

    public function testACellFilledByABreakIsNotEmpty(): void
    {
        self::assertSame([101, 0], self::written(self::table([self::breaks(101), self::breaks(101), ...self::blank(99)])));
        self::assertSame([0, 202], self::written(self::table([self::breaks(101), self::breaks(101), ...self::blank(100)])));
    }

    public function testASoftBreakIsNoContentBehindAHardBreak(): void
    {
        $cell = [...self::breaks(99), ['type' => 'hard_break'], ['type' => 'soft_break']];
        self::assertSame([99, 1], self::written(self::table([$cell, ...self::blank(101)])));
    }

    public function testTheBreaksOfARubyInACellWithBlocksCount(): void
    {
        $tree = self::table([[self::text('x')], ...self::blank(200)]);
        $ruby = [

            'type' => 'ruby',
            'pairs' => [
                ['type' => 'ruby_pair', 'base' => self::breaks(200), 'annotation' => [self::text('r')]],
            ],
        ];
        $tree['children'][0]['children'][0]['children'][0]['children'][0]['children'] = [
            ['type' => 'paragraph', 'children' => [$ruby]], ['type' => 'paragraph', 'children' => [self::text('y')]],
        ];
        self::assertSame(0, self::written($tree)[0]);
    }

    public function testTheColumnsOfASpanCount(): void
    {
        $rows = static fn (int $columns): int => substr_count(Carve::importDocument(
            '<table><tr><td colspan="' . $columns . '">a' . str_repeat('<br>a', 100) . '</td></tr></table>',
            ...Opts::import(['from' => 'html']),
        )->source, "\n+");
        self::assertSame(100, $rows(101));
        self::assertSame(0, $rows(102));
    }

    public function testTheOtherRowsStayAndNoMarkIsSplit(): void
    {
        $strong = ['type' => 'strong', 'children' => [self::text('b'), ['type' => 'hard_break'], self::text('c')]];
        $lines = explode("\n", (new Writer())->writeWithDiagnostics(self::table(
            [[...self::breaks(100), $strong, ['type' => 'hard_break']], ...self::blank(101)],
            [[self::text('d'), ['type' => 'hard_break'], self::text('e')], ...self::blank(101)],
        ))->source);
        self::assertStringContainsString('{*b c*}\\ ', $lines[0]);
        self::assertStringStartsWith('| d\\ |', $lines[1]);
        self::assertStringStartsWith('+ e |', $lines[2]);
    }

    public function testACellWithBlocksInTheTableDoesNotSplitTheMarksOfARowPastTheLimit(): void
    {
        $strong = ['type' => 'strong', 'children' => self::breaks(100)];
        $tree = self::table([[$strong], ...self::blank(101)], [[self::text('x')], ...self::blank(101)]);
        $tree['children'][0]['children'][0]['children'][1]['children'][0]['children'] = [
            ['type' => 'paragraph', 'children' => [self::text('x')]], ['type' => 'paragraph', 'children' => [self::text('y')]],
        ];
        $result = (new Writer())->writeWithDiagnostics($tree);
        self::assertStringStartsWith('| *' . str_repeat('a ', 100) . 'a* |', $result->source);
        self::assertCount(101, $result->diagnostics);
    }

    public function testARubyInSmallCapsAndAFallbackCount(): void
    {
        $ruby = [

            'type' => 'ruby',
            'pairs' => [
                ['type' => 'ruby_pair', 'base' => self::breaks(200), 'annotation' => [self::text('r')]],
            ],
        ];
        $extension = ['type' => 'inline_extension', 'name' => 'org.example.k', 'version' => '1', 'children' => []];
        $source = ['form' => 'inline', 'name' => 'k', 'body' => ']x['];
        $nodes = [
            ['type' => 'small_caps', 'children' => [$ruby]],
            [...$extension, 'fallback' => self::breaks(200)],
            [...$extension, 'fallback' => self::breaks(200), 'source' => $source],
        ];
        foreach ($nodes as $node) {
            self::assertSame(0, self::written(self::table([[$node], ...self::blank(200)]))[0]);
        }
    }

    public function testASpanMarkBehindAJoinedBreakIsEscaped(): void
    {
        $row = [[['type' => 'hard_break'], self::text('^')], ...self::blank(10_001)];
        self::assertStringStartsWith('|  \\^ |', (new Writer())->writeWithDiagnostics(self::table($row))->source);
    }

    public function testMemoryDoesNotGrowWithTheSquareOfTheBreaksInAMark(): void
    {
        $strong = ['type' => 'strong', 'children' => self::breaks(4000)];
        $tree = self::table([[$strong], ...self::blank(101)]);
        memory_reset_peak_usage();
        $before = memory_get_usage();
        self::assertSame([0, 4000], self::written($tree));
        self::assertLessThan(200_000_000, memory_get_peak_usage() - $before);
    }

    public function testABlankInFrontOfAnAttributeWithALineFeedIsWritten(): void
    {
        $strong = ['type' => 'strong', 'attrs' => ['keyValues' => [['a', "x\ny"]]], 'children' => [self::text('s')]];
        $nodes = [self::text('b'), ['type' => 'hard_break'], self::text(' '), $strong, self::text(' *x*')];
        $tree = ['type' => 'document', 'astVersion' => '3.0', 'children' => [['type' => 'paragraph', 'children' => $nodes]]];
        self::assertSame("b\\\n *s*{a=\"x y\"} \\*x*\n", (new Writer())->writeWithDiagnostics($tree)->source);
    }

    public function testTheContinuationRowsOfASourceStay(): void
    {
        $source = '| a\\ |' . str_repeat(' |', 101) . "\n" . str_repeat("+ a\\ |\n", 99) . "+ a |\n";
        self::assertSame(100, substr_count(Carve::format($source), "\n+"));
    }

    public function testTheImportedCellOfTheReportKeepsItsEscapes(): void
    {
        $result = Carve::importDocument(
            '<table><tr><td><b>Bob<br></b> <i>CEO</i> #tag *x* [z](u)</td></tr></table>',
            ...Opts::import(['from' => 'html']),
        );
        self::assertSame("| *Bob*\\ |\n+ /CEO/ \\#tag \\*x* \\[z](u) |\n", $result->source);
        self::assertSame(
            ['structure-unspellable', 'field-unspellable'],
            array_map(static fn ($entry): string => $entry->code->value, $result->diagnostics),
        );
    }

    /**
     * @return iterable<string, array{string, list<array<string, mixed>>}>
     */
    public static function gaps(): iterable
    {
        $comment = ['type' => 'comment', 'form' => 'braced', 'value' => 'c'];
        foreach (['table', 'paragraph'] as $host) {
            yield "$host, nothing" => [$host, []];
            yield "$host, a blank" => [$host, [self::text(' ')]];
            yield "$host, a comment" => [$host, [$comment]];
            yield "$host, a blank and a comment" => [$host, [self::text("\t"), $comment, self::text(' ')]];
        }
    }

    /**
     * @param string $host
     * @param list<array<string, mixed>> $gap
     */
    #[DataProvider('gaps')]
    public function testEveryTextBehindTheBreakStaysText(string $host, array $gap): void
    {
        foreach (['emphasis', 'strong', 'strike', 'small_caps', 'inline_footnote'] as $type) {
            $nodes = [['type' => $type, 'children' => [self::text('Bob'), ['type' => 'hard_break']]], ...$gap];
            foreach (self::TOKENS as $token) {
                array_push($nodes, ['type' => 'emphasis', 'children' => [self::text('E')]], self::text(" $token ."));
            }
            $tree = $host === 'table' ? self::table([$nodes, [self::text('y')]])
                : ['type' => 'document', 'astVersion' => '3.0', 'children' => [['type' => 'paragraph', 'children' => $nodes]]];
            $source = (new Writer())->writeWithDiagnostics($tree)->source;
            $read = Carve::encodeTree(Carve::parse($source, null, false));
            foreach (self::TOKENS as $token) {
                $text = json_encode(" $token .", JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
                self::assertStringContainsString($text, $read, "$type: $source");
            }
        }
    }

    /**
     * @return iterable<string, array{list<array<string, mixed>>, string, int}>
     */
    public static function lostBreaks(): iterable
    {
        $soft = ['type' => 'soft_break'];
        $strong = ['type' => 'strong', 'children' => [self::text('s')]];

        yield 'text behind a soft break' => [[self::text('B'), $soft, $strong, self::text(' #a *b* c')], "| B *s* \\#a \\*b* c | y |\n", 1];
        yield 'text behind a line comment' => [
            [self::text('B'), ['type' => 'comment', 'form' => 'line', 'value' => 'c'], ['type' => 'hard_break'], self::text('#a *b* c')],
            "| B %% c\\ | y |\n+ \\#a \\*b* c | |\n",
            2,
        ];

        $caps = ['type' => 'small_caps', 'children' => [$soft, self::text('q'), ['type' => 'hard_break']]];

        yield 'a soft break that starts small caps' => [[$caps, self::text('a *c* d')], "|  q\\ | y |\n+ a \\*c* d | |\n", 2];
        yield 'a soft break alone' => [[$soft], "|   | y |\n", 1];
        yield 'a soft break at the end' => [[self::text('a'), $soft], "| a  | y |\n", 1];
        yield 'a soft break in front of a text' => [[$soft, self::text('x')], "|  x | y |\n", 1];

        $hard = ['type' => 'hard_break'];
        $ruby = static fn (array $base): array => [

            'type' => 'ruby',
            'pairs' => [
                ['type' => 'ruby_pair', 'base' => $base, 'annotation' => []],
            ],
        ];

        yield 'a soft break in front of a hard break' => [
            [$soft, $hard, self::text('[z](u) *b*')],
            "|  \\ | y |\n+ \\[z](u) \\*b* | |\n",
            1,
        ];

        yield 'two soft breaks in front of a hard break' => [
            [$soft, $soft, $hard, self::text('`c` *b*')],
            "|   \\ | y |\n+ \\`c` \\*b* | |\n",
            2,
        ];

        yield 'a blank and a soft break that start a ruby base' => [
            [$hard, $ruby([self::text("\t"), ['type' => 'small_caps', 'children' => [$soft]]]), self::text('*x*')],
            "| \\ | y |\n+ ()\\*x* | |\n",
            4,
        ];

        yield 'a soft break in front of a span mark' => [[$soft, self::text('^')], "|  \\^ | y |\n", 1];
        yield 'a hard break and a soft break in front of quotes' => [
            [self::text('a'), $hard, $soft, self::text("'q' *x*")],
            "| a\\ | y |\n+ \\'q\\' \\*x* | |\n",
            1,
        ];

        yield 'a soft break that starts the ruby of a cell' => [[$ruby([$soft, self::text('b')])], "|  b() | y |\n", 2];
        yield 'a blank that starts the ruby of a cell' => [[$ruby([self::text(' b')])], "|  b() | y |\n", 2];
    }

    /**
     * @param list<array<string, mixed>> $children
     * @param string $source
     * @param int $losses
     */
    #[DataProvider('lostBreaks')]
    public function testALostBreakIsReportedOnce(array $children, string $source, int $losses): void
    {
        $result = (new Writer())->writeWithDiagnostics(self::table([$children, [self::text('y')]]));
        self::assertSame($source, $result->source);
        self::assertCount($losses, $result->diagnostics);
    }
}
