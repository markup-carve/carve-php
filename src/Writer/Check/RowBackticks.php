<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * The backtick runs that pair across the cells of a table row, although each cell reads back alone (C2-W-088).
 *
 * @internal
 */
final readonly class RowBackticks
{
    public function __construct(private WriterState $w)
    {
    }

    /**
     * In the rows that hold one of `$texts`: the backticks in a run that a later run of its line would close, in its cell
     * or a later one, as a code span holds the pipe between them (C2-B-169). Every backtick of such a run is escaped, so
     * it closes only one.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $texts
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public function paired(array $group, array $texts): array
    {
        $failing = array_fill_keys(array_map(spl_object_id(...), $texts), true);
        $escapes = [];
        while (($node = array_pop($group)) !== null) {
            if ($node->kind === NodeType::TableRow) {
                if ($this->holds($node, $failing)) {
                    array_push($escapes, ...$this->pairedInRow($node));
                }

                continue;
            }
            foreach ($node->slotLists() as $children) {
                array_push($group, ...$children);
            }
        }

        return $escapes;
    }

    /**
     * The spelling of the text runs in the rows where a backtick in the target of a link opens a code span: the escaped
     * offsets of each run, so that it neither closes that span nor opens one that a later run closes.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     *
     * @return list<array{\MarkupCarve\Carve\Writer\Check\BacktickRun, list<int>}>
     */
    public function besideTargets(array $group): array
    {
        $spelled = [];
        while (($node = array_pop($group)) !== null) {
            if ($node->kind !== NodeType::TableRow) {
                foreach ($node->slotLists() as $children) {
                    array_push($group, ...$children);
                }

                continue;
            }
            foreach ($this->lines($node) as $cells) {
                array_push($spelled, ...$this->spelledBesideTargets($cells));
            }
        }

        return $spelled;
    }

    /**
     * @param array<int, list<\MarkupCarve\Carve\Writer\Check\BacktickRun>> $cells The runs of one written line by cell.
     *
     * @return list<array{\MarkupCarve\Carve\Writer\Check\BacktickRun, list<int>}>
     */
    private function spelledBesideTargets(array $cells): array
    {
        $behind = [];
        $closing = [];
        foreach (array_reverse($cells, true) as $at => $runs) {
            $closing[$at] = $behind;
            foreach ($runs as $run) {
                // No spelling of a single backtick keeps it from closing.
                $behind += array_fill_keys($run->text === null ? $run->closes : array_intersect([count($run->offsets)], [1]), true);
            }
        }
        $open = [];
        $opened = [];
        $ends = [];
        foreach ($cells as $at => $runs) {
            $end = -1;
            $before = $open;
            foreach ($runs as $index => $run) {
                $opened[$at][$index] = [$before, $open];
                if (!$run->target || $index <= $end) {
                    continue;
                }
                [$size] = $run->opens;
                $found = isset($closing[$at][$size]) ? $this->endInCell($runs, $index, $size) : null;
                if ($found === null) {
                    $open[$size] = true;

                    continue;
                }
                $end = $found;
                $ends[$at][$end] = true;
            }
        }

        return $open === [] && $ends === [] ? [] : $this->spelledFrom($cells, $opened, $ends);
    }

    /**
     * The run that closes a target's code span in its own cell, where a later cell would close it: one no spelling
     * changes, else the last one, so that the runs between can be escaped.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\BacktickRun> $runs
     * @param int $from
     * @param int $size
     */
    private function endInCell(array $runs, int $from, int $size): ?int
    {
        $last = null;
        for ($at = $from + 1, $count = count($runs); $at < $count; $at++) {
            if ($runs[$at]->text === null) {
                if (in_array($size, $runs[$at]->closes, true)) {
                    // The second delimiter of a code span would open one again.
                    return $runs[$at]->target ? $at : null;
                }
            } elseif (count($runs[$at]->offsets) === $size) {
                $last = $at;
            }
        }

        return $last;
    }

    /**
     * @param array<int, list<\MarkupCarve\Carve\Writer\Check\BacktickRun>> $cells
     * @param array<int, array<int, array{array<int, true>, array<int, true>}>> $opened For each run the lengths that close
     *   the code span of a target there: of one in an earlier cell, and of any.
     * @param array<int, array<int, true>> $ends The runs that have to close one.
     *
     * @return list<array{\MarkupCarve\Carve\Writer\Check\BacktickRun, list<int>}>
     */
    private function spelledFrom(array $cells, array $opened, array $ends): array
    {
        $closers = [];
        $spelled = [];
        $escapes = [];
        foreach (array_reverse($cells, true) as $at => $runs) {
            $inCell = [];
            foreach (array_reverse($runs, true) as $index => $run) {
                if ($run->text !== null) {
                    // A single backtick closes in either spelling, so only what it opens counts.
                    [$before, $all] = count($run->offsets) === 1 ? [[], []] : $opened[$at][$index];
                    $id = spl_object_id($run->text);
                    $escapes[$id] ??= array_fill_keys($this->w->escapesOf($run->text), true);
                    $held = array_values(array_filter($run->offsets, static fn (int $offset): bool => isset($escapes[$id][$offset])));
                    // A run that ends a target's code span in its own cell opens one for that cell only.
                    $ending = $held === [] ? [[], [$run->offsets[0]]] : [[$run->offsets[0]], []];
                    $isEnd = isset($ends[$at][$index]);
                    $found = $isEnd ? null : $this->apart($run, [$held, $run->offsets, ...$ending], $all, $closers);
                    if ($found === null) {
                        $found = $this->apart($run, $ending, $before, $inCell);
                        $found = $found !== null && ($isEnd || $this->closes($found[0], $all)) ? $found : [$run, $run->offsets];
                    }
                    [$run] = $found;
                    $spelled[] = $found;
                }
                $inCell += array_fill_keys($run->closes, true);
                $closers += $inCell;
            }
        }

        return $spelled;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\BacktickRun $run
     * @param list<list<int>> $spellings The escaped offsets of each spelling to try.
     * @param array<int, true> $opened The lengths that close a target's code span here.
     * @param array<int, true> $closers The lengths of the runs behind.
     *
     * @return array{\MarkupCarve\Carve\Writer\Check\BacktickRun, list<int>}|null
     */
    private function apart(BacktickRun $run, array $spellings, array $opened, array $closers): ?array
    {
        $text = $run->text;
        if ($text === null) {
            return null;
        }
        foreach ($spellings as $escaped) {
            $trial = BacktickRun::ofText($text, $run->offsets[0], count($run->offsets), array_fill_keys($escaped, true));
            if (
                !$this->closes($trial, $opened)
                && array_intersect_key(array_flip($trial->opens), $closers) === []
            ) {
                return [$trial, $escaped];
            }
        }

        return null;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\BacktickRun $run
     * @param array<int, true> $opened
     */
    private function closes(BacktickRun $run, array $opened): bool
    {
        return array_intersect_key(array_flip($run->closes), $opened) !== [];
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $row
     * @param array<int, true> $texts
     */
    private function holds(Node $row, array $texts): bool
    {
        $pending = [$row];
        while (($node = array_pop($pending)) !== null) {
            if (isset($texts[spl_object_id($node)])) {
                return true;
            }
            foreach ($node->slotLists() as $children) {
                array_push($pending, ...$children);
            }
        }

        return false;
    }

    /**
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    private function pairedInRow(Node $row): array
    {
        $escapes = [];
        foreach ($this->lines($row) as $cells) {
            $closers = [];
            foreach (array_reverse(array_merge(...$cells)) as $run) {
                if ($run->target) {
                    continue;
                }
                if ($run->text === null || array_intersect_key(array_flip($run->opens), $closers) === []) {
                    $closers += array_fill_keys($run->closes, true);

                    continue;
                }
                $closers[1] = true;
                foreach ($run->offsets as $at) {
                    $escapes[] = new Escape($run->text, $at);
                }
            }
        }

        return $escapes;
    }

    /**
     * The runs of a row by the line they are written on and their cell; without a record that fits, a cell breaks only behind a hard break
     * (C2-L-035).
     *
     * @return array<int, array<int, list<\MarkupCarve\Carve\Writer\Check\BacktickRun>>>
     */
    private function lines(Node $row): array
    {
        $lines = [];
        foreach ($row->children() as $column => $cell) {
            $wraps = $this->w->groupWriter instanceof TreeGroupWriter
                ? $this->w->groupWriter->cellWraps($row, $cell, $this->w->groupFirst) : new CellWraps();
            $fragments = (new CellRuns($this->w, $wraps))->of($cell);
            $recorded = count($wraps->lines) === count($fragments) - 1 ? [0, ...$wraps->lines] : null;
            $line = 0;
            foreach ($fragments as $at => $fragment) {
                $line = $recorded[$at] ?? $line + (int)$fragment->broken;
                $lines[$line][$column] = [...$lines[$line][$column] ?? [], ...$fragment->runs];
            }
        }

        return $lines;
    }
}
