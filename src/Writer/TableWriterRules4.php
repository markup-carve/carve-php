<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;

/**
 * @internal
 */
trait TableWriterRules4
{
    /**
     * C2-W-067, C2-W-117: the first node in the cell whose line feed has no spelling loses it: a text its value, a break
     * itself.
     *
     * @param array<mixed> $blocks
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
            if (!is_array($node)) {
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
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $cell
     * @param int $covers
     *
     * @return array<array{0: int, 1: int}>
     */
    private function registerWraps(string $path, int $below, Node|array $cell, int $covers): array
    {
        $wraps = $this->w->fact($path, 'wraps');
        if (!is_array($wraps)) {
            return [];
        }
        $lines = [];
        $points = [];
        $starts = [];
        foreach ($wraps as $wrap) {
            if (
                !is_array($wrap) || !is_int($wrap['line'] ?? null) || !is_string($wrap['path'] ?? null)
                || !is_int($wrap['offset'] ?? null)
            ) {
                return [];
            }
            $line = $wrap['line'];
            $col = $wrap['col'] ?? 0;
            if (
                ($wrap['row'] ?? 0) !== 0 || !is_int($col) || $col < 0 || $col >= $covers || $line < 1 || $line > $below
                || [$line, $col] <= (end($lines) ?: [0, 0])
            ) {
                return [];
            }
            $target = $this->nodeAt($cell, $path, $wrap['path']);
            if ($target !== null && !$this->w->read->is($target, NodeType::Text)) {
                // C2-L-021: a wrap at the start of a node other than text, which stands first in the cell's content or
                // behind text that ends in the joining space.
                if ($wrap['offset'] !== 0 || isset($starts[$wrap['path']]) || !$this->startsFragment($cell, $path, $wrap['path'])) {
                    return [];
                }
                $starts[$wrap['path']] = true;
            } else {
                $points[] = [$wrap['path'], $wrap['offset']];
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
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $cell
     * @param string $path The path of the cell.
     * @param string $at
     *
     * @return \MarkupCarve\Carve\Ast\Node|array<mixed>|null
     */
    private function nodeAt(Node|array $cell, string $path, string $at): Node|array|null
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
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $cell
     * @param string $path
     * @param string $at
     *
     * @return bool
     */
    private function startsFragment(Node|array $cell, string $path, string $at): bool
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

        return $this->w->read->is($before, NodeType::Text) && str_ends_with($this->w->read->value($before), ' ');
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
     * @param array<mixed> $node
     * @param string $path
     * @param string $prefix
     * @param string $format
     * @param bool $prewritten
     *
     * @return void
     */
    private function delimited(array $node, string $path, string $prefix, string $format, bool $prewritten): void
    {
        if (array_sum($this->shape->rowCounts($this->shape->groups($node))) === 0) {
            $this->loseEmptyGroups($node, $path);
        }
        if (!$prewritten) {
            $this->w->emit($prefix, $this->attributeLine($node, $path, true));
        }
        $separator = $format === 'tsv' ? "\t" : ',';
        $body = [];
        $all = array_merge(...array_column($this->shape->groups($node), 1));
        $last = count($all) - 1;
        foreach ($all as $r => $row) {
            $cells = $this->w->read->childList($row);
            $out = [];
            foreach ($cells as $cell) {
                $value = is_array($cell) ? ($this->shape->plainCell($cell) ?? '') : '';
                $quote = strpbrk($value, $separator . "\"\n\r") !== false || ($value === '' && count($cells) === 1 && $r === $last);
                $out[] = $quote ? '"' . str_replace('"', '""', $value) . '"' : $value;
            }
            $body[] = implode($separator, $out);
        }
        $lines = explode("\n", implode("\n", $body));
        $run = 3;
        foreach ($lines as $line) {
            $trimmed = ltrim($line, " \t");
            $n = strspn($trimmed, '`');
            if ($n >= $run && trim(substr($trimmed, $n)) === '') {
                $run = $n + 1;
            }
        }
        $fence = str_repeat('`', $run);
        $this->w->emit($prefix, $fence . $format);
        if ($body !== []) {
            foreach ($lines as $line) {
                $this->w->lines[] = $prefix . $line;
            }
        }
        $this->w->emit($prefix, $fence);
    }
}
