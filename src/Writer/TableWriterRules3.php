<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Generator;
use MarkupCarve\Carve\Ast\Generated\TableCell;
use MarkupCarve\Carve\Ast\Generated\TableRow;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\TableBuilder;

/**
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
trait TableWriterRules3
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\NodeType>
     */
    private const KINDS_CODE_MATH_LITERAL_INLINE_RAW_INLINE = [
        NodeType::Code,
        NodeType::Math,
        NodeType::LiteralInline,
        NodeType::RawInline,
    ];

    /**
     * C2-B-169: a backtick of a quoted title can pair with one in a later cell, so a written line splits otherwise.
     *
     * @param array<array<string>> $lines
     */
    private static function splitsOtherwise(array $lines): bool
    {
        foreach ($lines as $segments) {
            $line = '|' . implode('|', $segments) . '|';
            if (str_contains($line, '`') && count(TableBuilder::split($line, 0, strlen($line))['seps'] ?? []) !== count($segments)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a link or image of the row has a title with a backtick.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node
     */
    private function titleTicks(Node|array $node): bool
    {
        if (str_contains($this->w->read->string($node, 'tooltip') ?? '', '`')) {
            return true;
        }
        foreach ($this->w->read->childList($node) as $child) {
            if ($this->titleTicks($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-B-169: a bare backtick run of one cell can pair with a run of a later cell of its line and hide the pipes
     * between them. The cells of a row that hold a backtick, up to two.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $row
     */
    private function tickedCells(Node|array $row): int
    {
        $count = 0;
        foreach ($this->w->read->childList($row) as $cell) {
            if ($this->holdsTick($cell) && ++$count >= 2) {
                break;
            }
        }

        return $count;
    }

    /**
     * Whether each of `$cells` holds text only, with no sigil glued before a backtick, and no cell of the row has a
     * backtick glued behind a span (C2-W-125 case six): where the opener of the span is such a run, the round reports
     * its backtick kind; anything else is left to the rounds.
     *
     * The cell behind the hidden pipe starts with a letter, a digit or a backtick of its text: a span or punctuation
     * there is compared again in the round, which can ask for more.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $row
     * @param string $path
     * @param array<int, string> $cells The first character written behind the hidden pipe, by cell.
     */
    private function plainTicks(Node|array $row, string $path, array $cells): bool
    {
        $nodes = [];
        foreach ($this->spans->rows[$path] ?? $this->rowCells($row, $path) as [$cell]) {
            $nodes[] = $cell;
        }
        foreach ($cells as $at => $char) {
            $next = $this->cellInlines($nodes[$at + 1] ?? null)[0] ?? null;
            $text = $this->w->read->is($next, NodeType::Text);
            if (!ctype_alnum($char) && !($char === '`' && $text)) {
                return false;
            }
        }
        foreach ($nodes as $index => $cell) {
            if (RepairPlanner::gluedTicks($this->w->read, $cell) !== [] || (isset($cells[$index]) && !$this->plainText($cell))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether the cell is one paragraph of text with no sigil glued before a backtick.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $cell
     */
    private function plainText(Node|array $cell): bool
    {
        if (count($this->w->read->childList($cell)) !== 1) {
            return false;
        }
        foreach ($this->cellInlines($cell) as $child) {
            $value = $this->w->read->is($child, NodeType::Text) ? $this->w->read->string($child, 'value') : null;
            if ($value === null || preg_match('/[!$]`/', $value) === 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * The inline nodes of the first block of a cell.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed>|null $cell
     *
     * @return array<int, array<mixed>|\MarkupCarve\Carve\Ast\Node>
     */
    private function cellInlines(Node|array|null $cell): array
    {
        return $this->w->read->childList($this->w->read->childList($cell)[0] ?? null);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $node
     */
    private function holdsTick(Node|array $node): bool
    {
        if ($this->w->read->isAny($node, self::KINDS_CODE_MATH_LITERAL_INLINE_RAW_INLINE)) {
            return true;
        }
        if (str_contains($this->w->read->value($node), '`')) {
            return true;
        }
        foreach ($this->w->read->childList($node) as $child) {
            if ($this->holdsTick($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $row
     * @param string $path
     *
     * @return \Generator<int, array{0: \MarkupCarve\Carve\Ast\Node|array<mixed>, 1: string}> Each cell and its path.
     */
    private function rowCells(Node|array $row, string $path): Generator
    {
        foreach ($this->w->read->childList($row) as $at => $cell) {
            yield [$cell, $path . '/children/' . $at];
        }
    }

    /**
     * C2-W-065, C2-W-098: a row attribute glued to the closing pipe.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $row
     * @param string $path
     *
     * @return string
     */
    private function rowAttributes(Node|array $row, string $path): string
    {
        return BraceBlock::of($row);
    }

    /**
     * The prefix and the content lines of a cell (C2-W-062, C2-W-063).
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $cell
     * @param string $path
     * @param bool $head
     * @param bool $bodyHeader
     * @param int $below The continuation rows recorded for the cell's row.
     * @param int $covers The columns the cell covers in the written row.
     *
     * @return array{0: string, 1: array<int, array<int, string>>}
     */
    private function cell(Node|array $cell, string $path, bool $head, bool $bodyHeader, int $below, int $covers): array
    {
        if ($this->w->read->span($cell) !== null) {
            return $this->mark($cell, $path, $head, $bodyHeader);
        }
        $header = !$bodyHeader && $this->w->read->header($cell) ? '=' : '';
        $this->unspellable($cell, $path);
        $prefix = $header . BraceBlock::of($cell, ['mark' => $this->alignmentMark($cell), 'pipes' => true]);
        $blocks = $this->w->read->childList($cell);
        $lines = $this->registerWraps($path, $below, $cell, $covers);
        $content = $this->content($blocks, $path, $this->tickedRow);
        $visibleContent = $this->w->repairTrace?->decode($content)['source'] ?? $content;
        $this->loseLeadingBlank($visibleContent, $blocks, $path);

        $inlines = $this->w->read->childList($blocks[0] ?? null);
        $terminalHardBreak = $this->w->read->is(end($inlines) ?: null, NodeType::HardBreak);

        return [$prefix, $this->escapedLead($this->fragments($content, $lines, $path, $terminalHardBreak, $blocks))];
    }

    /**
     * C2-W-063, C2-B-184: a cell whose first line holds only a span mark is written with an escape, since span marks
     * are read from the first line of the row.
     *
     * @param array<int, array<int, string>> $fragments
     *
     * @return array<int, array<int, string>>
     */
    private function escapedLead(array $fragments): array
    {
        $lead = $fragments[0][0] ?? '';
        $visible = $this->w->repairTrace?->decode($lead)['source'] ?? $lead;
        if ($visible === '^' || $visible === '<') {
            $fragments[0][0] = '\\' . $lead;
        }

        return $fragments;
    }

    /**
     * C2-B-171, C2-W-117: the padding of a pipe cell is trimmed, so a space or a tab that starts its content is lost
     * by the text that holds it.
     *
     * @param string $content
     * @param array<int, array<mixed>|\MarkupCarve\Carve\Ast\Node> $blocks
     * @param string $path
     *
     * @return void
     */
    private function loseLeadingBlank(string $content, array $blocks, string $path): void
    {
        if ($content === '' || ($content[0] !== ' ' && $content[0] !== "\t")) {
            return;
        }
        foreach ($this->w->read->childList($blocks[0] ?? null) as $at => $inline) {
            if (!$this->w->read->is($inline, NodeType::Text)) {
                break;
            }
            if ($this->w->read->value($inline) !== '') {
                $this->w->lose($path . '/children/0/children/' . $at, 'text', 'value');

                return;
            }
        }
        $this->w->lose($path, 'table_cell', 'children');
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $cell
     */
    private function alignmentMark(Node|array $cell): string
    {
        $align = self::ALIGN_MARKS[$this->w->read->align($cell) ?? ''] ?? '';
        $valign = self::VALIGN_MARKS[$this->w->read->valign($cell) ?? ''] ?? '';

        return $valign === '' ? $align : ($align === '' ? '?' : $align) . $valign;
    }

    /**
     * C2-L-036: what the delimited form of a table without rows cannot hold: a head, a foot, a comment, the attributes
     * of a body and what a body holds.
     *
     * @param array<mixed> $node
     * @param string $path
     *
     * @return void
     */
    private function loseEmptyGroups(Node|array $node, string $path): void
    {
        foreach ($this->w->read->childList($node) as $g => $group) {
            $at = $path . '/children/' . $g;
            if (!$this->w->read->is($group, NodeType::TableBody)) {
                $this->w->lose($at, Kinds::name($group), null);

                continue;
            }
            $this->loseGroupFields($group, $at);
            foreach ($this->w->read->childList($group) as $e => $entry) {
                $this->w->lose($at . '/children/' . $e, Kinds::name($entry), null);
            }
        }
    }

    /**
     * C2-W-063: a mark is written bare, with the header mark in the head only.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $cell
     * @param string $path
     * @param bool $head
     * @param bool $bodyHeader
     *
     * @return array{0: string, 1: array<int, array<int, string>>}
     */
    private function mark(Node|array $cell, string $path, bool $head, bool $bodyHeader): array
    {
        $this->markLoss($cell, $path, isset($this->blocked[$path]) ? $head || $bodyHeader : null);

        return [$head ? '=' : '', [[$this->w->read->span($cell) === 'colspan' ? '<' : '^']]];
    }

    /**
     * C2-W-063, C2-A-092: a mark cell reads back with `header` false, no children and no other field, so the first
     * field that differs from that is lost. One entry per cell, as the carve-js read-back comparison reports it.
     *
     * A mark that joins nothing reads back as a text cell (C2-B-173), a header cell where its row reads as one, so its
     * `header` or else its `span` differs, the first in node order.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $cell
     * @param string $path
     * @param bool|null $blockedHeader The header of the read-back cell of a mark that joins nothing, else null.
     *
     * @return void
     */
    private function markLoss(Node|array $cell, string $path, ?bool $blockedHeader): void
    {
        if ($blockedHeader !== null) {
            $field = $this->w->read->header($cell) !== $blockedHeader ? 'header' : 'span';
            $this->w->lose($path, 'table_cell', $field);
        }
        $lost = $blockedHeader === null ? $this->markField($cell) : null;
        if ($lost !== null) {
            $this->w->lose($path, 'table_cell', $lost);
        }
        foreach ($this->w->read->childList($cell) as $at => $block) {
            $this->w->lose($path . '/children/' . $at, Kinds::name($block), null);
        }
    }

    /**
     * The first field of a mark cell, in node order, that its read-back does not keep: a mark reads back with `header`
     * false, no children and no other field (C2-A-092).
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $cell
     */
    private function markField(Node|array $cell): ?string
    {
        foreach ($this->w->read->fieldNames($cell) as $field) {
            $kept = match ($field) {
                'type', 'pos', 'span', 'children' => true,
                'header' => !$this->w->read->header($cell),
                default => false,
            };
            if (!$kept) {
                return $field;
            }
        }

        return null;
    }

    /**
     * The mark cells of one group that join nothing, by the rule the reader applies to the written marks (C2-B-172): a
     * `<` needs a cell of one row that ends at its left, a `^` a cell of one column that ends above it, in the group.
     *
     * @param array<mixed> $items
     * @param string $path
     *
     * @return array<string, true>
     */
    private function blockedMarks(array $items, string $path): array
    {
        if (!$this->hasMarks($items, $path)) {
            return [];
        }
        $rows = [];
        foreach ($items as $at => $item) {
            if (($item instanceof Node || is_array($item)) && $this->w->read->is($item, NodeType::TableRow)) {
                $rows[$path . '/children/' . $at] = $item;
            }
        }
        // The covering cells by number: their first row and column and their spans, so a wide table stays small.
        $cover = ['row' => [], 'col' => [], 'colspan' => [], 'rowspan' => []];
        $blocked = [];
        $previous = [];
        $r = 0;
        foreach ($rows as $rowPath => $row) {
            $current = [];
            $c = 0;
            foreach ($this->spans->rows[$rowPath] ?? $this->rowCells($row, (string)$rowPath) as [$cell, $cellPath]) {
                $span = $this->w->read->span($cell);
                $target = self::markTarget($span, $cover, [$previous, $current], [$r, $c]);
                if ($target === null) {
                    if ($span !== null) {
                        $blocked[$cellPath] = true;
                    }
                    $target = count($cover['row']);
                    $cover['row'][] = $r;
                    $cover['col'][] = $c;
                    $cover['colspan'][] = 1;
                    $cover['rowspan'][] = 1;
                } else {
                    $cover[$span === 'colspan' ? 'colspan' : 'rowspan'][$target]++;
                }
                $current[$c] = $target;
                $c++;
            }
            $previous = $current;
            $r++;
        }

        return $blocked;
    }

    /**
     * Whether a row of the group has a mark cell, the marks C2-W-145 adds included.
     *
     * @param array<mixed> $items
     * @param string $path
     *
     * @return bool
     */
    private function hasMarks(array $items, string $path): bool
    {
        foreach ($items as $at => $item) {
            if ($this->spans === null && $item instanceof TableRow) {
                foreach ($item->children as $cell) {
                    if ($cell instanceof TableCell && $cell->span !== null) {
                        return true;
                    }
                }

                continue;
            }
            if (!($item instanceof Node || is_array($item)) || !$this->w->read->is($item, NodeType::TableRow)) {
                continue;
            }
            $marked = $this->spans->rows[$path . '/children/' . $at] ?? null;
            foreach ($marked === null ? $this->w->read->childList($item) : array_column($marked, 0) as $cell) {
                if ($this->w->read->span($cell) !== null) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The covering cell a mark at row `$r` and column `$c` joins, as TableBuilder::spanTarget() reads it, or null.
     *
     * @param string|null $span
     * @param array{row: array<int>, col: array<int>, colspan: array<int>, rowspan: array<int>} $cover
     * @param array{0: array<int, int>, 1: array<int, int>} $lines The covering cell of each column of the row above
     *   and of this row so far.
     * @param array{0: int, 1: int} $at
     *
     * @return int|null
     */
    private static function markTarget(?string $span, array $cover, array $lines, array $at): ?int
    {
        [$r, $c] = $at;
        if ($span === 'colspan') {
            $left = $lines[1][$c - 1] ?? null;

            return $left !== null && $cover['rowspan'][$left] === 1 && $cover['col'][$left] + $cover['colspan'][$left] === $c
                ? $left : null;
        }
        if ($span !== 'rowspan') {
            return null;
        }
        $above = $lines[0][$c] ?? null;

        return $above !== null && $cover['colspan'][$above] === 1 && $cover['row'][$above] + $cover['rowspan'][$above] === $r
            ? $above : null;
    }

    /**
     * C2-W-011: the cell fields no source spells.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<mixed> $cell
     * @param string $path
     *
     * @return void
     */
    private function unspellable(Node|array $cell, string $path): void
    {
        foreach (['scope', 'headerIds'] as $field) {
            if ($this->w->read->has($cell, $field)) {
                $this->w->lose($path, 'table_cell', $field);
            }
        }
        if ($this->w->read->valign($cell) === 'baseline') {
            $this->w->lose($path, 'table_cell', 'valign');
        }
    }

    /**
     * The content of a cell, whose only block is a cell paragraph (`FlatSlots`).
     *
     * @param array<mixed> $blocks
     * @param string $path
     * @param bool $kind
     *
     * @return string
     */
    private function content(array $blocks, string $path, bool $kind): string
    {
        $block = $blocks[0] ?? null;
        if (!$block instanceof Node && !is_array($block)) {
            return '';
        }
        $inlines = $this->w->read->childList($block);
        $c = new Context();
        $c->writerState = $this->w;
        $c->inCell = true;
        $c->tickedTitles = $this->tickedTitles;
        $c->cellKind = $kind;
        $c->blockLines = false;
        $c->counts = Inline::counts($inlines);
        $outer = $this->w->takeSmartRun();
        $content = $this->inline->content($inlines, $path . '/children/0/children', $c, -1);
        if (Inline::endsInLoneEmptyText($inlines)) {
            $this->w->lose($path . '/children/0', 'cell_paragraph', null);
        }
        if ($this->w->takeSmartRun()) {
            SmartReadBack::leafReadBack($this->w, $inlines, $content, $path . '/children/0', 'cell');
        }
        $this->w->smartRun = $outer;

        return $content;
    }

    /**
     * The fragments of a cell by continuation line (C2-L-020); without wraps a line break has no spelling (C2-W-067).
     *
     * @param string $content
     * @param array<array{0: int, 1: int}> $lines The continuation line and the covered column of each wrap.
     * @param string $path
     * @param bool $terminalHardBreak
     * @param array<mixed> $blocks
     *
     * @return array<int, array<int, string>> By line and covered column.
     */
    private function fragments(string $content, array $lines, string $path, bool $terminalHardBreak, array $blocks): array
    {
        if ($lines !== []) {
            // C2-B-184: the fragments join column by column, so the content holds them by covered column, then line.
            usort($lines, static fn (array $x, array $y): int => [$x[1], $x[0]] <=> [$y[1], $y[0]]);
            $fragments = [];
            $first = $blocks[0] ?? null;
            $lone = ($first instanceof Node || is_array($first)) && count($this->w->read->childList($first)) === 1;
            foreach (explode("\n", $this->breaksInFragments($content, $terminalHardBreak, $lone)) as $k => $fragment) {
                [$line, $col] = $k === 0 ? [0, 0] : ($lines[$k - 1] ?? [$k, 0]);
                $fragments[$line][$col] = $fragment;
            }

            return $fragments;
        }
        if (str_contains($content, "\n")) {
            if (!$terminalHardBreak || !str_ends_with($content, "\\\n") || substr_count($content, "\n") !== 1) {
                $this->loseLineFeed($blocks, $path);
            }
            $content = str_replace("\n", ' ', $content);
        }

        return [[$content]];
    }

    /**
     * C2-I-102: a hard break ends the line of its fragment, so the line break of the wrap behind it adds no line, and a
     * hard break that ends the cell is its backslash before the closing pad (C2-W-067). A cell holding only a hard break
     * has no first line to break from, so it is written joined.
     *
     * @param string $content
     * @param bool $terminalHardBreak
     * @param bool $lone Whether the hard break is the cell's only inline.
     *
     * @return string
     */
    private function breaksInFragments(string $content, bool $terminalHardBreak, bool $lone): string
    {
        if ($terminalHardBreak && str_ends_with($content, "\\\n")) {
            $content = $lone ? '\\ ' : substr($content, 0, -1) . ' ';
        }

        return str_replace("\\\n\n", "\\\n", $content);
    }
}
