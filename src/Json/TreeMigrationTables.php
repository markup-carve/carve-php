<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use function array_key_exists;
use function array_slice;
use function count;
use function in_array;
use function is_array;
use function is_int;
use function is_string;

/**
 * A cohesive part of the tree migration.
 *
 * @phpstan-import-type Json from \MarkupCarve\Carve\Merge\JsonValue
 *
 * @phpstan-type MigratedCell array<string, mixed>
 *
 * @internal
 */
trait TreeMigrationTables
{
    /**
     * @param array<string, mixed> $node
     */
    private function lineBlock(array &$node): void
    {
        unset($node['lines']);
        $children = $this->nodeList($node['children'] ?? null);
        if (
            $children !== [] && array_reduce(
                $children,
                static fn (bool $all, array $child): bool => $all && ($child['type'] ?? null) === 'line',
                true,
            )
        ) {
            return;
        }
        $lines = [];
        foreach ($children as $index => $block) {
            if (($block['type'] ?? null) === 'comment') {
                $lines[] = $this->line([$block]);

                continue;
            }
            if (($block['type'] ?? null) !== 'paragraph') {
                $this->lose($this->at . '/children/' . $index, 'a line block holds only lines');

                continue;
            }
            if ($lines !== []) {
                $lines[] = ['type' => 'line', 'children' => []];
            }
            $content = [];
            $inline = $this->nodeList($block['children'] ?? null);
            foreach ($inline as $at => $child) {
                if (in_array($child['type'] ?? null, ['hard_break', 'soft_break'], true) && $at < count($inline) - 1) {
                    $lines[] = $this->line($content);
                    $content = [];
                } else {
                    $content[] = $child;
                }
            }
            $lines[] = $this->line($content);
        }
        $node['children'] = $lines;
    }

    /**
     * @param array<int, array<string, mixed>> $children
     *
     * @return array<string, mixed>
     */
    private function line(array $children): array
    {
        $line = ['type' => 'line', 'children' => $this->lineContents($children)];
        $first = self::object($children[0]['pos'] ?? null);
        $last = self::object($children[count($children) - 1]['pos'] ?? null);
        if ($first !== null && $last !== null) {
            $line['pos'] = [...$first, 'endLine' => $last['endLine'], 'endColumn' => $last['endColumn'], 'endOffset' => $last['endOffset']];
        }

        return $line;
    }

    /**
     * @param array<int, array<string, mixed>> $children
     *
     * @return array<int, array<string, mixed>>
     */
    private function lineContents(array $children): array
    {
        $count = 0;
        while (($children[$count]['type'] ?? null) === 'non_breaking_space') {
            $count++;
        }
        if ($count === 0) {
            return $children;
        }
        $next = $children[$count] ?? null;
        $hasText = ($next['type'] ?? null) === 'text';
        $end = $count + ($hasText ? 1 : 0);
        $text = [

            'type' => 'text',
            'value' => str_repeat(' ', $count)
            . ($hasText && is_string($next['value'] ?? null) ? $next['value'] : ''),
        ];
        $beginPos = self::object($children[0]['pos'] ?? null);
        $endPos = self::object($children[$end - 1]['pos'] ?? null);
        if ($beginPos !== null && $endPos !== null) {
            $text['pos'] = [
                ...$beginPos,
                'endLine' => $endPos['endLine'],
                'endColumn' => $endPos['endColumn'],
                'endOffset' => $endPos['endOffset'],
            ];
        }

        return [$text, ...array_slice($children, $end)];
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     */
    private function cell(array &$node, array $old): void
    {
        $content = $this->nodeList($node['children'] ?? null);
        $leading = $this->leadingWraps($old);
        if ($leading > 0) {
            $content = array_slice($content, $leading);
        }
        $holder = ['children' => $content];
        $this->coalesce($holder);
        $content = $this->nodeList($holder['children'] ?? null);
        $node['children'] = $content;
        if ($content !== [] && isset($node['span'])) {
            unset($node['span']);
        }
        $first = $content[0] ?? null;
        if (isset($node['span']) && $content === []) {
            return;
        }
        if (is_array($first) && in_array($first['type'] ?? null, ['paragraph', 'cell_paragraph'], true)) {
            return;
        }
        $wrapped = ['type' => 'cell_paragraph', 'children' => $content];
        $begin = self::object($content[0]['pos'] ?? null);
        $end = self::object($content[count($content) - 1]['pos'] ?? null);
        if ($begin !== null && $end !== null) {
            $wrapped['pos'] = [...$begin, 'endLine' => $end['endLine'], 'endColumn' => $end['endColumn'], 'endOffset' => $end['endOffset']];
        }
        $node['children'] = [$wrapped];
        $this->coalesce($node['children'][0]);
    }

    /**
     * @param array<string, mixed> $old
     */
    private function leadingWraps(array $old): int
    {
        $count = 0;
        foreach ($this->nodeList($old['children'] ?? null) as $child) {
            if (($child['type'] ?? null) !== 'cell_wrap') {
                break;
            }
            $count++;
        }

        return $count;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     */
    private function table(array &$node, array $old): void
    {
        if (!is_array($node['rows'] ?? null)) {
            return;
        }
        $rows = $this->nodeList($node['rows']);
        $this->tableColumns($node, $rows);
        $head = 0;
        foreach ($rows as $row) {
            $cells = $this->nodeList($row['children'] ?? null);
            $visible = array_values(array_filter($cells, static fn (array $cell): bool => !isset($cell['span'])));
            if (
                $visible === [] || !array_reduce(
                    $visible,
                    static fn (bool $all, array $cell): bool => $all && ($cell['header'] ?? false) === true,
                    true,
                )
            ) {
                break;
            }
            $head++;
        }
        $groups = [];
        if ($head > 0) {
            $groups[] = $this->tableGroup('table_head', array_slice($rows, 0, $head));
        }
        if ($head < count($rows)) {
            $groups[] = $this->tableGroup('table_body', array_slice($rows, $head));
        }
        $explicit = $this->explicitTableGroups($rows, $old);
        $node['children'] = $explicit ?? $groups;
        $this->normalizeSpans($node['children']);
        unset($node['rows'], $node['rowGroups']);
        $this->tableAttrs($node);
    }

    /**
     * @param array<int, MigratedCell> $groups
     */
    private function normalizeSpans(array &$groups): void
    {
        foreach ($groups as $groupAt => $group) {
            $rows = $this->nodeList($group['children'] ?? null);
            $widths = [];
            foreach ($rows as $rowAt => $row) {
                $cells = $this->nodeList($row['children'] ?? null);
                $widths = $this->cellWidths($cells, $widths);
                $above = $this->nodeList($rows[$rowAt - 1]['children'] ?? null);
                $footRow = $rowAt === 0 && ($group['type'] ?? null) === 'table_foot';
                $rows[$rowAt]['children'] = $this->normalizeRow($cells, $above, $widths, $footRow);
            }
            $this->recountRowspans($rows);
            $groups[$groupAt]['children'] = $rows;
        }
    }

    /**
     * @param array<int, MigratedCell> $cells
     * @param array<int, MigratedCell> $above
     * @param array<int, int> $widths
     * @param bool $footRow
     *
     * @return array<int, MigratedCell>
     */
    private function normalizeRow(array $cells, array $above, array $widths, bool $footRow): array
    {
        $wideEnd = 0;
        foreach ($cells as $columnAt => $cell) {
            $span = $cell['span'] ?? null;
            if ($span === 'rowspan' && ($widths[$columnAt] ?? 1) > 1) {
                $wideEnd = $columnAt + $widths[$columnAt];
            }
            if (
                $columnAt < $wideEnd
                || !$this->spanJoinsNothing($cell, $cells[$columnAt - 1] ?? null, $above[$columnAt] ?? null, $footRow)
            ) {
                continue;
            }
            $mark = $footRow && $span === 'rowspan' ? [['type' => 'text', 'value' => '^']] : [];
            unset($cell['span']);
            $cell['children'] = [['type' => 'cell_paragraph', 'children' => $mark]];
            $cells[$columnAt] = $cell;
        }

        return $cells;
    }

    /**
     * The width of each cell at its column. A `^` with a run of `<` that covers the wider cell above exactly has the
     * width of that cell (C2-B-172).
     *
     * @param array<int, MigratedCell> $cells
     * @param array<int, int> $above The widths of the row above.
     *
     * @return array<int, int>
     */
    private function cellWidths(array $cells, array $above): array
    {
        $widths = [];
        $start = null;
        foreach ($cells as $at => $cell) {
            $span = $cell['span'] ?? null;
            if ($span === 'colspan') {
                if ($start !== null) {
                    $widths[$start]++;
                }

                continue;
            }
            $start = $at;
            $widths[$at] = 1;
        }
        foreach ($cells as $at => $cell) {
            $span = $cell['span'] ?? null;
            if ($span === null && is_int($cell['colspan'] ?? null)) {
                $widths[$at] = max($widths[$at], $cell['colspan']);
            } elseif ($span === 'rowspan' && $widths[$at] !== ($above[$at] ?? 1)) {
                $widths[$at] = 1;
            }
        }

        return $widths;
    }

    /**
     * @param array<string, mixed> $cell
     * @param array<string, mixed>|null $left
     * @param array<string, mixed>|null $above
     * @param bool $footRow
     */
    private function spanJoinsNothing(array $cell, ?array $left, ?array $above, bool $footRow): bool
    {
        $span = $cell['span'] ?? null;
        if ($footRow && $span === 'rowspan') {
            return true;
        }
        if ($span === 'colspan') {
            return $left === null || ($left['span'] ?? null) === 'rowspan';
        }

        return $span === 'rowspan' && ($above === null || ($above['span'] ?? null) === 'colspan'
            || ($above['colspan'] ?? 1) > 1);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function recountRowspans(array &$rows): void
    {
        foreach ($rows as $rowAt => $row) {
            $cells = $this->nodeList($row['children'] ?? null);
            foreach ($cells as $columnAt => $cell) {
                if (!is_int($cell['rowspan'] ?? null)) {
                    continue;
                }
                $count = 1;
                while (($this->nodeList($rows[$rowAt + $count]['children'] ?? null)[$columnAt]['span'] ?? null) === 'rowspan') {
                    $count++;
                }
                if ($count > 1) {
                    $cell['rowspan'] = $count;
                } else {
                    unset($cell['rowspan']);
                }
                $cells[$columnAt] = $cell;
            }
            $rows[$rowAt]['children'] = $cells;
        }
    }

    /**
     * @param string $type
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<string, mixed>
     */
    private function tableGroup(string $type, array $rows): array
    {
        return ['type' => $type, 'children' => $rows] + (isset($rows[0]['pos']) ? ['pos' => $rows[0]['pos']] : []);
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, mixed> $old
     *
     * @return array<int, array<string, mixed>>|null
     */
    private function explicitTableGroups(array $rows, array $old): ?array
    {
        $declared = self::object($old['rowGroups'] ?? null);
        if ($declared === null) {
            return null;
        }
        $groups = [];
        $at = 0;
        $add = function (string $type, int $count, array $fields = []) use (&$groups, &$at, $rows): void {
            $taken = array_slice($rows, $at, $count);
            $at += $count;
            if ($taken !== []) {
                $group = $this->tableGroup($type, $taken);
                if (isset($fields['attrs'])) {
                    $group['attrs'] = $fields['attrs'];
                    $this->attrs($group);
                    unset($fields['attrs']);
                }
                $groups[] = $group + $fields;
            }
        };
        $add(
            'table_head',
            $this->groupCount($declared['headRows'] ?? null),
            isset($declared['headAttrs']) ? ['attrs' => $declared['headAttrs']] : [],
        );
        foreach (is_array($declared['bodies'] ?? null) ? $declared['bodies'] : [] as $body) {
            if (!is_array($body) || array_is_list($body)) {
                continue;
            }
            $add(
                'table_body',
                $this->groupCount($body['headRows'] ?? null) + $this->groupCount($body['bodyRows'] ?? null),
                array_intersect_key($body, array_flip(['rowHeadColumns', 'attrs'])),
            );
        }
        $add(
            'table_foot',
            $this->groupCount($declared['footRows'] ?? null),
            isset($declared['footAttrs']) ? ['attrs' => $declared['footAttrs']] : [],
        );
        $add('table_body', count($rows) - $at);

        return $groups;
    }

    private function groupCount(mixed $value): int
    {
        return is_int($value) && $value > 0 ? $value : 0;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<mixed> $rows
     */
    private function tableColumns(array &$node, array $rows): void
    {
        $width = 0;
        foreach ($rows as $row) {
            if (is_array($row) && is_array($row['children'] ?? null)) {
                $width = max($width, count($row['children']));
            }
        }
        $oldColumns = is_array($node['columns'] ?? null) ? $node['columns'] : [];
        $columns = [];
        $columnCount = max(count($oldColumns), $width);
        for ($at = 0; $at < $columnCount; $at++) {
            $column = ['type' => 'table_column'];
            $old = self::object($oldColumns[$at] ?? null);
            if ($old !== null) {
                $column += array_intersect_key($old, array_flip(['align', 'valign', 'width']));
            }
            $columns[] = $column;
        }
        $node['columns'] = $columns;
    }

    /**
     * @param array<string, mixed> $node
     */
    private function tableAttrs(array &$node): void
    {
        $attrs = $node['attrs'] ?? null;
        if (!is_array($attrs) || !is_array($attrs['keyValues'] ?? null)) {
            return;
        }
        $names = ['header-rows', 'footer-rows', 'row-head-columns', 'aligns', 'widths', 'table'];
        $attrs['keyValues'] = array_values(array_filter(
            $attrs['keyValues'],
            static fn ($pair): bool => !is_array($pair) || !in_array($pair[0] ?? null, $names, true),
        ));
        if ($attrs['keyValues'] === []) {
            unset($attrs['keyValues']);
        }
        if ($attrs === []) {
            unset($node['attrs']);
        } else {
            $node['attrs'] = $attrs;
        }
    }

    /**
     * @param array<string, mixed> $node
     */
    private function figureShape(array &$node): void
    {
        if (is_array($node['shortCaption'] ?? null) && is_array($node['caption'] ?? null)) {
            $node['caption']['short'] = $node['shortCaption'];
        }
        unset($node['shortCaption']);
        $kind = self::object($node['kind'] ?? null);
        if ($kind !== null && isset($kind['type'])) {
            $node['children'] = [$this->node($kind, $this->at . '/target')[0]];
        }
        unset($node['kind'], $node['target']);
    }

    /**
     * @param array<string, mixed> $node
     *
     * @return array<int, array<string, mixed>>
     */
    private function figure(array $node): array
    {
        $children = $this->nodeList($node['children'] ?? null);
        $first = $children[0] ?? null;
        $rest = array_slice($children, 1);
        $captionable = is_array($first) && (in_array($first['type'] ?? null, ['code_block', 'block_quote'], true)
            || (($first['type'] ?? null) === 'paragraph' && in_array($first['role'] ?? null, ['image', 'math'], true)));
        if (!$captionable || array_filter($rest, static fn ($child): bool => ($child['type'] ?? null) !== 'comment') !== []) {
            $node['type'] = 'figure_group';

            return [$node];
        }
        foreach (['caption', 'attrs', 'lang', 'dir', 'pos'] as $field) {
            if (isset($node[$field])) {
                $first[$field] = $node[$field];
            }
        }
        if (($first['type'] ?? null) === 'code_block') {
            return [$first, ...$rest];
        }
        $this->figureComments($first, $rest);

        return [$first];
    }

    /**
     * @param array<string, mixed> $first
     * @param array<int, array<string, mixed>> $rest
     */
    private function figureComments(array &$first, array $rest): void
    {
        $inner = $this->nodeList($first['children'] ?? null);
        if (($first['type'] ?? null) === 'paragraph') {
            foreach ($rest as $comment) {
                $inner[] = ['type' => 'soft_break'];
                $inner[] = $comment;
            }
        } else {
            array_push($inner, ...$rest);
        }
        $first['children'] = $inner;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     */
    private function listShape(array &$node, array $old): void
    {
        $marker = is_array($node['marker'] ?? null) ? $node['marker'] : null;
        if ($marker === null) {
            $marker = ($old['ordered'] ?? false) === true
                ? ['kind' => 'ordered', 'style' => $old['olType'] ?? '1', 'delimiter' => $old['delim'] ?? '.']
                : ['kind' => 'bullet', 'char' => $old['bulletChar'] ?? '-'];
            $node['spacing'] = ($old['tight'] ?? true) === false ? 'loose' : 'tight';
        }
        self::listStart($node, $marker, $old);
        unset($marker['bare']);
        $node['marker'] = $marker;
        unset(
            $node['ordered'],
            $node['tight'],
            $node['olType'],
            $node['delim'],
            $node['bulletChar'],
            $node['start'],
            $node['bareMarker'],
        );
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $marker
     * @param array<string, mixed> $old
     */
    private static function listStart(array &$node, array &$marker, array $old): void
    {
        if (($marker['kind'] ?? null) !== 'ordered') {
            return;
        }
        if (is_int($old['start'] ?? null) && $old['start'] >= 0 && $old['start'] <= 999999999 && $old['start'] !== 1) {
            $marker['start'] = $old['start'];
        }
        $attrs = self::object($node['attrs'] ?? null);
        if ($attrs === null || !is_array($attrs['keyValues'] ?? null)) {
            return;
        }
        $pairs = $attrs['keyValues'];
        foreach ($pairs as $at => $pair) {
            if (!is_array($pair) || ($pair[0] ?? null) !== 'start') {
                continue;
            }
            $value = $pair[1] ?? null;
            if (is_string($value) && ctype_digit($value) && (int)$value <= 999999999 && (int)$value !== 1) {
                $marker['start'] = (int)$value;
            }
            array_splice($pairs, $at, 1);
            if ($pairs === []) {
                unset($attrs['keyValues']);
            } else {
                $attrs['keyValues'] = $pairs;
            }
            if ($attrs === []) {
                unset($node['attrs']);
            } else {
                $node['attrs'] = $attrs;
            }

            return;
        }
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $old
     */
    private function itemShape(array &$node, array $old): void
    {
        $task = is_array($node['task'] ?? null) ? $node['task'] : null;
        if ($task === null && array_key_exists('checked', $old)) {
            $task = ['mark' => $old['checked'] ? 'x' : ' '];
        }
        if (isset($old['taskState'])) {
            $task = ['mark' => $old['taskState']];
        }
        if ($task !== null) {
            unset($task['status']);
            $node['task'] = $task;
        }
        unset($node['checked'], $node['taskState']);
    }

    /**
     * @param array<string, mixed> $node
     */
    private function attrs(array &$node): void
    {
        $attrs = $node['attrs'] ?? null;
        if (!is_array($attrs)) {
            return;
        }
        if (is_array($attrs['keyValues'] ?? null) && array_is_list($attrs['keyValues'])) {
            unset($attrs['order']);
            $node['attrs'] = $attrs;

            return;
        }
        if (!is_array($attrs['keyValues'] ?? null)) {
            unset($attrs['order']);
            if ($attrs === []) {
                unset($node['attrs']);
            } else {
                $node['attrs'] = $attrs;
            }

            return;
        }
        $values = $attrs['keyValues'];
        $order = is_array($attrs['order'] ?? null) ? $attrs['order'] : [];
        $names = [];
        foreach ([...$order, ...array_keys($values)] as $name) {
            if (is_string($name) && !in_array($name, $names, true)) {
                $names[] = $name;
            }
        }
        $pairs = self::attributePairs($attrs, $values, $names);
        if ($pairs === []) {
            unset($attrs['keyValues']);
        } else {
            $attrs['keyValues'] = $pairs;
        }
        unset($attrs['order']);
        $node['attrs'] = $attrs;
    }

    /**
     * @param array<string, mixed> $attrs
     * @param array<mixed, mixed> $values
     * @param array<int, string> $names
     *
     * @return array<int, array<int, string>>
     */
    private static function attributePairs(array &$attrs, array $values, array $names): array
    {
        $pairs = [];
        $indices = [];
        foreach ($names as $name) {
            $value = $values[$name] ?? null;
            if (!is_string($value)) {
                continue;
            }
            $folded = strtolower($name);
            if ($folded === 'id') {
                $attrs['id'] = $value;
            } elseif ($folded === 'class') {
                $attrs['classes'] = [$value];
            } elseif (isset($indices[$folded])) {
                $pairs[$indices[$folded]][1] = $value;
            } else {
                $indices[$folded] = count($pairs);
                $pairs[] = [$name, $value];
            }
        }

        return $pairs;
    }

    /**
     * @param array<mixed> $items
     * @param string $path
     *
     * @return array<int, array<string, mixed>>
     */
    private function nodes(array $items, string $path): array
    {
        $out = [];
        foreach ($items as $index => $item) {
            $node = self::object($item);
            if ($node === null) {
                continue;
            }
            if (!is_string($node['type'] ?? null)) {
                $this->lose($path . '/' . $index, 'a node has no type');

                continue;
            }
            array_push($out, ...$this->node($node, $path . '/' . $index));
        }

        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function object(mixed $value): ?array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            return null;
        }
        $out = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                return null;
            }
            $out[$key] = $item;
        }

        return $out;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function nodeList(mixed $value): array
    {
        if (!is_array($value)) {
            return [];
        }
        $out = [];
        foreach ($value as $item) {
            $node = self::object($item);
            if ($node !== null) {
                $out[] = $node;
            }
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $node
     */
    private function coalesce(array &$node): void
    {
        if (!isset($node['children']) || !is_array($node['children'])) {
            return;
        }
        $out = [];
        foreach ($node['children'] as $child) {
            $last = count($out) - 1;
            $previous = $out[$last] ?? null;
            if (
                is_array($child) && is_array($previous) && ($child['type'] ?? null) === 'text'
                && ($previous['type'] ?? null) === 'text' && is_string($child['value'] ?? null)
                && is_string($previous['value'] ?? null)
            ) {
                $out[$last] = [...$previous, 'value' => $previous['value'] . $child['value']];
                if (is_array($previous['pos'] ?? null) && is_array($child['pos'] ?? null)) {
                    $out[$last]['pos'] = [
                        ...$previous['pos'],
                        'endLine' => $child['pos']['endLine'],
                        'endColumn' => $child['pos']['endColumn'],
                        'endOffset' => $child['pos']['endOffset'],
                    ];
                }
            } else {
                $out[] = $child;
            }
        }
        $node['children'] = $out;
    }
}
