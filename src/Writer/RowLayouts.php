<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableRow;

/**
 * The `RowLayout` of the rows of a tree, made for a whole table at once.
 *
 * @internal
 */
final class RowLayouts
{
    /**
     * By table path and row path.
     *
     * @var array<string, array<string, \MarkupCarve\Carve\Writer\RowLayout>>
     */
    private array $tables = [];

    public function __construct(private readonly NodeRead $read)
    {
    }

    public function of(HeldRow $row): ?RowLayout
    {
        $this->tables[$row->tablePath] ??= $this->in($row->table, $row->tablePath);

        return $this->tables[$row->tablePath][$row->path] ?? null;
    }

    /**
     * @return array<string, \MarkupCarve\Carve\Writer\RowLayout> By row path.
     */
    public function in(Table $table, string $path): array
    {
        $marked = SpanMarks::of($this->read, $table, $path)->rows ?? [];
        $layouts = [];
        foreach ($this->read->childList($table) as $g => $group) {
            if ($group instanceof Comment) {
                continue;
            }
            $rows = [];
            foreach ($this->read->childList($group) as $r => $row) {
                if ($row instanceof TableRow) {
                    $rowPath = "$path/children/$g/children/$r";
                    $rows[$rowPath] = $this->cells($row, $rowPath, $marked[$rowPath] ?? null);
                }
            }
            $layouts += $this->group($rows);
        }

        return $layouts;
    }

    /**
     * The written cells of a row: whether each is the mark of a row span, whether it is any mark, and its place in the
     * supplied row, null for an added mark.
     *
     * @param \MarkupCarve\Carve\Ast\Node\TableRow $row
     * @param string $path
     * @param array<array{\MarkupCarve\Carve\Ast\Node, string}>|null $marked The cells with the added marks.
     *
     * @return array<int, array{bool, bool, int|null}>
     */
    private function cells(TableRow $row, string $path, ?array $marked): array
    {
        $cells = [];
        if ($marked === null) {
            foreach ($row->children as $at => $cell) {
                $span = $this->read->span($cell);
                $cells[] = [$span === 'rowspan', $span !== null, $at];
            }

            return $cells;
        }
        $seen = [];
        foreach ($marked as [$cell, $place]) {
            // An added mark has the path of its covering cell, in front of it or in a row above.
            $isOwn = !isset($seen[$place]) && str_starts_with($place, $path . '/');
            $seen[$place] = true;
            $span = $this->read->span($cell);
            $cells[] = [$span === 'rowspan', $span !== null, $isOwn ? (int)substr($place, (int)strrpos($place, '/') + 1) : null];
        }

        return $cells;
    }

    /**
     * @param array<string, array<int, array{bool, bool, int|null}>> $rows The written cells of the rows of a group.
     *
     * @return array<string, \MarkupCarve\Carve\Writer\RowLayout>
     */
    private function group(array $rows): array
    {
        $lines = array_values($rows);
        $layouts = [];
        foreach (array_keys($rows) as $index => $path) {
            $places = [];
            $spans = [];
            $columnSpans = [];
            $columnMarks = [];
            $covering = null;
            foreach ($lines[$index] as $place => [$isRowMark, $isMark, $at]) {
                if ($isMark && !$isRowMark) {
                    $columnMarks[$place] = true;
                    if ($covering !== null) {
                        $columnSpans[$covering][] = $at;
                    }
                } else {
                    $covering = $isMark ? null : $at;
                }
                if ($at === null) {
                    continue;
                }
                $places[$at] = $place;
                $marks = $isMark ? [] : $this->marksBelow($lines, $index, $place);
                if ($marks !== []) {
                    $spans[$at] = $marks;
                }
            }
            $layouts[$path] = new RowLayout($places, count($lines[$index]), $spans, $columnSpans, $columnMarks);
        }

        return $layouts;
    }

    /**
     * The marks below the cell at `$place` of the row `$index`, down to the first row without one.
     *
     * @param array<array<array{bool, bool, int|null}>> $rows
     * @param int $index
     * @param int $place
     *
     * @return array<int|null>
     */
    private function marksBelow(array $rows, int $index, int $place): array
    {
        $marks = [];
        for ($at = $index + 1; ($rows[$at][$place][0] ?? false) === true; $at++) {
            $marks[] = $rows[$at][$place][2];
        }

        return $marks;
    }
}
