<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Generator;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Autolink;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\CriticComment;
use MarkupCarve\Carve\Ast\Node\Ruby;
use MarkupCarve\Carve\Ast\Node\SmallCaps;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text as ReadonlyText;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Block\TableBuilder;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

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
     * C2-B-169: whether a written line splits otherwise: at a pipe in a verbatim value, or as a backtick of a quoted title
     * pairs with one in a later cell.
     *
     * @param array<array<string>> $lines
     */
    private static function splitsOtherwise(array $lines): bool
    {
        foreach ($lines as $segments) {
            $line = Shape::PIPE . implode(Shape::PIPE, $segments) . Shape::PIPE;
            if (count(TableBuilder::split($line, 0, strlen($line))['seps'] ?? []) !== count($segments)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a link or image of the row has a title with a backtick.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    private function titleTicks(Node $node): bool
    {
        if (str_contains($this->w->read->string($node, 'tooltip') ?? '', Atom::TICK)) {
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
     * Whether a comment or an autolink of the row holds a pipe.
     */
    private function verbatimPipes(Node $node): bool
    {
        $value = match (true) {
            $node instanceof Comment, $node instanceof CriticComment => $node->value,
            $node instanceof Autolink => $node->href,
            default => '',
        };
        if (str_contains($value, Shape::PIPE)) {
            return true;
        }
        foreach ($this->w->read->childList($node) as $child) {
            if ($this->verbatimPipes($child)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The forms of a row that the line of its first form splits otherwise: the backticks of its titles escaped or not,
     * and which pipes of its verbatim values are, from the least to the most.
     *
     * @return list<array{bool, \MarkupCarve\Carve\Writer\ValuePipes}>
     */
    private function escapedForms(Node $row): array
    {
        $titles = $this->titleTicks($row);
        $forms = $titles ? [[true, ValuePipes::Bare]] : [];
        if (!$this->verbatimPipes($row)) {
            return $forms;
        }

        // Where no form keeps the row, the one with fewer backslashes stands.
        return [...$forms, [$titles, ValuePipes::Splitting], [$titles, ValuePipes::All], [$titles, ValuePipes::Splitting]];
    }

    /**
     * C2-B-169: a bare backtick run of one cell can pair with a run of a later cell of its line and hide the pipes
     * between them. The cells of a row that hold a backtick, up to two.
     *
     * @param \MarkupCarve\Carve\Ast\Node $row
     */
    private function tickedCells(Node $row): int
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
     * @param \MarkupCarve\Carve\Ast\Node $row
     * @param string $path
     * @param array<int, string> $cells The first character written behind the hidden pipe, by cell.
     */
    private function plainTicks(Node $row, string $path, array $cells): bool
    {
        $nodes = [];
        foreach ($this->spans->rows[$path] ?? $this->rowCells($row, $path) as [$cell]) {
            $nodes[] = $cell;
        }
        foreach ($cells as $at => $char) {
            $next = $this->cellInlines($nodes[$at + 1] ?? null)[0] ?? null;
            $text = $next instanceof ReadonlyText;
            if (!ctype_alnum($char) && !($char === Atom::TICK && $text)) {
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
     * @param \MarkupCarve\Carve\Ast\Node $cell
     */
    private function plainText(Node $cell): bool
    {
        if (count($this->w->read->childList($cell)) !== 1) {
            return false;
        }
        foreach ($this->cellInlines($cell) as $child) {
            $value = $child instanceof ReadonlyText ? $this->w->read->string($child, 'value') : null;
            if ($value === null || preg_match('/[!$]`/', $value) === 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * The inline nodes of the first block of a cell.
     *
     * @param \MarkupCarve\Carve\Ast\Node|null $cell
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>
     */
    private function cellInlines(?Node $cell): array
    {
        return $this->w->read->childList($this->w->read->childList($cell)[0] ?? null);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     */
    private function holdsTick(Node $node): bool
    {
        if ($this->w->read->isAny($node, self::KINDS_CODE_MATH_LITERAL_INLINE_RAW_INLINE)) {
            return true;
        }
        if (str_contains($this->w->read->value($node), Atom::TICK)) {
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
     * @param \MarkupCarve\Carve\Ast\Node $row
     * @param string $path
     *
     * @return \Generator<int, array{0: \MarkupCarve\Carve\Ast\Node, 1: string}> Each cell and its path.
     */
    private function rowCells(Node $row, string $path): Generator
    {
        foreach ($this->w->read->childList($row) as $at => $cell) {
            yield [$cell, $path . '/children/' . $at];
        }
    }

    /**
     * C2-W-065, C2-W-098: a row attribute glued to the closing pipe.
     *
     * @param \MarkupCarve\Carve\Ast\Node $row
     * @param string $path
     *
     * @return string
     */
    private function rowAttributes(Node $row, string $path): string
    {
        return BraceBlock::of($row);
    }

    /**
     * The prefix and the content lines of a cell (C2-W-062, C2-W-063).
     *
     * @param \MarkupCarve\Carve\Ast\Node $cell
     * @param string $path
     * @param bool $head
     * @param bool $bodyHeader
     * @param int $below The continuation rows recorded for the cell's row.
     * @param int $covers The columns the cell covers in the written row.
     *
     * @return array{0: string, 1: array<int, array<int, string>>}
     */
    private function cell(Node $cell, string $path, bool $head, bool $bodyHeader, int $below, int $covers): array
    {
        if ($this->w->read->span($cell) !== null) {
            return $this->mark($cell, $path, $head, $bodyHeader);
        }
        $header = !$bodyHeader && $this->w->read->header($cell) ? Shape::HEADER : '';
        $this->unspellable($cell, $path);
        $prefix = $header . BraceBlock::of($cell, ['mark' => $this->alignmentMark($cell), 'pipes' => true]);
        $blocks = $this->w->read->childList($cell);
        $lines = $this->registerWraps($path, $below, $cell, $covers);
        $content = $this->content($blocks, $path, $this->tickedRow);
        $visibleContent = $this->w->repairTrace?->decode($content)['source'] ?? $content;
        $this->loseLeadingBlank($visibleContent, $blocks, $path);

        // Without a line feed, a backslash or a comment the cell holds no break.
        if (strpbrk($content, "\n\\%") === false) {
            return [$prefix, $this->escapedLead([[$content]])];
        }
        $block = $blocks[0] ?? null;
        $written = new CellLines($this->w->read, $this->w);
        if ($block !== null) {
            $written->lose($block, $path . '/children/0');
        }

        return [$prefix, $this->escapedLead($written->fragments($content, $lines, $block, $path . '/children/0'))];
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
        // The space of a break in front of the mark is trimmed as padding.
        if (in_array(ltrim($visible, " \t"), [Shape::ROWSPAN, Shape::COLSPAN], true)) {
            $fragments[0][0] = substr_replace($lead, '\\', strspn($lead, " \t"), 0);
        }

        return $fragments;
    }

    /**
     * C2-B-171, C2-W-117: the padding of a pipe cell is trimmed, so a space or a tab that starts its content is lost
     * by the text that holds it.
     *
     * @param string $content
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $blocks
     * @param string $path
     *
     * @return void
     */
    private function loseLeadingBlank(string $content, array $blocks, string $path): void
    {
        if ($content === '' || ($content[0] !== ' ' && $content[0] !== "\t")) {
            return;
        }
        $text = $this->leadingText($this->w->read->childList($blocks[0] ?? null), $path . '/children/0/children');
        if ($text === '') {
            return;
        }
        if (is_string($text)) {
            $this->w->lose($text, 'text', 'value');

            return;
        }
        $this->w->lose($path, 'table_cell', 'children');
    }

    /**
     * The path of the text that starts the written content of `$nodes`, in small caps and ruby bases too, which are written
     * as their content; '' where `LostLines` reported the blank. False where another node starts it, null where nothing does.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     * @param string $path
     */
    private function leadingText(array $nodes, string $path): string|false|null
    {
        foreach ($nodes as $at => $node) {
            $here = $path . '/' . $at;
            $found = match (true) {
                $this->w->text->blankBefore($node) !== '' => '',
                $node instanceof ReadonlyText => $this->w->read->value($node) === '' ? null : $here,
                $node instanceof SmallCaps => $this->leadingText($this->w->read->childList($node), $here . '/children'),
                $node instanceof Ruby => $this->leadingText(
                    $this->w->read->nodes($node->pairs[0] ?? null, 'base') ?? [],
                    $here . '/pairs/0/base',
                ) ?? false,
                default => false,
            };
            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $cell
     */
    private function alignmentMark(Node $cell): string
    {
        $align = Shape::ALIGN[$this->w->read->align($cell) ?? ''] ?? '';
        $valign = Shape::VALIGN[$this->w->read->valign($cell) ?? ''] ?? '';

        return $valign === '' ? $align : ($align === '' ? Shape::NO_ALIGNMENT : $align) . $valign;
    }

    /**
     * C2-L-036: what the delimited form of a table without rows cannot hold: a head, a foot, a comment, the attributes
     * of a body and what a body holds.
     *
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     *
     * @return void
     */
    private function loseEmptyGroups(Node $node, string $path): void
    {
        foreach ($this->w->read->childList($node) as $g => $group) {
            $at = $path . '/children/' . $g;
            if (!$group instanceof TableBody) {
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
     * @param \MarkupCarve\Carve\Ast\Node $cell
     * @param string $path
     * @param bool $head
     * @param bool $bodyHeader
     *
     * @return array{0: string, 1: array<int, array<int, string>>}
     */
    private function mark(Node $cell, string $path, bool $head, bool $bodyHeader): array
    {
        $this->markLoss($cell, $path, isset($this->blocked[$path]) ? $head || $bodyHeader : null);

        return [$head ? Shape::HEADER : '', [[$this->w->read->span($cell) === 'colspan' ? Shape::COLSPAN : Shape::ROWSPAN]]];
    }

    /**
     * C2-W-063, C2-A-092: a mark cell reads back with `header` false, no children and no other field, so the first
     * field that differs from that is lost. One entry per cell, as the carve-js read-back comparison reports it.
     *
     * A mark that joins nothing reads back as a text cell (C2-B-173), a header cell where its row reads as one, so its
     * `header` or else its `span` differs, the first in node order.
     *
     * @param \MarkupCarve\Carve\Ast\Node $cell
     * @param string $path
     * @param bool|null $blockedHeader The header of the read-back cell of a mark that joins nothing, else null.
     *
     * @return void
     */
    private function markLoss(Node $cell, string $path, ?bool $blockedHeader): void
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
     * @param \MarkupCarve\Carve\Ast\Node $cell
     */
    private function markField(Node $cell): ?string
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
            if ($item instanceof Node && $item instanceof TableRow) {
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
            $wide = null;
            $wideEnd = 0;
            $cells = $this->spans->rows[$rowPath] ?? iterator_to_array($this->rowCells($row, (string)$rowPath), false);
            foreach ($cells as [$cell, $cellPath]) {
                $span = $this->w->read->span($cell);
                if ($wide !== null && $c < $wideEnd) {
                    $current[$c++] = $wide;

                    continue;
                }
                $target = self::markTarget($span, $cover, [$previous, $current], [$r, $c]);
                if ($target !== null && $span === 'rowspan' && $cover['colspan'][$target] > 1) {
                    // C2-B-172: below a wider cell, the run behind the `^` has to cover exactly the other columns.
                    $wideEnd = $c + $cover['colspan'][$target];
                    $wide = $target = $c + 1 + $this->runBehind($cells, $c) === $wideEnd ? $target : null;
                }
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
            if (!$item instanceof Node || !$item instanceof TableRow) {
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
     * The covering cell a mark at row `$r` and column `$c` joins, as TypedTableSpans reads it, or null.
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

        return $above !== null && $cover['col'][$above] === $c && $cover['row'][$above] + $cover['rowspan'][$above] === $r
            ? $above : null;
    }

    /**
     * The number of `<` cells directly behind a cell.
     *
     * @param array<array{0: \MarkupCarve\Carve\Ast\Node, 1: string}> $cells
     * @param int $at
     */
    private function runBehind(array $cells, int $at): int
    {
        $run = 0;
        while ($this->w->read->span($cells[$at + 1 + $run][0] ?? null) === 'colspan') {
            $run++;
        }

        return $run;
    }

    /**
     * C2-W-011: the cell fields no source spells.
     *
     * @param \MarkupCarve\Carve\Ast\Node $cell
     * @param string $path
     *
     * @return void
     */
    private function unspellable(Node $cell, string $path): void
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
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $blocks
     * @param string $path
     * @param bool $kind
     *
     * @return string
     */
    private function content(array $blocks, string $path, bool $kind): string
    {
        $block = $blocks[0] ?? null;
        if (!$block instanceof Node) {
            return '';
        }
        $inlines = $this->w->read->childList($block);
        $c = new Context();
        $c->writerState = $this->w;
        $c->inCell = true;
        $c->tickedTitles = $this->tickedTitles;
        $c->valuePipes = $this->valuePipes;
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
}
