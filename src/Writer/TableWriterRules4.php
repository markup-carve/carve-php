<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\TypedDelimitedRecords;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Layout\SourceFormat;

/**
 * @internal
 */
trait TableWriterRules4
{
    use BareFenceRuns;

    /**
     * C2-W-067, C2-W-117: the first node in the cell whose line feed has no spelling loses it: a text its value, a break
     * itself.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $blocks
     * @param string $path
     *
     * @return void
     */
    private function loseLineFeed(array $blocks, string $path): void
    {
        $stack = [];
        for ($at = count($blocks) - 1; $at >= 0; $at--) {
            $stack[] = [$blocks[$at] ?? null, $path . '/children/' . $at];
        }
        while ($stack !== []) {
            [$node, $at] = array_pop($stack);
            if (!$node instanceof Node) {
                continue;
            }
            $type = $this->w->read->kind($node);
            if ($type === NodeType::Text && str_contains($this->w->read->value($node), "\n")) {
                $this->w->lose($at, 'text', 'value');

                return;
            }
            if ($type === NodeType::SoftBreak || $type === NodeType::HardBreak) {
                $this->w->lose($at, $type->value, null);

                return;
            }
            $children = $this->w->read->childList($node);
            for ($k = count($children) - 1; $k >= 0; $k--) {
                $stack[] = [$children[$k] ?? null, $at . '/children/' . $k];
            }
        }
        $this->w->lose($path, 'table_cell', 'children');
    }

    /**
     * C2-L-020: the wraps of a cell, as split points of its text nodes; returns the continuation line and the covered
     * column of each.
     *
     * C2-L-006: a wrap on a later row of a spanning cell, past the row's continuation rows, in a column the cell does
     * not cover or not behind the wrap before it contradicts the record, and the cell then keeps no wrap (C2-L-035).
     *
     * @param string $path
     * @param int $below
     * @param \MarkupCarve\Carve\Ast\Node $cell
     * @param int $covers
     *
     * @return array<array{0: int, 1: int}>
     */
    private function registerWraps(string $path, int $below, Node $cell, int $covers): array
    {
        $wraps = $this->w->entry($path)?->wraps;
        if ($wraps === null) {
            return [];
        }
        $lines = [];
        $points = [];
        $starts = [];
        foreach ($wraps as $wrap) {
            $line = $wrap->line;
            $col = $wrap->col ?? 0;
            if (
                ($wrap->row ?? 0) !== 0 || $col < 0 || $col >= $covers || $line < 1 || $line > $below
                || [$line, $col] <= (end($lines) ?: [0, 0])
            ) {
                return [];
            }
            $target = $this->nodeAt($cell, $path, $wrap->path);
            if ($target !== null && !$target instanceof ReadonlyText) {
                // C2-L-021: a wrap at the start of a node other than text, which stands first in the cell's content or
                // behind text that ends in the joining space.
                if ($wrap->offset !== 0 || isset($starts[$wrap->path]) || !$this->startsFragment($cell, $path, $wrap->path)) {
                    return [];
                }
                $starts[$wrap->path] = true;
            } else {
                $points[] = [$wrap->path, $wrap->offset];
            }
            $lines[] = [$line, $col];
        }
        foreach ($points as [$at, $offset]) {
            $this->w->wrapPoints[$at][] = $offset;
        }
        $this->w->wrapStarts += $starts;

        return $lines;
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

        return $before instanceof ReadonlyText && str_ends_with($this->w->read->value($before), ' ');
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
        $widths = [];
        foreach ($lines as $line) {
            foreach ($line instanceof TableLine ? $line->segments : [] as $at => $segment) {
                $widths[$at] = max($widths[$at] ?? 0, Width::of($segment));
            }
        }

        foreach ($lines as $l => $line) {
            if ($line instanceof TableLine) {
                $lines[$l] = $line->padded($widths);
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
                    $protected ??= $this->protectedRowEnds($path, $separator);
                    $quote = isset($protected[$r]) && str_ends_with($protected[$r], '"' . $value . '"');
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
    private function protectedRowEnds(string $path, string $separator): array
    {
        $entry = $this->w->entry($path);
        $source = $this->w->authoredBytes();
        if ($source === null || $entry?->startOffset === null || $entry->endOffset === null) {
            return [];
        }
        $table = substr($source, $entry->startOffset, $entry->endOffset - $entry->startOffset);
        if (!str_contains($table, "\r\"") || !preg_match('/^([ \t>]*+)`{3,}[^\n]*\n/m', $table, $open, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        $body = str_replace("\r\n", "\n", substr($table, $open[0][1] + strlen($open[0][0])));
        // A quote at the start of a field must be seen at the start of the field even inside a container.
        $prefix = $open[1][0];
        $lines = explode("\n", $body);
        if ($prefix !== '') {
            foreach ($lines as $index => $line) {
                $lines[$index] = $this->recordLine($line, $prefix);
            }
            $body = implode("\n", $lines);
        }
        $line = 0;
        $ends = [];
        foreach ((new TypedDelimitedRecords($body, $separator))->rows() as $row => $fields) {
            foreach ($fields as $field) {
                $line += substr_count($field, "\n");
            }
            if (isset($lines[$line]) && str_ends_with($lines[$line], "\r\"")) {
                $ends[$row] = $lines[$line];
            }
            $line++;
        }

        return $ends;
    }

    // C2-B-029. Strip up to the opener's indentation, without splitting a tab stop.
    private function recordLine(string $line, string $prefix): string
    {
        $at = 0;
        $column = 0;
        $target = 0;
        for ($i = 0, $n = strlen($prefix); $i < $n; $i++) {
            $target += $prefix[$i] === "\t" ? Tables::TAB_STOP - $target % Tables::TAB_STOP : 1;
            if ($prefix[$i] === '>') {
                $at += strspn($line, " \t", $at);
                if (($line[$at] ?? '') !== '>') {
                    return $line;
                }
                $at++;
                $column = $target;
            }
        }
        while ($column < $target && isset($line[$at])) {
            $next = match ($line[$at]) {
                ' ' => $column + 1,
                "\t" => $column + Tables::TAB_STOP - $column % Tables::TAB_STOP,
                default => $target + 1,
            };
            if ($next > $target) {
                break;
            }
            $column = $next;
            $at++;
        }

        return substr($line, $at);
    }
}
