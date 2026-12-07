<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\BlockParser;
use MarkupCarve\Carve\Block\TableBuilder;
use MarkupCarve\Carve\Block\TreeSink;
use MarkupCarve\Carve\Json\TreeDecoder;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\TableGrid;

/**
 * @internal
 */
trait TableWriterRules2
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_TABLE_HEAD_TABLE_BODY_TABLE_FOOT = [NodeType::TableHead, NodeType::TableBody, NodeType::TableFoot];

    /**
     * C2-W-002, C2-W-117: a group the written rows read back as another group, or not at all, is reported, so no
     * group is lost without a report (carve-js `reportUnread`).
     *
     * @param array<mixed> $node
     * @param string $path
     * @param string $attributeLine
     * @param array<string> $written
     *
     * @return void
     */
    private function loseUnreadGroup(array $node, string $path, string $attributeLine, array $written): void
    {
        $groups = $this->writtenGroups($node, $path);
        if ($groups === null || $groups === [] || self::plainGroups($groups)) {
            return;
        }
        $source = ($attributeLine === '' ? '' : $attributeLine . "\n") . implode("\n", $written) . "\n";
        // The groups are decided by the block parse (C2-B-178, C2-B-187), so the inlines are not read.
        $sink = new TreeSink($source);
        (new BlockParser($sink))->parse($source, true);
        $table = null;
        $before = false;
        foreach ($sink->root->children ?? [] as $block) {
            // A comment before the first row reads back before the table.
            if ($block->type !== 'comment') {
                $table = $block;

                break;
            }
            $before = true;
        }
        if ($before) {
            $this->w->lose($path, 'table', null);

            return;
        }
        $read = self::readGroups($table);
        foreach ($groups as $k => [$type, $rows, $at, , $kinds, $lead]) {
            if (!isset($read[$k]) || [$read[$k][0], $read[$k][1]] !== [$type, $rows]) {
                $this->w->lose($path . '/children/' . $at, $type, null);

                return;
            }
            if ($read[$k][2] === $kinds) {
                continue;
            }
            // A comment before the first row of a group reads back at the end of the group above.
            $this->w->lose($path . '/children/' . $at, $type, null);
            $next = $groups[$k + 1] ?? null;
            if ($next !== null && $next[5] !== null && !str_starts_with($read[$k + 1][2] ?? '', 'c')) {
                $this->w->lose($path . '/children/' . $next[2] . '/children/' . $next[5], 'comment', null);
            }

            return;
        }
        if (count($read) > count($groups)) {
            [$type, , $at] = $groups[count($groups) - 1];
            $this->w->lose($path . '/children/' . $at, $type, null);
        }
    }

    /**
     * The groups of the table with their rows, or null where a row with no cell (C2-W-057) is reported already: the
     * row it is written as moves the groups.
     *
     * @param array<mixed> $node
     * @param string $path
     *
     * @return array<array{0: string, 1: int, 2: int|string, 3: array<mixed>, 4: string, 5: int|string|null}>|null
     */
    private function writtenGroups(array $node, string $path): ?array
    {
        $groups = [];
        foreach (is_array($node['children'] ?? null) ? $node['children'] : [] as $at => $group) {
            $type = is_array($group) ? $group['type'] ?? null : null;
            if (
                !is_array($group) || !$type instanceof NodeType
                || !in_array($type, self::KINDS_TABLE_HEAD_TABLE_BODY_TABLE_FOOT, true)
            ) {
                continue;
            }
            $children = $this->groupChildren(is_array($group['children'] ?? null) ? $group['children'] : [], "$path/children/$at");
            if ($children === null) {
                return null;
            }
            [$rows, $kinds, $lead] = $children;
            $groups[] = [$type->value, count($rows), $at, $rows, $kinds, $lead];
        }

        return $groups;
    }

    /**
     * The rows of a group, its rows and comments in order (`r`, `c`), and the index of a comment before its first row.
     *
     * @param array<mixed> $children
     * @param string $path
     *
     * @return array{0: array<mixed>, 1: string, 2: int|string|null}|null
     */
    private function groupChildren(array $children, string $path): ?array
    {
        $rows = [];
        $kinds = '';
        $lead = null;
        foreach ($children as $r => $row) {
            if (is_array($row) && ($row['type'] ?? null) === NodeType::Comment) {
                $kinds .= 'c';
                $lead ??= $rows === [] ? $r : null;

                continue;
            }
            if (!is_array($row) || ($row['type'] ?? null) !== NodeType::TableRow) {
                continue;
            }
            if ($this->w->lostAt("$path/children/$r")) {
                return null;
            }
            $kinds .= 'r';
            $rows[] = $row;
        }

        return [$rows, $kinds, $lead];
    }

    /**
     * @return array<array{0: string, 1: int, 2: string}>
     */
    private static function readGroups(?Node $table): array
    {
        $read = [];
        if ($table === null || $table->type !== 'table') {
            return $read;
        }
        foreach ($table->children ?? [] as $group) {
            if (in_array($group->kind, self::KINDS_TABLE_HEAD_TABLE_BODY_TABLE_FOOT, true)) {
                $kinds = '';
                foreach ($group->children ?? [] as $row) {
                    $kinds .= $row->type === 'table_row' ? 'r' : ($row->type === 'comment' ? 'c' : '');
                }
                $read[] = [$group->type, substr_count($kinds, 'r'), $kinds];
            }
        }

        return $read;
    }

    /**
     * A body, or a head of header rows above one body that does not lead with a header row, reads back unchanged.
     *
     * @param array<array{0: string, 1: int, 2: int|string, 3: array<mixed>, 4: string, 5: int|string|null}> $groups
     */
    private static function plainGroups(array $groups): bool
    {
        foreach ($groups as $group) {
            if ($group[5] !== null) {
                return false;
            }
        }
        $body = $groups[count($groups) - 1];
        if ($body[0] !== 'table_body' || $body[1] === 0 || count($groups) > 2 || self::leadingHeaderRows([$body[3][0]]) > 0) {
            return false;
        }
        if (count($groups) === 1) {
            return true;
        }
        $head = $groups[0];
        if ($head[0] !== 'table_head' || $head[1] === 0) {
            return false;
        }
        foreach ($head[3] as $row) {
            if (self::leadingHeaderRows([$row]) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * C2-A-093, C2-M-074: the span marks are the only spelling of a count, so a count they do not derive, as an
     * imported span has, is lost.
     *
     * @param array<mixed> $node
     * @param string $path
     *
     * @return void
     */
    private function spanCounts(array $node, string $path): void
    {
        if ($this->spans !== null) {
            // C2-W-117: every written cell, mark or not, is one column, so a row span with no marks shortens the rows.
            if (self::writtenWidth($node, $path, $this->spans) !== count(is_array($node['columns'] ?? null) ? $node['columns'] : [])) {
                $this->w->lose($path, 'table', 'columns');
            }
            foreach ($this->spans->unspelled as $at) {
                $this->w->lose($at, 'table_cell', 'rowspan');
            }

            return;
        }
        if (!self::hasSpanFields($node)) {
            return;
        }
        $table = TreeDecoder::fromArray(['type' => NodeType::Table] + $node);
        if ($table === null) {
            return;
        }
        $supplied = self::cells($table, $path);
        $grid = TableGrid::of($table);
        $grid->deriveSpans();
        foreach ($supplied as [$cell, $at, $fields]) {
            foreach (['colspan', 'rowspan'] as $field) {
                $given = $fields[$field] ?? 1;
                $derived = $grid->marks ? $cell->f[$field] ?? 1 : 1;
                if ($given !== $derived) {
                    $this->w->lose($at, 'table_cell', $field);
                }
            }
        }
    }

    /**
     * The columns a parse of the written rows counts: the cells of the widest row, with the marks `$spans` adds.
     *
     * @param array<mixed> $node
     * @param string $path
     * @param \MarkupCarve\Carve\Writer\SpanMarks $spans
     */
    private static function writtenWidth(array $node, string $path, SpanMarks $spans): int
    {
        $width = 0;
        foreach (is_array($node['children'] ?? null) ? $node['children'] : [] as $g => $group) {
            if (!is_array($group) || ($group['type'] ?? null) === NodeType::Comment) {
                continue;
            }
            foreach (is_array($group['children'] ?? null) ? $group['children'] : [] as $r => $row) {
                if (!is_array($row) || ($row['type'] ?? null) !== NodeType::TableRow) {
                    continue;
                }
                $cells = $spans->rows[$path . '/children/' . $g . '/children/' . $r]
                    ?? array_filter(is_array($row['children'] ?? null) ? $row['children'] : [], 'is_array');
                $width = max($width, count($cells));
            }
        }

        return $width;
    }

    /**
     * Without a mark or a count there is no span to compare and no tree copy is
     * needed. Plain wide tables otherwise duplicate every cell in JSON form.
     *
     * @param array<mixed> $table
     */
    private static function hasSpanFields(array $table): bool
    {
        foreach (is_array($table['children'] ?? null) ? $table['children'] : [] as $group) {
            if (!is_array($group)) {
                continue;
            }
            foreach (is_array($group['children'] ?? null) ? $group['children'] : [] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                foreach (is_array($row['children'] ?? null) ? $row['children'] : [] as $cell) {
                    if (
                        is_array($cell) && (isset($cell['span']) || ($cell['colspan'] ?? 1) > 1
                        || ($cell['rowspan'] ?? 1) > 1)
                    ) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Node $table
     * @param string $path
     *
     * @return array<array{0: \MarkupCarve\Carve\Node, 1: string, 2: array<string, mixed>}> Each cell, its path and its
     *   fields as supplied.
     */
    private static function cells(Node $table, string $path): array
    {
        $out = [];
        foreach ($table->children ?? [] as $g => $group) {
            foreach ($group->type === 'comment' ? [] : $group->children ?? [] as $r => $row) {
                foreach ($row->type === 'table_row' ? $row->children ?? [] : [] as $k => $cell) {
                    $out[] = [$cell, $path . '/children/' . $g . '/children/' . $r . '/children/' . $k, $cell->f];
                }
            }
        }

        return $out;
    }

    /**
     * The rows and comments of a pipe table, one entry per line.
     *
     * @param array<mixed> $node
     * @param string $path
     *
     * @return array<array{lead: string, segments: array<string>, tail: string}|string>
     */
    private function lines(array $node, string $path): array
    {
        $lines = [];
        $children = is_array($node['children'] ?? null) ? $node['children'] : [];
        $lastGroup = -1;
        foreach ($children as $g => $group) {
            $type = is_array($group) ? $group['type'] ?? null : null;
            if (in_array($type, self::KINDS_TABLE_HEAD_TABLE_BODY_TABLE_FOOT, true)) {
                $lastGroup = $g;
            }
        }
        foreach ($children as $g => $group) {
            if (!is_array($group)) {
                continue;
            }
            if (($group['type'] ?? null) === NodeType::Comment) {
                $lines[] = $this->commentLine($group, $path . '/children/' . $g);

                continue;
            }
            $this->group($group, $path . '/children/' . $g, $g === $lastGroup, $lines);
        }

        return $lines;
    }

    /**
     * @param array<mixed> $group
     * @param string $path
     * @param bool $last
     * @param array<array{lead: string, segments: array<string>, tail: string}|string> $lines
     *
     * @return void
     */
    private function group(array $group, string $path, bool $last, array &$lines): void
    {
        $items = is_array($group['children'] ?? null) ? $group['children'] : [];
        // C2-W-117: a pipe table has no spelling of the attributes of a head, a body or a foot.
        $this->loseGroupFields($group, $path);
        // C2-W-136: beside a body key that `attrs` keeps, no `body-header-rows` is made and the marks stay.
        $bodyHeaders = ($group['type'] ?? null) === NodeType::TableBody && !$this->keepsBodyKey ? self::leadingHeaderRows($items) : 0;
        $this->blocked = $this->blockedMarks($items, $path);
        $rowIndex = 0;
        $lastAt = count($items) - 1;
        foreach ($items as $at => $item) {
            if (!is_array($item)) {
                continue;
            }
            if (($item['type'] ?? null) === NodeType::Comment) {
                // C2-W-135: a comment that ends the last group is kept in it by an empty continuation row, which
                // stands for the empty continuation rows recorded below the last row.
                if ($last && $at === $lastAt) {
                    self::dropBlankTail($lines);
                }
                $lines[] = $this->commentLine($item, $path . '/children/' . $at);
                if ($last && $at === $lastAt) {
                    $lines[] = ['lead' => '+', 'segments' => [' '], 'tail' => ''];
                }

                continue;
            }
            $head = ($group['type'] ?? null) === NodeType::TableHead;
            foreach ($this->row($item, $path . '/children/' . $at, $head, $rowIndex < $bodyHeaders) as $line) {
                $lines[] = $line;
            }
            $rowIndex++;
        }
    }

    /**
     * A table group has no source spelling for its authored attributes, language or direction.
     *
     * @param array<mixed> $group
     * @param string $path
     */
    private function loseGroupFields(array $group, string $path): void
    {
        foreach (['attrs', 'lang', 'dir'] as $field) {
            if (isset($group[$field])) {
                $this->w->lose($path, Kinds::name($group), $field);
            }
        }
    }

    /**
     * Removes the continuation rows of only empty fragments that end the last row written.
     *
     * @param array<array{lead: string, segments: array<string>, tail: string}|string> $lines
     *
     * @return void
     */
    private static function dropBlankTail(array &$lines): void
    {
        $at = count($lines) - 1;
        while ($at >= 0 && is_string($lines[$at])) {
            $at--;
        }
        while ($at > 0 && is_array($lines[$at]) && $lines[$at]['lead'] === '+' && trim(implode('', $lines[$at]['segments'])) === '') {
            array_splice($lines, $at, 1);
            $at--;
        }
    }

    /**
     * C2-W-135: a comment among the rows is a comment-only line, which reads back as a line comment (C2-W-117).
     *
     * @param array<mixed> $comment
     * @param string $path
     *
     * @return string
     */
    private function commentLine(array $comment, string $path): string
    {
        if (($comment['form'] ?? 'line') !== 'line') {
            $this->w->lose($path, 'comment', 'form');
        }
        $value = rtrim(str_replace("\n", ' ', is_string($comment['value'] ?? null) ? $comment['value'] : ''), " \t");

        return $value === '' ? '%%' : '%% ' . $value;
    }

    /**
     * The lines of one row: the row and its continuation rows (C2-W-067).
     *
     * @param array<mixed> $row
     * @param string $path
     * @param bool $head
     * @param bool $bodyHeader
     *
     * @return array<array{lead: string, segments: array<string>, tail: string}>
     */
    private function row(array $row, string $path, bool $head, bool $bodyHeader): array
    {
        // C2-L-019: the recorded continuation rows include those with only empty fragments.
        $below = $this->w->fact($path, 'continuationLines');
        // Without the count the wraps alone place the continuation rows.
        $below = is_int($below) ? max(0, $below) : PHP_INT_MAX;
        $height = $below === PHP_INT_MAX ? 1 : $below + 1;
        $points = $this->w->wrapPoints;
        $starts = $this->w->wrapStarts;
        $start = $height;
        [$first, $continued, $height] = $this->cellLines($row, $path, $head, $bodyHeader, $below, $start);
        // C2-B-169, C2-W-088: a bare run of a cell that pairs with a run of a later cell reads as a code span, whose
        // opener reports the backtick kind of that cell, as the first read-back round would. A cell found again is
        // left to the rounds.
        $ticked = $this->w->repairTrace === null && self::tickedCells($row) >= 2;
        while ($ticked) {
            $cells = self::cellsPairedAcross([$first, ...self::continuedSegments($first, $continued, $height)]);
            if ($cells === [] || array_intersect_key($cells, $this->tickedCells) !== [] || !$this->plainTicks($row, $path, $cells)) {
                break;
            }
            $cells = array_fill_keys(array_keys($cells), true);
            $this->tickedCells += $cells;
            $this->w->wrapPoints = $points;
            $this->w->wrapStarts = $starts;
            [$first, $continued, $height] = $this->cellLines($row, $path, $head, $bodyHeader, $below, $start, [$cells, $first, $continued]);
        }
        $this->tickedCells = [];
        if (self::titleTicks($row) && self::splitsOtherwise([$first, ...self::continuedSegments($first, $continued, $height)])) {
            $this->tickedTitles = true;
            $this->w->wrapPoints = $points;
            $this->w->wrapStarts = $starts;
            [$first, $continued, $height] = $this->cellLines($row, $path, $head, $bodyHeader, $below, $start);
            $this->tickedTitles = false;
        }
        if ($first === []) {
            // C2-W-057: a row with no cell has no spelling, `||` is a row of one empty cell.
            $this->w->lose($path, 'table_row', null);
        }
        $tail = $this->rowAttributes($row, $path);
        $lines = [];
        $lines[] = ['lead' => '|', 'segments' => $first, 'tail' => $tail];
        foreach (self::continuedSegments($first, $continued, $height) as $segments) {
            $lines[] = ['lead' => '+', 'segments' => $segments, 'tail' => ''];
        }

        return $lines;
    }

    /**
     * The first-line segment of each cell of a row, the fragments of the cells that continue, and the row's height.
     *
     * @param array<mixed> $row
     * @param string $path
     * @param bool $head
     * @param bool $bodyHeader
     * @param int $below
     * @param int $height
     * @param array{array<int, true>, array<string>, array<int, array<int, array<int, string>>>}|null $again The cells to write
     *   again, with the lines of the write before, whose other cells stand as they are.
     *
     * @return array{array<string>, array<int, array<int, array<int, string>>>, int}
     */
    private function cellLines(array $row, string $path, bool $head, bool $bodyHeader, int $below, int $height, ?array $again = null): array
    {
        $first = [];
        $continued = [];
        // C2-L-020: the `<` marks that join the cell before them, which hold the `col` fragments of that cell.
        $marks = [];
        foreach ($this->spans->rows[$path] ?? self::rowCells($row, $path) as $index => [$cell, $at]) {
            if (($cell['span'] ?? null) === 'colspan' && !isset($this->blocked[$at])) {
                $marks[$index] = true;
            }
        }
        foreach ($this->spans->rows[$path] ?? self::rowCells($row, $path) as $index => [$cell, $at]) {
            if ($again !== null && !isset($again[0][$index])) {
                $first[] = $again[1][$index];
                if (isset($again[2][$index])) {
                    $continued[$index] = $again[2][$index];
                    $height = max($height, (int)array_key_last($again[2][$index]) + 1);
                }

                continue;
            }
            $this->tickedRow = isset($this->tickedCells[$index]);
            $covers = 1;
            while (isset($marks[$index + $covers])) {
                $covers++;
            }
            [$prefix, $fragments] = $this->cell($cell, $at, $head, $bodyHeader, $below, $covers);
            $this->tickedRow = false;
            $text = $fragments[0][0] ?? '';
            $first[] = $text === '' ? $prefix . ' ' : $prefix . ' ' . $text . ' ';
            if (count($fragments) > 1) {
                $continued[$index] = $fragments;
                $height = max($height, max(array_keys($fragments)) + 1);
            }
        }

        return [$first, $continued, $height];
    }

    /**
     * The segments of each continuation row of a row.
     *
     * @param array<string> $first
     * @param array<int, array<int, array<int, string>>> $continued By cell, line and covered column.
     * @param int $height
     *
     * @return array<array<string>>
     */
    private static function continuedSegments(array $first, array $continued, int $height): array
    {
        $lines = [];
        for ($line = 1; $line < $height; $line++) {
            $segments = array_fill(0, count($first), ' ');
            foreach ($continued as $at => $fragments) {
                foreach ($fragments[$line] ?? [] as $col => $text) {
                    if ($text !== '') {
                        $segments[$at + $col] = ' ' . $text . ' ';
                    }
                }
            }
            $lines[] = $segments;
        }

        return $lines;
    }

    /**
     * The cell whose backtick run the row split (C2-B-169) pairs with a run of a later cell, on each line: the cell
     * before the first written pipe that the split does not keep, with the first character written behind that pipe.
     *
     * @param array<array<string>> $lines
     *
     * @return array<int, string>
     */
    private static function cellsPairedAcross(array $lines): array
    {
        $found = [];
        foreach ($lines as $segments) {
            $line = '|' . implode('|', $segments) . '|';
            $split = TableBuilder::split($line, 0, strlen($line));
            $kept = array_flip($split['seps'] ?? []);
            $pipe = 0;
            foreach ($segments as $index => $segment) {
                $pipe += strlen($segment) + 1;
                if (!isset($kept[$pipe])) {
                    $found[$index] = ltrim($segments[$index + 1] ?? '')[0] ?? '';

                    break;
                }
            }
        }

        return $found;
    }
}
