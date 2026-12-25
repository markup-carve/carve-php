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
            foreach ($this->lines($node) as $runs) {
                array_push($spelled, ...$this->spelledBesideTargets($runs));
            }
        }

        return $spelled;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\BacktickRun> $runs The runs of one written line.
     *
     * @return list<array{\MarkupCarve\Carve\Writer\Check\BacktickRun, list<int>}>
     */
    private function spelledBesideTargets(array $runs): array
    {
        $open = [];
        $opened = [];
        foreach ($runs as $at => $run) {
            $opened[$at] = $open;
            if ($run->target) {
                $open += array_fill_keys($run->opens, true);
            }
        }
        if ($open === []) {
            return [];
        }
        $closers = [];
        $spelled = [];
        foreach (array_reverse($runs, true) as $at => $run) {
            if ($run->text !== null) {
                [$run, $escaped] = $this->apart($run, $opened[$at], $closers);
                $spelled[] = [$run, $escaped];
            }
            $closers += array_fill_keys($run->closes, true);
        }

        return $spelled;
    }

    /**
     * @param \MarkupCarve\Carve\Writer\Check\BacktickRun $run
     * @param array<int, true> $opened The lengths that close a target's code span here.
     * @param array<int, true> $closers The lengths of the runs behind.
     *
     * @return array{\MarkupCarve\Carve\Writer\Check\BacktickRun, list<int>}
     */
    private function apart(BacktickRun $run, array $opened, array $closers): array
    {
        $text = $run->text;
        if ($text === null) {
            return [$run, []];
        }
        foreach ([$run->offsets, [$run->offsets[0]], []] as $escaped) {
            $trial = BacktickRun::ofText($text, $run->offsets[0], count($run->offsets), array_fill_keys($escaped, true));
            if (
                array_intersect_key(array_flip($trial->closes), $opened) === []
                && array_intersect_key(array_flip($trial->opens), $closers) === []
            ) {
                return [$trial, $escaped];
            }
        }

        return [$run, $run->offsets];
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
        foreach ($this->lines($row) as $runs) {
            $closers = [];
            foreach (array_reverse($runs) as $run) {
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
     * The runs of a row by the line they are written on; without a record that fits, a cell breaks only behind a hard break
     * (C2-L-035).
     *
     * @return array<int, list<\MarkupCarve\Carve\Writer\Check\BacktickRun>>
     */
    private function lines(Node $row): array
    {
        $lines = [];
        foreach ($row->children() as $cell) {
            $wraps = $this->w->groupWriter instanceof TreeGroupWriter
                ? $this->w->groupWriter->cellWraps($row, $cell, $this->w->groupFirst) : new CellWraps();
            $fragments = (new CellRuns($this->w, $wraps))->of($cell);
            $recorded = count($wraps->lines) === count($fragments) - 1 ? [0, ...$wraps->lines] : null;
            $line = 0;
            foreach ($fragments as $at => $fragment) {
                $line = $recorded[$at] ?? $line + (int)$fragment->broken;
                $lines[$line] = [...$lines[$line] ?? [], ...$fragment->runs];
            }
        }

        return $lines;
    }
}
