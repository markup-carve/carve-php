<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\HardBreak;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Layout\LayoutWrap;
use MarkupCarve\Carve\Layout\SourceFormat;

/**
 * @internal
 */
trait TableWriterRules4
{
    use BareFenceRuns;

    /**
     * C2-L-020: the wraps of a cell, as split points of its text nodes; returns the continuation line, the covered
     * column and the row below the cell's own of each.
     *
     * C2-L-006: a wrap past the continuation rows of its row, in a place the cell does not cover or not behind the wrap before
     * it contradicts the record, and the cell then keeps no wrap (C2-L-035).
     *
     * @param string $path
     * @param int $below
     * @param \MarkupCarve\Carve\Ast\Node $cell
     * @param int $covers
     * @param int $column
     *
     * @return array<array{0: int, 1: int, 2: int}>
     */
    private function registerWraps(string $path, int $below, Node $cell, int $covers, int $column): array
    {
        $wraps = $this->w->entry($path)?->wraps;
        if ($wraps === null) {
            return [];
        }
        $lines = [];
        $points = [];
        $starts = [];
        $blanks = [];
        $split = [];
        $last = [0, 0, 0];
        foreach ($wraps as $wrap) {
            $line = $wrap->line;
            $row = $wrap->row ?? 0;
            $col = $wrap->col ?? 0;
            if (
                $col < 0 || $col >= $covers || $line < 1 || [$line, $row, $col] <= $last
                || !str_starts_with($wrap->path, $path . '/')
                || !($row === 0 ? $line <= $below : $this->covered?->holds($row, $line, $column, $covers))
            ) {
                return [];
            }
            $last = [$line, $row, $col];
            $target = $this->nodeAt($cell, $path, $wrap->path);
            if ($target !== null && !$target instanceof ReadonlyText) {
                // C2-L-021: a wrap at the start of a node other than text, which stands first in the cell's content,
                // behind text that ends in the joining space or behind a hard break.
                if ($wrap->offset !== 0 || isset($starts[$wrap->path]) || !$this->startsFragment($cell, $path, $wrap->path)) {
                    return [];
                }
                $starts[$wrap->path] = true;
            } else {
                $offset = $wrap->offset;
                if ($target !== null) {
                    $value = $this->w->read->value($target);
                    $blanks[$wrap->path] ??= strspn($value, " \t");
                    $offset = $this->splitOffset($cell, $path, $value, $wrap, $blanks[$wrap->path], isset($split[$wrap->path]));
                    if ($offset === null) {
                        continue;
                    }
                }
                $split[$wrap->path] = true;
                $points[] = [$wrap->path, $offset];
            }
            $lines[] = [$line, $col, $row];
        }
        foreach ($points as [$at, $offset]) {
            $this->w->wrapPoints[$at][] = $offset;
        }
        $this->w->wrapStarts += $starts;

        return $lines;
    }

    /**
     * The offset at which the text `$value` is split for the wrap, or null where it stays whole. Without its joining space
     * a text that is not `$split` yet still has to leave the line of a comment before it, and then starts the row.
     */
    private function splitOffset(Node $cell, string $path, string $value, LayoutWrap $wrap, int $blank, bool $split): ?int
    {
        if ($this->joinsText($cell, $path, $value, $wrap, $blank)) {
            return $wrap->offset;
        }

        return $value !== '' && !$split && $this->endsLine($cell, $path, $wrap->path) ? 0 : null;
    }

    /**
     * Whether the recorded break still has its joining space, without which the split would drop a byte of an edited text.
     * The fragment also has to read back with the text before it: no other blank at the break, and a text starts a
     * fragment only where its place does (C2-L-021). Behind a line comment or a hard break the line has to end, whatever
     * follows. `$blank` is the length of the spaces and tabs that start the value.
     */
    private function joinsText(Node $cell, string $path, string $value, LayoutWrap $wrap, int $blank): bool
    {
        $offset = $wrap->offset;
        if ($offset > 0 && ($value[$offset - 1] ?? '') !== ' ') {
            return false;
        }
        if ($offset <= $blank && $this->endsLine($cell, $path, $wrap->path)) {
            return true;
        }
        if (strspn($value, " \t", $offset, 1) > 0 || ($offset > 1 && strspn($value, " \t", $offset - 2, 1) > 0)) {
            return false;
        }

        return $offset > 0 || $this->startsFragment($cell, $path, $wrap->path);
    }

    private function endsLine(Node $cell, string $path, string $at): bool
    {
        $cut = (int)strrpos($at, '/') + 1;
        $before = $this->nodeAt($cell, $path, substr($at, 0, $cut) . ((int)substr($at, $cut) - 1));

        return $before instanceof HardBreak || ($before instanceof Comment && $this->w->read->form($before) !== 'braced');
    }

    /**
     * The node of `$cell` at the absolute `$at`, a chain of `children` steps, or null where it names none.
     *
     * @param \MarkupCarve\Carve\Ast\Node $cell
     * @param string $path The path of the cell.
     * @param string $at
     *
     * @return \MarkupCarve\Carve\Ast\Node|null
     */
    private function nodeAt(Node $cell, string $path, string $at): ?Node
    {
        if (!str_starts_with($at, $path . '/')) {
            return null;
        }
        $steps = explode('/', substr($at, strlen($path) + 1));
        $node = $cell;
        $count = count($steps);
        for ($k = 0; $k < $count; $k += 2) {
            $index = $steps[$k + 1] ?? '';
            $node = $steps[$k] === 'children' && ctype_digit($index) ? $this->w->read->childList($node)[(int)$index] ?? null : null;
            if ($node === null) {
                return null;
            }
        }

        return $node;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $cell
     * @param string $path
     * @param string $at
     *
     * @return bool
     */
    private function startsFragment(Node $cell, string $path, string $at): bool
    {
        $lead = $path . '/children/0/children/';
        if (!str_starts_with($at, $lead) || !ctype_digit(substr($at, strlen($lead)))) {
            return false;
        }
        $index = (int)substr($at, strlen($lead));
        if ($index === 0) {
            return true;
        }
        $before = $this->w->read->childList($this->w->read->childList($cell)[0] ?? null)[$index - 1] ?? null;

        return $before instanceof HardBreak
            || ($before instanceof ReadonlyText && str_ends_with($this->w->read->value($before), ' '));
    }

    /**
     * C2-W-118: with `alignTables` each segment is padded to the width of its column.
     *
     * @param array<\MarkupCarve\Carve\Writer\TableLine|string> $lines
     *
     * @return array<\MarkupCarve\Carve\Writer\TableLine|string>
     */
    private static function aligned(array $lines): array
    {
        $clusters = new TextClusters();
        $widths = [];
        foreach ($lines as $line) {
            foreach ($line instanceof TableLine ? $line->segments : [] as $at => $segment) {
                $widths[$at] = max($widths[$at] ?? 0, Width::of($segment, $clusters));
            }
        }

        foreach ($lines as $l => $line) {
            if ($line instanceof TableLine) {
                $lines[$l] = $line->padded($widths, $clusters);
            }
        }

        return $lines;
    }

    /**
     * C2-W-066: a delimited table; a cell with the separator, a quote or a line break is quoted.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $prefix
     * @param \MarkupCarve\Carve\Layout\SourceFormat $format
     * @param bool $prewritten
     *
     * @return void
     */
    private function delimited(Node $node, string $path, string $prefix, SourceFormat $format, bool $prewritten): void
    {
        if (array_sum($this->shape->rowCounts($this->shape->groups($node))) === 0) {
            $this->loseEmptyGroups($node, $path);
            if ($this->w->read->columns($node) !== [] && $this->shape->holdsComment($node)) {
                // The comparison stops at the comment.
                $this->w->lose($path, 'table', 'columns');
            }
        }
        if (!$prewritten) {
            $this->w->emit($prefix, $this->attributeLine($node, $path, true));
        }
        $separator = $format === SourceFormat::Tsv ? "\t" : ',';
        $body = [];
        $all = array_merge(...array_column($this->shape->groups($node), 1));
        $last = count($all) - 1;
        $protected = null;
        foreach ($all as $r => $row) {
            $cells = $this->w->read->childList($row);
            $out = [];
            foreach ($cells as $index => $cell) {
                $value = $this->shape->plainCell($cell) ?? '';
                $quote = strpbrk($value, $separator . "\"\n") !== false || ($value === '' && count($cells) === 1 && $r === $last);
                if (!$quote && $index === count($cells) - 1 && str_ends_with($value, "\r")) {
                    $protected ??= $this->protectedRowEnds($path);
                    $quote = ($protected[$r] ?? null) === $value;
                }
                $out[] = $quote ? '"' . str_replace('"', '""', $value) . '"' : $value;
            }
            $body[] = implode($separator, $out);
        }
        $lines = explode("\n", implode("\n", $body));
        $fence = str_repeat(Shape::TICK, max(Shape::CODE_MIN, $this->longestBareRun($lines, Shape::TICK) + 1));
        $this->w->emit($prefix, $fence . $format->value);
        if ($body !== []) {
            foreach ($lines as $line) {
                $this->w->emit($prefix, $line);
            }
        }
        $this->w->emit($prefix, $fence);
    }

    /**
     * C2-W-088: keep a quoted final field when removing its quotes would turn its CR into a line ending.
     * Match logical records so multiline fields and edits in other columns cannot move the protection.
     *
     * @return array<int, string>
     */
    private function protectedRowEnds(string $path): array
    {
        $entry = $this->w->entry($path);
        $source = $this->w->authoredBytes();
        if ($source === null || $entry?->startOffset === null || $entry->endOffset === null) {
            return [];
        }
        $rows = $this->w->text->authoredRows;
        if ($rows === null || $rows->source !== $source) {
            $rows = new AuthoredDelimitedRows($source, $this->w->compare, $this->w->read);
            $this->w->text->authoredRows = $rows;
        }

        return $rows->endings($entry->startOffset);
    }
}
