<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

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
            $type = ($node['type'] ?? null) instanceof NodeType ? $node['type'] : null;
            if ($type === NodeType::Text && str_contains(Inline::str($node, 'value'), "\n")) {
                $this->w->lose($at, 'text', 'value');

                return;
            }
            if ($type === NodeType::SoftBreak || $type === NodeType::HardBreak) {
                $this->w->lose($at, $type->value, null);

                return;
            }
            $children = is_array($node['children'] ?? null) ? $node['children'] : [];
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
     * @param array<mixed> $cell
     * @param int $covers
     *
     * @return array<array{0: int, 1: int}>
     */
    private function registerWraps(string $path, int $below, array $cell, int $covers): array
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
            $target = self::nodeAt($cell, $path, $wrap['path']);
            if ($target !== null && ($target['type'] ?? null) !== NodeType::Text) {
                // C2-L-021: a wrap at the start of a node other than text, which stands first in the cell's content or
                // behind text that ends in the joining space.
                if ($wrap['offset'] !== 0 || isset($starts[$wrap['path']]) || !self::startsFragment($cell, $path, $wrap['path'])) {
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
     * The node of `$cell` at the absolute `$at`, or null where it names none.
     *
     * @param array<mixed> $cell
     * @param string $path The path of the cell.
     * @param string $at
     *
     * @return array<mixed>|null
     */
    private static function nodeAt(array $cell, string $path, string $at): ?array
    {
        if (!str_starts_with($at, $path . '/')) {
            return null;
        }
        $node = $cell;
        foreach (explode('/', substr($at, strlen($path) + 1)) as $step) {
            $node = $node[$step] ?? null;
            if (!is_array($node)) {
                return null;
            }
        }

        return $node;
    }

    /**
     * @param array<mixed> $cell
     * @param string $path
     * @param string $at
     *
     * @return bool
     */
    private static function startsFragment(array $cell, string $path, string $at): bool
    {
        $lead = $path . '/children/0/children/';
        if (!str_starts_with($at, $lead) || !ctype_digit(substr($at, strlen($lead)))) {
            return false;
        }
        $index = (int)substr($at, strlen($lead));
        if ($index === 0) {
            return true;
        }
        $block = is_array($cell['children'] ?? null) ? $cell['children'][0] ?? null : null;
        $before = is_array($block) && is_array($block['children'] ?? null) ? $block['children'][$index - 1] ?? null : null;

        return is_array($before) && ($before['type'] ?? null) === NodeType::Text && str_ends_with(Inline::str($before, 'value'), ' ');
    }

    /**
     * @param array{lead: string, segments: array<string>, tail: string} $line
     *
     * @return string
     */
    private static function joined(array $line): string
    {
        return $line['lead'] . implode('|', $line['segments']) . '|' . $line['tail'];
    }

    /**
     * C2-W-118: with `alignTables` each segment is padded to the width of its column.
     *
     * @param array<array{lead: string, segments: array<string>, tail: string}|string> $lines
     *
     * @return array<array{lead: string, segments: array<string>, tail: string}|string>
     */
    private static function aligned(array $lines): array
    {
        $widths = [];
        foreach ($lines as $line) {
            if (!is_array($line)) {
                continue;
            }
            foreach ($line['segments'] as $at => $segment) {
                $widths[$at] = max($widths[$at] ?? 0, Width::of($segment));
            }
        }
        foreach ($lines as $l => $line) {
            if (!is_array($line)) {
                continue;
            }
            $segments = [];
            foreach ($line['segments'] as $at => $segment) {
                $segments[] = $segment . str_repeat(' ', $widths[$at] - Width::of($segment));
            }
            $line['segments'] = $segments;
            $lines[$l] = $line;
        }

        return $lines;
    }

    /**
     * C2-W-005: a cell text with a line break or with whitespace at an end needs the delimited form.
     *
     * @param array<mixed> $node
     *
     * @return bool
     */
    private static function pipeCannotSpell(array $node): bool
    {
        foreach (self::groups($node) as [, $rows]) {
            foreach ($rows as $row) {
                foreach (is_array($row['children'] ?? null) ? $row['children'] : [] as $cell) {
                    $text = is_array($cell) ? self::plainCell($cell) : null;
                    if ($text !== null && $text !== '' && (str_contains($text, "\n") || trim($text, " \t") !== $text)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * C2-W-066: a delimited table needs cells of plain text, its head as its first rows and no spans.
     *
     * @param array<mixed> $node
     *
     * @return bool
     */
    private static function allowsDelimited(array $node): bool
    {
        foreach (is_array($node['children'] ?? null) ? $node['children'] : [] as $group) {
            if (is_array($group) && isset($group['attrs'])) {
                return false;
            }
        }
        foreach (self::groups($node) as [$type, $rows]) {
            // C2-B-230: `body-header-rows` spells the leading header rows of a body.
            $bodyHeaders = $type === 'table_body' ? self::leadingHeaderRows($rows) : 0;
            foreach ($rows as $r => $row) {
                if (isset($row['attrs'])) {
                    return false;
                }
                $wanted = $type === 'table_head' || $r < $bodyHeaders;
                foreach (is_array($row['children'] ?? null) ? $row['children'] : [] as $cell) {
                    $header = is_array($cell) && ($cell['header'] ?? false) === true;
                    if (!is_array($cell) || self::plainCell($cell) === null || $header !== $wanted) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * @param array<mixed> $cell
     *
     * @return string|null
     */
    private static function plainCell(array $cell): ?string
    {
        if (isset($cell['span']) || isset($cell['attrs']) || isset($cell['align']) || isset($cell['valign'])) {
            return null;
        }
        $blocks = is_array($cell['children'] ?? null) ? $cell['children'] : [];
        if ($blocks === []) {
            return '';
        }
        if (count($blocks) !== 1 || !is_array($blocks[0]) || ($blocks[0]['type'] ?? null) !== NodeType::CellParagraph) {
            return null;
        }
        $inlines = is_array($blocks[0]['children'] ?? null) ? $blocks[0]['children'] : [];
        if ($inlines === []) {
            return '';
        }
        if (
            count($inlines) !== 1 || !is_array($inlines[0]) || ($inlines[0]['type'] ?? null) !== NodeType::Text
            || isset($inlines[0]['attrs'])
        ) {
            return null;
        }

        return Inline::str($inlines[0], 'value');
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
        if (array_sum(self::rowCounts(self::groups($node))) === 0) {
            $this->loseEmptyGroups($node, $path);
        }
        if (!$prewritten) {
            $this->w->emit($prefix, $this->attributeLine($node, $path, true));
        }
        $separator = $format === 'tsv' ? "\t" : ',';
        $body = [];
        $all = array_merge(...array_column(self::groups($node), 1));
        $last = count($all) - 1;
        foreach ($all as $r => $row) {
            $cells = is_array($row['children'] ?? null) ? $row['children'] : [];
            $out = [];
            foreach ($cells as $cell) {
                $value = is_array($cell) ? (self::plainCell($cell) ?? '') : '';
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
