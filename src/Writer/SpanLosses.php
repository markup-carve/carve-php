<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Diagnostics\DiagnosticCode;

/**
 * C2-W-117: the reports of the spans that a source cuts short. Joined cells take in the `<` of a column span. They move the
 * cells behind them off the column of their `^`, and the mark then belongs to another cell.
 *
 * @internal
 */
final class SpanLosses
{
    private readonly LossEntry $entries;

    private readonly NodeRead $read;

    private readonly ColumnMarks $marks;

    /**
     * @var array<string, true> The paths of the supplied tree with a report.
     */
    private array $named = [];

    /**
     * @var array<string, true> Those of a whole node.
     */
    private array $gone = [];

    /**
     * @param \MarkupCarve\Carve\Writer\FlatTables $flat The supplied tables, which hold the marks of their counts.
     * @param \MarkupCarve\Carve\Writer\CellPrints $prints
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $reports
     */
    public function __construct(private readonly FlatTables $flat, private readonly CellPrints $prints, array $reports)
    {
        $this->entries = new LossEntry();
        $this->read = new NodeRead();
        $this->marks = new ColumnMarks();
        foreach ($reports as $entry) {
            $this->named[(string)$entry->path] = true;
            if ($entry->knownCode() === DiagnosticCode::StructureUnspellable) {
                $this->gone[(string)$entry->path] = true;
            }
        }
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Writer\FormTable> $read The tables of the source.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function missing(array $read): array
    {
        $found = [];
        foreach ($this->flat->tables as $at => $table) {
            if (isset($read[$at]) && count($table->rows) === count($read[$at]->rows)) {
                array_push($found, ...$this->missingIn($table, $read[$at], '/children/' . $at));
            }
        }

        // The located entries take in those of the cells that the flat tables changed.
        return $found === [] ? [] : array_values(array_diff_key($this->flat->located($found), $this->named));
    }

    /**
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function missingIn(FormTable $table, FormTable $read, string $path): array
    {
        $found = [];
        $layouts = (new RowLayouts($this->read))->in($table->table, $path);
        foreach ($table->rows as $index => $row) {
            $layout = $layouts[$row->path] ?? null;
            if ($layout === null || ($layout->spans === [] && $layout->columnSpans === []) || $this->isGone($row->path)) {
                continue;
            }
            array_push($found, ...$this->lostColumnMarks($row, $layout, $read->rows[$index]));
            $spans = $layout->spans;
            if ($spans === []) {
                continue;
            }
            $columns = $this->columns($row, $read->rows[$index]);
            $held = count($row->cells) > count($read->rows[$index]->cells) ? $this->spanningCells($read->rows[$index]) : [];
            foreach ($spans as $at => $marks) {
                $key = $this->spanKey($row->cells[$at], count($marks) + 1);
                if (($held[$key] ?? 0) > 0) {
                    $held[$key]--;
                } elseif (!$this->isNamed($row->path . '/children/' . $at)) {
                    $back = $read->rows[$index]->row->children[$columns[$at] ?? -1] ?? null;
                    $kept = $back instanceof TableCell ? $back->rowspan ?? 1 : 1;
                    array_push($found, ...$this->lostMarks($table, $index + $kept, array_slice($marks, $kept - 1)));
                }
            }
        }

        return $found;
    }

    /**
     * The reports of the `<` marks that the row `$read` of the source lost. The report of a whole cell counts for its span.
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function lostColumnMarks(FormRow $row, RowLayout $layout, FormRow $read): array
    {
        $found = [];
        foreach ($this->marks->lost($layout, $row->row, $read->row) as $mark) {
            $path = "$row->path/children/{$mark->place()}";
            if (!$this->isGone("$row->path/children/$mark->cell") && ($mark->mark === null || !$this->isNamed($path))) {
                $found[] = $this->entries->field($row->row->children[$mark->place()], $path, $mark->field());
            }
        }

        return $found;
    }

    /**
     * The reports of the marks at the places `$marks` of the row `$index` and the ones below it.
     *
     * @param \MarkupCarve\Carve\Writer\FormTable $table
     * @param int $index
     * @param array<int|null> $marks
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    private function lostMarks(FormTable $table, int $index, array $marks): array
    {
        $found = [];
        foreach ($marks as $step => $mark) {
            $row = $table->rows[$index + $step] ?? null;
            $cell = $mark === null ? null : $row?->row->children[$mark] ?? null;
            $path = $row?->path . '/children/' . $mark;
            if ($cell !== null && !$this->isNamed($path) && !$this->isGone($path)) {
                $found[] = $this->entries->field($cell, $path, 'span');
            }
        }

        return $found;
    }

    /**
     * Whether the cell at `$path` or its row span has a report.
     */
    private function isNamed(string $path): bool
    {
        $supplied = $this->flat->path($path);

        return isset($this->named[$supplied]) || isset($this->named[$supplied . '/span']) || isset($this->named[$supplied . '/rowspan']);
    }

    /**
     * Whether the node at `$path` or one around it is lost.
     */
    private function isGone(string $path): bool
    {
        for ($at = $this->flat->path($path); $at !== ''; $at = substr($at, 0, (int)strrpos($at, '/'))) {
            if (isset($this->gone[$at])) {
                return true;
            }
        }

        return false;
    }

    /**
     * How often the row holds each cell with a row span. Such a cell reads back wherever the joins of its row moved it.
     *
     * @return array<string, int>
     */
    private function spanningCells(FormRow $row): array
    {
        $cells = [];
        foreach ($row->cells as $at => $items) {
            $cell = $row->row->children[$at] ?? null;
            if ($cell instanceof TableCell && ($cell->rowspan ?? 1) > 1) {
                $cells[] = $this->spanKey($items, $cell->rowspan ?? 1);
            }
        }

        return array_count_values($cells);
    }

    /**
     * @param array<\MarkupCarve\Carve\Writer\CellItem> $items
     * @param int $rows
     */
    private function spanKey(array $items, int $rows): string
    {
        return $rows . ' ' . $this->prints->of($this->prints->paragraph($items));
    }

    /**
     * The place in the row `$read` of the source of each cell of `$row`, marks included, since one that joins nothing reads
     * as its text. Where cells were joined, the ones in front of and behind them are those that read back, and the first of
     * the others is the joined cell.
     *
     * @return array<int, int>
     */
    private function columns(FormRow $row, FormRow $read): array
    {
        $joined = max(0, count($row->cells) - count($read->cells));
        $first = 0;
        foreach ($joined === 0 ? [] : $read->cells as $at => $items) {
            if ($row->mark($at) !== $read->mark($at) || !$this->prints->same($row->cells[$at], $items)) {
                break;
            }
            $first++;
        }
        $columns = [];
        foreach (array_keys($row->cells) as $at) {
            if ($joined === 0 || $at <= $first) {
                $columns[$at] = $at;
            } elseif ($at - $joined > $first) {
                $columns[$at] = $at - $joined;
            }
        }

        return $columns;
    }
}
