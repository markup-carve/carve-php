<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableRow;

/**
 * The source spans of the rows of one table that a continuation row joined, for a readback that recorded no source
 * layout: such a row has no position (C2-A-158).
 *
 * @internal
 */
final class JoinedRows
{
    /**
     * @return array<string, array{startOffset: int, endOffset: int}> The span of each such row, by path.
     */
    public function of(Table $table, string $path, string $source): array
    {
        $rows = $this->rows($table, $path);
        if ($table->pos === null || !in_array(false, $rows, true)) {
            return [];
        }
        $paths = array_keys($rows);
        $spans = [];
        foreach ($this->written($source, $table->pos->startOffset, $table->pos->endOffset) as $at => [$start, $end]) {
            $row = $paths[$at] ?? null;
            if ($row !== null && !$rows[$row]) {
                $spans[$row] = ['startOffset' => $start, 'endOffset' => $end];
            }
        }

        return $spans;
    }

    /**
     * @return array<string, bool> Whether each row has a position, by path in source order.
     */
    private function rows(Table $table, string $path): array
    {
        $rows = [];
        foreach ($table->children as $group => $section) {
            foreach (Support::kids($section) as $index => $row) {
                if ($row instanceof TableRow) {
                    $rows["{$path}/children/{$group}/children/{$index}"] = $row->pos !== null;
                }
            }
        }

        return $rows;
    }

    /**
     * @return list<array{int, int}> The span of each row with its continuation rows.
     */
    private function written(string $source, int $start, int $end): array
    {
        $spans = [];
        $row = -1;
        $table = substr($source, $start, $end - $start);
        preg_match_all('/^[ \t>]*+([|+][^\n]*+|`{3,}+|~{3,}+)/m', $table, $lines, PREG_OFFSET_CAPTURE);
        foreach ($lines[1] as [$line, $at]) {
            $last = $start + $at + strlen($line);
            if ($line[0] === '|') {
                $spans[++$row] = [$start + $at, $last];
            } elseif ($row < 0) {
                // A fence opens a delimited table, whose records are no rows of the source.
                return [];
            } elseif ($line[0] === '+') {
                $spans[$row] = [$spans[$row][0], $last];
            }
        }

        return array_values($spans);
    }
}
