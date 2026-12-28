<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Writer;

use MarkupCarve\Carve\Carve;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * C2-W-124, markup-carve/carve#8905: a cell that reads back behind a joined one has no report.
 *
 * @phpstan-type Json array<string, mixed>
 */
final class StandingCells8905Test extends TestCase
{
    /**
     * @param int $columns
     * @param array<array<Json>> $rows
     * @param array<string> $losses The reports of the table, each as its kind and its place.
     * @param string|null $line The first line of the source.
     */
    #[DataProvider('tables')]
    public function testOnlyALostCellHasAReport(int $columns, array $rows, array $losses, ?string $line = null): void
    {
        $body = array_map(static fn (array $cells): array => ['type' => 'table_row', 'children' => $cells], $rows);
        $table = [
            'type' => 'table',
            'columns' => array_fill(0, $columns, ['type' => 'table_column']),
            'children' => [['type' => 'table_body', 'children' => $body]],
        ];
        $written = Carve::writeWithDiagnostics(Carve::decodeTree((string)json_encode([
            'type' => 'document',
            'astVersion' => '3.0',
            'children' => [
                $table,
                ['type' => 'link_reference_definition', 'href' => 'a|b', 'key' => 'ref', 'namespace' => 'link'],
            ],
        ])));
        $found = [];
        foreach ($written->diagnostics as $entry) {
            $place = str_replace('children/', '', substr((string)$entry->path, strlen('/children/0/children/0/children/')));
            $found[] = explode('-', $entry->code->value)[0] . ' ' . $place;
        }

        $this->assertSame($losses, $found);
        if ($line !== null) {
            $this->assertSame($line, explode("\n", $written->source)[0]);
        }
    }

    /**
     * @return iterable<string, array{0: int, 1: array<array<Json>>, 2: array<string>, 3?: string}>
     */
    public static function tables(): iterable
    {
        $link = self::link();
        $less = ['type' => 'table_cell', 'header' => false, 'span' => 'colspan', 'children' => []];
        [$w, $x] = [self::words('w'), self::words('x')];
        $joined = ['structure 0/0/0', 'structure 0/1'];

        yield 'CC-9467' => [
            8,
            [[self::link(['colspan' => 4]), $link, $w, $link, $w], self::below(8)],
            ['field 0/0/colspan', ...$joined],
            '| [x](a`b) | < | < | < | [x](a`b) | w | [x](a`b) | w |',
        ];

        yield 'no span' => [5, [[$link, $link, $w, $link, $w], self::below(5)], [...$joined, 'structure 0/1/0/0']];

        yield 'a joined cell in place of one that reads back' => [
            3, [[$link, self::words('`'), self::words('x`')], self::below(3)], [...$joined, 'field 0/1/0/0/value'],
        ];

        foreach (['count' => [[], 2], 'mark' => [[$less], 3]] as $kind => [$marks, $next]) {
            yield "a joined cell whose column span is a $kind" => [
                7,
                [[$link, self::words('w', ['colspan' => 2]), ...$marks, $link, $w, $w, $w], self::below(7)],
                [...$joined, "structure 0/$next/0/0"],
            ];
        }

        yield 'a mark that stands behind a joined cell' => [
            4, [[$link, self::link(['colspan' => 2]), $less, $x], self::below(4)], ['structure 0/0/0', 'field 0/1', 'structure 0/1/0'],
        ];

        yield 'a cell that gains the row span of another one' => [
            5,
            [[$link, $link, self::words('r', ['rowspan' => 2]), self::words('v'), self::words('u')], self::below(4)],
            [...$joined, 'structure 0/1/0/0', 'field 0/2/rowspan', 'field 0/3/0/0/value'],
        ];

        foreach (['align' => 'right', 'header' => true, 'attrs' => ['id' => 'q']] as $field => $value) {
            yield "the field $field behind a joined cell" => [
                5,
                [[$link, $link, $w, self::words('v', [$field => $value]), self::words('u')], self::below(5)],
                [...$joined, 'structure 0/1/0/0'],
            ];
        }

        yield 'a cell between two joins' => [
            5,
            [[$link, $link, $w, $link, $link], self::below(5)],
            ['structure 0/0/0', 'structure 0/1/0/0', 'structure 0/3', 'structure 0/4/0/0'],
        ];

        $abc = [self::words('a'), self::words('b'), self::words('c', ['rowspan' => 2])];
        $caret = ['type' => 'table_cell', 'header' => false, 'span' => 'rowspan', 'children' => []];

        yield 'a `^` that joins another cell than its own' => [
            3, [$abc, [$link, $link, $caret]], ['structure 1/0/0', 'field 1/1', 'structure 1/1/0', 'structure 1/2'],
        ];

        $title = ['metadata' => ['title' => [['type' => 'text', 'value' => 'a|b']]]];

        yield 'a pipe in metadata, which no source holds' => [
            4, [[self::link($title), $link, $w, $x], self::below(4)], ['field 0/0/metadata', ...$joined, 'structure 0/1/0/0'],
        ];

        $use = ['type' => 'link', 'href' => 'a|b', 'key' => 'ref', 'namespace' => 'link', 'refForm' => 'full'];
        $use = self::cell($use + ['children' => [['type' => 'text', 'value' => 'r']]], []);

        yield 'a pipe in the target of a reference' => [
            4,
            [[self::link($title), $link, $use, $x], self::below(4)],
            ['field 0/0/metadata', ...$joined, 'field 0/1/0/0/href', 'field 0/1/0/0/0/value'],
        ];

        yield 'the metadata of a mark behind a joined cell' => [
            7,
            [[$link, self::words('w', ['colspan' => 2]), $title + $less, $link, $x, $w, $w], self::below(7)],
            [...$joined, 'field 0/1/0/0/value', 'field 0/2/metadata', 'structure 0/3/0/0'],
        ];
    }

    /**
     * @return array<Json>
     */
    private static function below(int $count): array
    {
        return array_map(static fn (string $value): array => self::words($value), array_slice(range('k', 'u'), 0, $count));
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
