<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117, markup-carve/carve#8905: each cell that a code span joins to another one has a report, and so has each row span
 * that the join cuts short.
 *
 * @phpstan-type Json array<string, mixed>
 */
final class JoinedCells8905Test extends TestCase
{
    /**
     * @var string
     */
    private const NOTE = '`c` ^[n]';

    /**
     * @var array<string>
     */
    private const JOINED = ['| [x](a`b) | \\`c\\` ^\\[n] | a\\`b |', '| p | q | ^ |'];

    /**
     * @param int $columns
     * @param array<array<Json>> $rows
     * @param array<string>|null $source
     * @param array<string> $losses
     */
    #[DataProvider('tables')]
    public function testEachLossHasAReport(int $columns, array $rows, ?array $source, array $losses): void
    {
        [$lines, $found] = $this->write($columns, $rows);

        if ($source !== null) {
            $this->assertSame($source, $lines);
        }
        $this->assertSame($losses, $found);
    }

    /**
     * @return iterable<string, array{int, array<array<Json>>, array<string>|null, array<string>}>
     */
    public static function tables(): iterable
    {
        $link = self::link();
        $note = self::words(self::NOTE);
        $mark = self::mark();
        $spanned = self::words('a`b', ['rowspan' => 2]);
        [$p, $q] = [self::words('p'), self::words('q')];

        yield 'no row span' => [
            3, [[$link, $note, self::words('a`b')], [$p, $q, $q]], [self::JOINED[0], '| p | q | q |'], ['0/1'],
        ];

        yield 'CC-9458, the mark of the row span' => [
            3, [[$link, $note, $spanned], [$p, $q, $mark]], self::JOINED, ['0/1', '1/2/span'],
        ];

        yield 'CC-9459, the count alone' => [3, [[$link, $note, $spanned], [$p, $q]], self::JOINED, ['0/1', '0/2/rowspan']];
        yield 'a mark without a count' => [
            3, [[$link, $note, self::words('a`b')], [$p, $q, $mark]], self::JOINED, ['0/1', '1/2/span'],
        ];

        yield 'a mark behind a column span' => [
            3,
            [[$link, $note, $spanned], [self::words('p', ['colspan' => 2]), $mark]],
            [self::JOINED[0], '| p | < | ^ |'],
            ['0/1', '1/1/span'],
        ];

        yield 'a row span over three rows' => [
            3,
            [[$link, $note, self::words('a`b', ['rowspan' => 3])], [$p, $q, $mark], [$p, $q, $mark]],
            [...self::JOINED, self::JOINED[1]],
            ['0/1', '1/2/span', '2/2/span'],
        ];

        $rows = [
            [self::link(['rowspan' => 2]), self::words('<'), self::words('`c`'), self::link(['rowspan' => 2])],
            [$mark, self::words('`c`', ['rowspan' => 2]), self::words('x', ['rowspan' => 2]), $mark],
            [$link, $mark, $mark, self::words('`c`')],
        ];

        yield 'marks that a joined cell takes in' => [
            4, $rows, null, [
                '0/0/0', '0/1', '0/2/0/0/value', '0/3/0/0', '1/3/span', '2/1/span', '2/2/span', '2/3',
            ],
        ];

        $rows = [
            [self::words('<'), self::words('x', ['rowspan' => 3]), $link, $link],
            [$link, self::words('`c`'), self::words('y', ['rowspan' => 2])],
            [self::words('`c`'), $link],
        ];

        yield 'a row span in a row with a join of its own' => [4, $rows, null, ['0/1/rowspan', '0/2/0', '0/3', '1/1']];

        // No escape joins the cells of the last two, so the table repair names their losses.
        $rows = [
            [self::words('<'), self::words('``d'), self::link(['rowspan' => 2]), self::link(['rowspan' => 2]), self::words('p`')],
            [self::words('x'), $link, $mark, $mark, self::words('*b*')],
        ];

        yield 'the row span of a cell in front of the joined one' => [5, $rows, null, ['0/2/0', '0/3/0/0', '0/4', '1/3/span']];

        $rows = [
            [$link, self::link(['rowspan' => 2]), self::words('y', ['rowspan' => 2])],
            [self::words('x')],
            [$link, $link, self::words('<')],
        ];

        yield 'a count whose mark stands below another cell' => [
            3, $rows, null, [
                '0/0/0', '0/1/rowspan', '0/1/0/0', '0/2', '0/2/rowspan', '2/0/0', '2/1/0/0', '2/2',
            ],
        ];

        $less = ['type' => 'table_cell', 'header' => false, 'span' => 'colspan', 'children' => []];
        $tick = self::words('a`b');

        yield 'the count of a column span' => [
            4, [[self::link(['colspan' => 2]), $note, $tick], [$link, $note, $tick, $p], [$p, $q, $p, $q]],
            null, ['0/0/colspan', '0/1', '1/1'],
        ];

        yield 'the mark of a column span' => [
            4, [[self::link(['colspan' => 2]), $less, $note, $tick], [$link, $note, $tick, $p], [$p, $q, $p, $q]],
            null, ['0/1/span', '0/2', '1/1'],
        ];

        yield 'two joins in a row keep the row span between them' => [
            5, [[$link, $link, self::words('y', ['rowspan' => 2]), $link, $link], [$p, $mark, $q, $q]], null,
            ['0/0/0', '0/1/0/0', '0/2/0/0/value', '0/3', '0/4/0/0', '1/1/span'],
        ];

        yield 'a mark that reads as its text moves no row span' => [
            2, [[$mark, self::words('x', ['rowspan' => 2])], [$p, $mark]], null, ['0/0/span'],
        ];
    }

    /**
     * @param array<Json> $marks
     */
    #[DataProvider('marks')]
    public function testARowWithARowSpanKeepsItsEscapes(array $marks): void
    {
        $note = self::words(self::NOTE);

        $this->assertSame(
            [
                [
                    '| \\`c\\` ^\\[n] | \\`c\\` ^\\[n] |',
                    '| ^ | \\`c` ^\\[n] |',
                    '| \\`c\\` ^\\[n] | \\`c\\` ^\\[n] |',
                    '| [x](a`b) | \\`c` \\^[n] |',
                ],
                ['3/0/0', '3/1'],
            ],
            $this->write(
                2,
                [[self::words(self::NOTE, ['rowspan' => 2]), $note], [...$marks, $note], [$note, $note], [self::link(), $note]],
            ),
        );
    }

    /**
     * @return iterable<string, array{array<Json>}>
     */
    public static function marks(): iterable
    {
        yield 'its mark' => [[self::mark()]];
        yield 'a count alone' => [[]];
    }

    /**
     * @param int $columns
     * @param array<array<Json>> $rows
     *
     * @return array{array<string>, array<string>} The lines of the source, and each loss as its row, its cell and what is
     *   below that.
     */
    private function write(int $columns, array $rows): array
    {
        $body = array_map(static fn (array $cells): array => ['type' => 'table_row', 'children' => $cells], $rows);
        $written = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [
                    'type' => 'table',
                    'columns' => array_fill(0, $columns, ['type' => 'table_column']),
                    'children' => [['type' => 'table_body', 'children' => $body]],
                ],
            ],
        ])));
        $losses = [];
        foreach ($written->diagnostics as $entry) {
            $losses[] = str_replace(['/children/0/children/0/children/', 'children/'], '', (string)$entry->path);
        }

        return [explode("\n", rtrim($written->source, "\n")), $losses];
    }

    /**
     * @return Json
     */
    private static function mark(): array
    {
        return ['type' => 'table_cell', 'header' => false, 'span' => 'rowspan', 'children' => []];
    }

    /**
     * @param string $value
     * @param array $fields
     *
     * @return Json
     */
    private static function words(string $value, array $fields = []): array
    {
        return self::cell(['type' => 'text', 'value' => $value], $fields);
    }

    /**
     * @param array $fields
     *
     * @return Json
     */
    private static function link(array $fields = []): array
    {
        return self::cell(['type' => 'link', 'href' => 'a`b', 'children' => [['type' => 'text', 'value' => 'x']]], $fields);
    }

    /**
     * @param array $node
     * @param array $fields
     *
     * @return Json
     */
    private static function cell(array $node, array $fields): array
    {
        $paragraph = ['type' => 'cell_paragraph', 'children' => [$node]];

        return ['type' => 'table_cell', 'header' => false, 'children' => [$paragraph], ...$fields];
    }
}
