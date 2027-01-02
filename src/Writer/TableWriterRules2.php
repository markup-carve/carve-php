<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Node as AstNode;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\TableBuilder;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterInline as Atom;
use MarkupCarve\Carve\Json\TreeDecoder;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\TableGrid;

/**
 * @internal
 */
trait TableWriterRules2
{
    /**
     * C2-W-002, C2-W-117: a group the written rows read back as another group, or not at all, is reported, so no
     * group is lost without a report (carve-js `reportUnread`).
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param string $attributeLine
     * @param array<string> $written
     *
     * @return void
     */
    private function loseUnreadGroup(AstNode $node, string $path, string $attributeLine, array $written): void
    {
        $groups = $this->writtenGroups($node, $path);
        if ($groups === null || $groups === []) {
            return;
        }
        $between = $this->commentsBetween($node, $path);
        if ($between === [] && $this->shape->plainGroups($groups)) {
            return;
        }
        $source = ($attributeLine === '' ? '' : $attributeLine . "\n") . implode("\n", $written) . "\n";
        [$before, $read] = $this->w->text->tableReadbacks->of($source, $this->readTable(...));
        if ($before) {
            $this->w->lose($path, 'table', null);

            return;
        }
        foreach ($groups as $k => [$type, $rows, $at, , $kinds, $lead]) {
            if (!isset($read[$k]) || [$read[$k][0], $read[$k][1]] !== [$type, $rows]) {
                $this->w->lose($path . '/children/' . $at, $type->value, null);

                return;
            }
            if ($read[$k][2] === $kinds) {
                continue;
            }
            // A comment between two groups reads back at the end of the group above, which is held as it is.
            $moved = $between[$at] ?? [];
            foreach ($moved as $comment) {
                $this->w->lose($comment, 'comment', null);
            }
            if ($moved !== [] && $read[$k][2] === $kinds . str_repeat('c', count($moved))) {
                continue;
            }
            // A comment before the first row of a group reads back at the end of the group above.
            $this->w->lose($path . '/children/' . $at, $type->value, null);
            $next = $groups[$k + 1] ?? null;
            if ($next !== null && $next[5] !== null && !str_starts_with($read[$k + 1][2] ?? '', 'c')) {
                $this->w->lose($path . '/children/' . $next[2] . '/children/' . $next[5], 'comment', null);
            }

            return;
        }
        if (count($read) > count($groups)) {
            [$type, , $at] = $groups[count($groups) - 1];
            $this->w->lose($path . '/children/' . $at, $type->value, null);
        }
    }

    /**
     * The paths of the comments that stand directly between two groups of the table, by the index of the group above.
     *
     * @return array<int, list<string>>
     */
    private function commentsBetween(AstNode $node, string $path): array
    {
        $between = [];
        $behind = [];
        $above = null;
        foreach ($this->w->read->childList($node) as $at => $child) {
            if ($child instanceof Comment) {
                $behind[] = $path . '/children/' . $at;

                continue;
            }
            if ($above !== null && $behind !== []) {
                $between[$above] = $behind;
            }
            [$above, $behind] = [$at, []];
        }

        return $between;
    }

    /**
     * The groups of the table with their rows, or null where a row with no cell (C2-W-057) is reported already: the
     * row it is written as moves the groups.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return array<array{
     *     0: \MarkupCarve\Carve\Ast\NodeType,
     *     1: int,
     *     2: int,
     *     3: array<\MarkupCarve\Carve\Ast\Node>,
     *     4: string,
     *     5: int|null
     * }>|null
     */
    private function writtenGroups(AstNode $node, string $path): ?array
    {
        $groups = [];
        foreach ($this->w->read->childList($node) as $at => $group) {
            $type = $this->w->read->kind($group);
            if ($type === null || !in_array($type, TableShape::GROUPS, true)) {
                continue;
            }
            $children = $this->groupChildren($this->w->read->childList($group), "$path/children/$at");
            if ($children === null) {
                return null;
            }
            [$rows, $kinds, $lead] = $children;
            $groups[] = [$type, count($rows), $at, $rows, $kinds, $lead];
        }

        return $groups;
    }

    /**
     * The rows of a group, its rows and comments in order (`r`, `c`), and the index of a comment before its first row.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param string $path
     *
     * @return array{0: array<\MarkupCarve\Carve\Ast\Node>, 1: string, 2: int|null}|null
     */
    private function groupChildren(array $children, string $path): ?array
    {
        $rows = [];
        $kinds = '';
        $lead = null;
        foreach ($children as $r => $row) {
            if ($row instanceof Comment) {
                $kinds .= 'c';
                $lead ??= $rows === [] ? $r : null;

                continue;
            }
            if (!$row instanceof TableRow) {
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
     * Whether a comment reads back before the table of `source`, and the groups of that table.
     *
     * @return array{bool, array<array{0: \MarkupCarve\Carve\Ast\NodeType, 1: int, 2: string}>}
     */
    private function readTable(string $source): array
    {
        foreach ((new ReadbackParse())->tree($source)->children as $block) {
            // A comment before the first row reads back before the table.
            if ($block->type() !== NodeType::Comment) {
                return [false, $this->readGroups($block)];
            }

            return [true, []];
        }

        return [false, []];
    }

    /**
     * @return array<array{0: \MarkupCarve\Carve\Ast\NodeType, 1: int, 2: string}>
     */
    private function readGroups(?BlockContent $table): array
    {
        $read = [];
        if (!$table instanceof Table) {
            return $read;
        }
        foreach ($table->children as $group) {
            $type = $group->type();
            if (in_array($type, TableShape::GROUPS, true)) {
                $kinds = '';
                foreach ($this->w->read->childList($group) as $row) {
                    $kinds .= match ($this->w->read->kind($row)) {
                        NodeType::TableRow => 'r',
                        NodeType::Comment => 'c',
                        default => '',
                    };
                }
                $read[] = [$type, substr_count($kinds, 'r'), $kinds];
            }
        }

        return $read;
    }

    /**
     * C2-A-093, C2-M-074: the span marks are the only spelling of a count, so a count they do not derive, as an
     * imported span has, is lost.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return void
     */
    private function spanCounts(AstNode $node, string $path): void
    {
        // C2-W-117: every written cell, mark or not, is one column, so a row span with no marks shortens the rows.
        if ($this->shape->writtenWidth($node, $path, $this->spans) !== count($this->w->read->columns($node))) {
            $this->w->lose($path, 'table', 'columns');
        }
        if ($this->spans === null && !$this->shape->hasSpanFields($node)) {
            return;
        }
        if ($this->spans !== null) {
            foreach ($this->spans->unspelled as $at) {
                $this->w->lose($at, 'table_cell', 'rowspan');
            }

            return;
        }
        $fields = [];
        foreach ((new ReadonlyInput())->subtree($node) as $key => $value) {
            $fields[$key] = $value;
        }
        $table = TreeDecoder::fromArray(['type' => NodeType::Table] + $fields);
        if ($table === null) {
            return;
        }
        $supplied = $this->cells($table, $path);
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
     * @param \MarkupCarve\Carve\Node $table
     * @param string $path
     *
     * @return array<array{0: \MarkupCarve\Carve\Node, 1: string, 2: array<string, mixed>}> Each cell, its path and its
     *   fields as supplied.
     */
    private function cells(Node $table, string $path): array
    {
        $out = [];
        foreach ($table->children ?? [] as $g => $group) {
            foreach ($group->kind === NodeType::Comment ? [] : $group->children ?? [] as $r => $row) {
                foreach ($row->kind === NodeType::TableRow ? $row->children ?? [] : [] as $k => $cell) {
                    $out[] = [$cell, $path . '/children/' . $g . '/children/' . $r . '/children/' . $k, $cell->f];
                }
            }
        }

        return $out;
    }

    /**
     * The rows and comments of a pipe table, one entry per line.
     *
     * @phpstan-impure
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return array<\MarkupCarve\Carve\Writer\TableLine|string>
     */
    private function lines(AstNode $node, string $path): array
    {
        $lines = [];
        $children = $this->w->read->childList($node);
        $lastGroup = -1;
        foreach ($children as $g => $group) {
            if ($this->w->read->isAny($group, TableShape::GROUPS)) {
                $lastGroup = $g;
            }
        }
        foreach ($children as $g => $group) {
            if ($group instanceof Comment) {
                $lines[] = $this->commentLine($group, $path . '/children/' . $g);

                continue;
            }
            $this->group($group, $path . '/children/' . $g, $g === $lastGroup, $lines);
        }

        return $lines;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $group
     * @param string $path
     * @param bool $last
     * @param array<\MarkupCarve\Carve\Writer\TableLine|string> $lines
     *
     * @return void
     */
    private function group(AstNode $group, string $path, bool $last, array &$lines): void
    {
        $items = $this->w->read->childList($group);
        // C2-W-117: a pipe table has no spelling of the attributes of a head, a body or a foot.
        $this->loseGroupFields($group, $path);
        // C2-W-136: beside a body key that `attrs` keeps, no `body-header-rows` is made and the marks stay.
        $bodies = $group instanceof TableBody && !$this->keepsBodyKey;
        $bodyHeaders = $bodies ? $this->shape->leadingHeaderRows($items) : 0;
        $this->blocked = $this->blockedMarks($items, $path);
        $rowIndex = 0;
        $lastAt = count($items) - 1;
        foreach ($items as $at => $item) {
            if ($item instanceof Comment) {
                // C2-W-135: a comment that ends the last group is kept in it by an empty continuation row, which
                // stands for the empty continuation rows recorded below the last row.
                if ($last && $at === $lastAt) {
                    self::dropBlankTail($lines);
                }
                $lines[] = $this->commentLine($item, $path . '/children/' . $at);
                if ($last && $at === $lastAt) {
                    $lines[] = new TableLine(Shape::CONTINUE, [' ']);
                }

                continue;
            }
            $head = $group instanceof TableHead;
            $this->covered?->enterRow();
            $rowLines = $this->row($item, $path . '/children/' . $at, $head, $rowIndex < $bodyHeaders);
            $placed = $this->covered?->leaveRow($rowLines);
            $this->movedCells = $this->movedCells || $placed === null;
            array_push($lines, ...$placed ?? $rowLines);
            $rowIndex++;
        }
    }

    /**
     * A table group has no source spelling for its authored attributes, language or direction.
     *
     * @param \MarkupCarve\Carve\Ast\Node $group
     * @param string $path
     */
    private function loseGroupFields(AstNode $group, string $path): void
    {
        foreach (['attrs', 'lang', 'dir'] as $field) {
            if ($this->w->read->has($group, $field)) {
                $this->w->lose($path, Kinds::name($group), $field);
            }
        }
    }

    /**
     * Removes the continuation rows of only empty fragments that end the last row written.
     *
     * @param array<\MarkupCarve\Carve\Writer\TableLine|string> $lines
     *
     * @return void
     */
    private static function dropBlankTail(array &$lines): void
    {
        $at = count($lines) - 1;
        while ($at >= 0 && is_string($lines[$at])) {
            $at--;
        }
        while ($at > 0 && $lines[$at] instanceof TableLine && $lines[$at]->blankContinuation()) {
            array_splice($lines, $at, 1);
            $at--;
        }
    }

    /**
     * C2-W-135: a comment among the rows is a comment-only line, which reads back as a line comment (C2-W-117).
     *
     * @param \MarkupCarve\Carve\Ast\Node $comment
     * @param string $path
     *
     * @return string
     */
    private function commentLine(AstNode $comment, string $path): string
    {
        if (($this->w->read->form($comment) ?? 'line') !== 'line') {
            $this->w->lose($path, 'comment', 'form');
        }
        $value = rtrim(str_replace("\n", ' ', $this->w->read->value($comment)), " \t");

        return $value === '' ? Shape::LINE_COMMENT : Shape::LINE_COMMENT . ' ' . $value;
    }

    /**
     * The lines of one row: the row and its continuation rows (C2-W-067).
     *
     * @param \MarkupCarve\Carve\Ast\Node $row
     * @param string $path
     * @param bool $head
     * @param bool $bodyHeader
     *
     * @return array<\MarkupCarve\Carve\Writer\TableLine>
     */
    private function row(AstNode $row, string $path, bool $head, bool $bodyHeader): array
    {
        // C2-L-019: the recorded continuation rows include those with only empty fragments.
        $below = $this->w->entry($path)?->continuationLines;
        // Without the count the wraps alone place the continuation rows.
        $below = $below === null ? PHP_INT_MAX : max(0, $below);
        $height = $below === PHP_INT_MAX ? 1 : $below + 1;
        $points = $this->w->wrapPoints;
        $starts = $this->w->wrapStarts;
        $losses = $this->w->markLosses();
        $start = $height;
        [$first, $continued, $height] = $this->cellLines($row, $path, $head, $bodyHeader, $below, $start);
        // C2-B-169, C2-W-088: a bare run of a cell that pairs with a run of a later cell reads as a code span, whose
        // opener reports the backtick kind of that cell, as the first read-back round would. A cell found again is
        // left to the rounds.
        // A line without backticks and pipes in its cells splits at its own pipes alone.
        $mayPair = $continued !== [] || strpbrk(implode('', $first), Atom::TICK . Shape::PIPE) !== false;
        $ticked = $mayPair && $this->w->repairTrace === null && $this->tickedCells($row) >= 2;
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
        foreach ($mayPair ? $this->escapedForms($row) : [] as $form) {
            if (!self::splitsOtherwise([$first, ...self::continuedSegments($first, $continued, $height)])) {
                break;
            }
            [$this->tickedTitles, $this->valuePipes] = $form;
            $this->w->wrapPoints = $points;
            $this->w->wrapStarts = $starts;
            $this->w->rollBackLosses($losses);
            [$first, $continued, $height] = $this->cellLines($row, $path, $head, $bodyHeader, $below, $start);
        }
        [$this->tickedTitles, $this->valuePipes] = [false, ValuePipes::Bare];
        if ($first === []) {
            // C2-W-057: a row with no cell has no spelling, `||` is a row of one empty cell.
            $this->w->lose($path, 'table_row', null);
        }
        $tail = $this->rowAttributes($row, $path);
        $lines = [];
        $lines[] = new TableLine(Shape::PIPE, $first, $tail);
        foreach (self::continuedSegments($first, $continued, $height) as $segments) {
            $lines[] = new TableLine(Shape::CONTINUE, $segments);
        }

        return $lines;
    }

    /**
     * The first-line segment of each cell of a row, the fragments of the cells that continue, and the row's height.
     *
     * @param \MarkupCarve\Carve\Ast\Node $row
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
    private function cellLines(
        AstNode $row,
        string $path,
        bool $head,
        bool $bodyHeader,
        int $below,
        int $height,
        ?array $again = null,
    ): array {
        $first = [];
        $continued = [];
        // C2-L-020: the `<` marks that join the cell before them, which hold the `col` fragments of that cell.
        $marks = [];
        foreach ($this->spans->rows[$path] ?? $this->rowCells($row, $path) as $index => [$cell, $at]) {
            if ($this->w->read->span($cell) === 'colspan' && !isset($this->blocked[$at])) {
                $marks[$index] = true;
            }
        }
        foreach ($this->spans->rows[$path] ?? $this->rowCells($row, $path) as $index => [$cell, $at]) {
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
            $written = $this->cell($cell, $at, $head, $bodyHeader, $below, $covers, $index);
            [$prefix, $fragments] = $written;
            $this->covered?->write($index, $written[2] ?? []);
            $this->tickedRow = false;
            $text = $fragments[0][0] ?? '';
            // C2-B-171: blanks alone are padding, which a second write would not give again.
            $first[] = trim($text, " \t") === '' ? $prefix . ' ' : $prefix . ' ' . $text . ' ';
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
            $line = Shape::PIPE . implode(Shape::PIPE, $segments) . Shape::PIPE;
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
