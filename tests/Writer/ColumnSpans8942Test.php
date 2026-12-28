<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Carve;
use MarkupCarve\Carve\Writer\ColumnMarks;
use MarkupCarve\Carve\Writer\HeldRows;
use MarkupCarve\Carve\Writer\LostColumnMark;
use MarkupCarve\Carve\Writer\NodeRead;
use MarkupCarve\Carve\Writer\RowLayouts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-117, markup-carve/carve#8942: each column span that the source of a joined row lost has one report, and one that
 * stands has none.
 *
 * @phpstan-type Json array<string, mixed>
 */
final class ColumnSpans8942Test extends TestCase
{
    /**
     * @param array<array<Json>> $rows
     * @param array<string> $losses The reports of spans, each as its row, its cell and the field.
     * @param string|null $line The first line of the source.
     */
    #[DataProvider('tables')]
    public function testOnlyALostSpanHasAReport(array $rows, array $losses, ?string $line = null): void
    {
        $written = Carve::writeWithDiagnostics(self::tree($rows));
        $found = [];
        foreach ($written->diagnostics as $entry) {
            if (str_ends_with((string)$entry->path, 'span')) {
                $this->assertSame('field-unspellable', $entry->code->value);
                $found[] = str_replace(['/children/0/children/0/children/', 'children/'], '', (string)$entry->path);
            }
        }

        $this->assertSame($losses, $found);
        if ($line !== null) {
            $this->assertSame($line, explode("\n", $written->source)[0]);
        }
    }

    /**
     * @return iterable<string, array{0: array<array<Json>>, 1: array<string>, 2?: string}>
     */
    public static function tables(): iterable
    {
        $link = self::link();
        $less = self::less();
        $tag = self::tag('a|b');
        $note = self::words('`c` ^[n]');
        $tick = self::words('a`b');
        $z = self::words('z');
        $two = ['colspan' => 2];

        yield 'escapes that give back one joined cell and join others' => [
            [[$link, self::words('a`1', $two), $less, self::words('a`2'), self::link($two), $less, $note], self::below(7)],
            ['0/5/span'],
            '| [x](a`b) | a\\`1 | < | a\\`2 | [x](a`b) | < | \\`c\\` \\^[n] |',
        ];

        $joined = self::cell([
            ['type' => 'tag', 'name' => 'a|b'],
            ['type' => 'text', 'value' => ' '],
            ['type' => 'link', 'href' => 'a`b', 'children' => [['type' => 'text', 'value' => 'x']]],
        ]);

        yield 'a tag that gives the source a mark of its own' => [
            [[self::tag('a|<|b'), $link, $joined, self::tag('a|<'), self::link(['colspan' => 2]), $less, $tag, $z, $link], self::below(9)],
            ['0/5/span'],
            '| #a|<|b | [x](a`b) | #a|b [x](a`b) | #a|< | [x](a`b) | < | #a|b | z | [x](a`b) |',
        ];

        yield 'a cell in a join that reads the same as the one behind it' => [
            [[$link, self::words('x', $two), $less, $link, self::words("x\n", $two), $less], self::below(6)],
            ['0/2/span'],
        ];

        yield 'a part of a split cell with more than a mark' => [
            [[self::cell([['type' => 'tag', 'name' => 'a|<b']], $two), $less, $link, $link], [$link, $note, $tick, $z], self::below(4)],
            [],
        ];

        yield 'a row whose first cell holds all others and whose marks have a copy behind it' => [
            [[self::link($two), $less, $tag, $z, $note, self::words('z', $two), $less, $z, $tick], self::below(9)],
            [],
        ];

        foreach (['count' => [], 'mark' => [$less]] as $kind => $marks) {
            yield "a $kind behind a join with a cell that lost a pipe" => [
                [[self::link($two), $less, $tag, $note, $tick, self::words('z', $two), ...$marks, self::words('w')], self::below(8)],
                ['0/1/span'],
            ];
        }

        yield 'a count that lost more than one mark' => [
            [[self::link(['colspan' => 4]), $link, self::words('w'), $link, self::words('w')], self::below(8)],
            ['0/0/colspan'],
            '| [x](a`b) | < | < | < | [x](a`b) | w | [x](a`b) | w |',
        ];

        yield 'a mark that joins nothing beside a row with an escape' => [
            [[$less, self::words('x'), self::words('y')], [$link, $note, $tick]],
            ['0/0/span'],
        ];

        yield 'a mark whose cell has no count' => [
            [[self::words('a'), $less, self::cell([['type' => 'code', 'value' => 'x']])]],
            ['0/0/colspan'],
            '| a | < | `x` |',
        ];

        yield 'a tag that is a `<`' => [
            [[self::tag('<'), self::words('x', $two), $less, self::words('<')]],
            [],
            '| #< | x | < | \\< |',
        ];

        yield 'a mark that also lost its header' => [
            [[['header' => true] + self::link($two), $less, ['header' => true] + $note, ['header' => true] + $tag]],
            ['0/1/span'],
        ];

        $behind = [
            ['type' => 'link', 'href' => 'a`b', 'children' => [['type' => 'text', 'value' => 'x']]],
            ['type' => 'text', 'value' => ' <'],
        ];

        yield 'a `<` behind a link in a join' => [
            [[self::words('w', $two), $less, $link, self::cell($behind)]],
            [],
            '| w | < | [x](a`b) | [x](a`b) < |',
        ];

        yield 'a `<` behind a link in a join that takes in a mark' => [
            [[$link, self::words('w', $two), $less, self::cell($behind), self::words('v', $two), $less, self::tag('a|b|c|d')]],
            ['0/2/span'],
        ];

        $broken = [['type' => 'text', 'value' => 'y'], ['type' => 'soft_break'], ['type' => 'text', 'value' => '<']];

        yield 'a `<` behind a soft break' => [
            [[self::words('<'), self::words('z', $two), $less, self::cell($broken), $tag]],
            [],
            '| \\< | z | < | y < | #a|b |',
        ];

        $strong = ['type' => 'strong', 'children' => [['type' => 'text', 'value' => 'a |'], ['type' => 'text', 'value' => '<']]];

        yield 'a pipe and a `<` in two texts of a mark' => [
            [[self::cell([$strong]), self::words('z', $two), $less, $link, $link]],
            [],
        ];

        yield 'marks behind a split cell in a source without a backtick' => [
            [[self::cell([['type' => 'tag', 'name' => 'a|b']], ['colspan' => 3]), $less, $less, $z]],
            [],
            '| #a|b | < | < | z |',
        ];

        yield 'two joins' => [
            [[self::link(['colspan' => 2]), $less, $link, $less, $link, $less, $link, $less], self::below(8)],
            ['0/1/span'],
        ];
    }

    /**
     * @param array<Json> $row
     * @param array<Json> $read The cells that its source reads as.
     * @param array<int> $places The places of the lost marks.
     */
    #[DataProvider('rows')]
    public function testTheMarksOfARowAreMatchedInTheirOrder(array $row, array $read, array $places): void
    {
        $nodes = new NodeRead();
        $held = (new HeldRows($nodes, self::tree([$row])))->rows[0];
        $layout = (new RowLayouts($nodes))->of($held);
        $this->assertNotNull($layout);
        $lost = (new ColumnMarks())->lost($layout, $held->row, self::row($read));

        $this->assertSame($places, array_map(static fn (LostColumnMark $mark): ?int => $mark->mark, $lost));
    }

    /**
     * @return iterable<string, array{array<Json>, array<Json>, array<int>}>
     */
    public static function rows(): iterable
    {
        $mark = self::less();
        [$a, $b, $x, $z] = [self::words('a'), self::words('b'), self::words('x'), self::words('z')];
        $cut = self::tag('a');
        $pipe = self::tag('a|b');
        $code = static fn (string $value): array => self::cell([['type' => 'code', 'value' => $value]]);

        yield 'a join that holds as many pipes as its cells lost' => [
            [$pipe, $b, $z, $mark, $a, $mark, $x], [$code('q'), $z, $mark, $code('a | < | x')], [5],
        ];

        yield 'a mark that a split cell adds' => [
            [self::tag('a|<|c'), $a, $mark, $b], [$cut, $mark, self::words('c'), $code('a | < | b')], [2],
        ];

        yield 'marks beside a cell that both rows hold' => [
            [$a, $mark, $pipe, $mark, $mark, $z], [$a, $mark, $cut, $b, $mark, $mark, $z], [],
        ];

        yield 'the marks of a head row' => [
            [$z, $mark, $a, $mark, $b, $mark, $x], [$z, $mark, $code('a |= < |= b'), $mark, $x], [3],
        ];

        yield 'a cell that adds a mark and one that loses one' => [
            [
                $z,
                self::cell([['type' => 'tag', 'name' => 'a|<'], ['type' => 'text', 'value' => ' b']]),
                $a,
                $mark,
                $mark,
                $b,
                self::cell([['type' => 'tag', 'name' => 'a|'], ['type' => 'text', 'value' => ' <']]),
            ],
            [$z, $cut, self::words('< b'), $code('a | < | < | b'), self::words('#a'), $mark],
            [3, 4],
        ];

        yield 'as many cells with a split one and a join' => [
            [$z, $a, self::tag('q|<'), $mark, self::tag('a|<|b')], [$z, $code('a | < | x'), $cut, $mark, $b], [3],
        ];

        yield 'another `<` of a text' => [
            [$z, self::words('x < y | w'), $mark, self::words('| < | r'), $a, $b],
            [$z, self::words('x < y | w'), $mark, self::words('| < | r'), $code('a | b')],
            [],
        ];

        foreach (["\t<", '=<', '= <'] as $value) {
            yield 'the text ' . json_encode($value) . ' behind a pipe' => [
                [$z, self::cell([['type' => 'tag', 'name' => 'a|'], ['type' => 'text', 'value' => $value]]), $a, $mark, $b],
                [$z, self::words('#a'), $mark, $code('a | < | b')],
                [3],
            ];
        }

        yield 'marks around a split cell that lost a part' => [
            [$a, $mark, self::tag('a|<|<|b'), $z, $mark, $b], [$a, $mark, $cut, $mark, $z, $mark, $b], [],
        ];
    }

    /**
     * @param array<array<Json>> $rows
     */
    private static function tree(array $rows): Document
    {
        $body = array_map(static fn (array $cells): array => ['type' => 'table_row', 'children' => $cells], $rows);
        $width = 0;
        foreach ($rows[0] as $at => $cell) {
            $isMarked = ($rows[0][$at + 1]['span'] ?? null) === 'colspan';
            $width += $isMarked || !is_int($cell['colspan'] ?? null) ? 1 : $cell['colspan'];
        }

        return Carve::decodeTree((string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                [
                    'type' => 'table',
                    'columns' => array_fill(0, $width, ['type' => 'table_column']),
                    'children' => [['type' => 'table_body', 'children' => $body]],
                ],
            ],
        ]));
    }

    /**
     * @param array<Json> $cells
     */
    private static function row(array $cells): TableRow
    {
        $table = self::tree([$cells])->children[0];
        self::assertInstanceOf(Table::class, $table);
        $row = $table->children[0]->children[0] ?? null;
        self::assertInstanceOf(TableRow::class, $row);

        return $row;
    }

    /**
     * @return array<Json>
     */
    private static function below(int $count): array
    {
        return array_map(static fn (string $value): array => self::words($value), array_slice(str_split('pqrstuvwy'), 0, $count));
    }

    /**
     * @return Json
     */
    private static function less(): array
    {
        return ['type' => 'table_cell', 'header' => false, 'span' => 'colspan', 'children' => []];
    }

    /**
     * @return Json
     */
    private static function tag(string $name): array
    {
        return self::cell([['type' => 'tag', 'name' => $name]]);
    }

    /**
     * @param string $value
     * @param array $fields
     *
     * @return Json
     */
    private static function words(string $value, array $fields = []): array
    {
        return self::cell([['type' => 'text', 'value' => $value]], $fields);
    }

    /**
     * @param array $fields
     *
     * @return Json
     */
    private static function link(array $fields = []): array
    {
        return self::cell([['type' => 'link', 'href' => 'a`b', 'children' => [['type' => 'text', 'value' => 'x']]]], $fields);
    }

    /**
     * @param array<Json> $nodes
     * @param array $fields
     *
     * @return Json
     */
    private static function cell(array $nodes, array $fields = []): array
    {
        $paragraph = ['type' => 'cell_paragraph', 'children' => $nodes];

        return ['type' => 'table_cell', 'header' => false, 'children' => [$paragraph], ...$fields];
    }
}
