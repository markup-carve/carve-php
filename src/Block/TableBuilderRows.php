<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Node;
use function count;
use function in_array;
use function strlen;

/**
 * A cohesive part of the table builder.
 *
 * @internal
 */
trait TableBuilderRows
{
    /**
     * C2-B-182: the alignment mark comes first in the brace block of a cell prefix.
     *
     * @param string $s
     * @param int $k
     * @param int $end
     * @param \MarkupCarve\Carve\Block\TableCell $cell
     * @param bool $first
     *
     * @return int
     */
    private static function cellBrace(string $s, int $k, int $end, TableCell $cell, bool $first): int
    {
        $from = $k + 1;
        $align = null;
        $valign = null;
        if ($first && $from < $end && isset(Tables::ALIGNMENT_MARKS[$s[$from]])) {
            $horizontal = $s[$from];
            $vertical = $s[$from + 1] ?? '';
            $verticalMarks = ['^' => 'top', 'v' => 'bottom', '~' => 'middle'];
            if ($horizontal !== '?' || isset($verticalMarks[$vertical])) {
                $align = $horizontal === '?' ? null : Tables::ALIGNMENT_MARKS[$horizontal];
                $from++;
                if (isset($verticalMarks[$vertical])) {
                    $valign = $verticalMarks[$vertical];
                    $from++;
                }
            }
        }
        $attrs = new Attrs();
        $allowEmpty = $align !== null || $valign !== null;
        if ($from === $k + 1) {
            $next = AttributeParser::readRun($s, $k, $end, $attrs);
        } else {
            $synthetic = '{' . substr($s, $from, $end - $from);
            $read = AttributeParser::read($synthetic, 0, strlen($synthetic), $attrs, $allowEmpty);
            $next = $read < 0 ? -1 : $from + $read - 1;
        }
        if ($next < 0) {
            return $k;
        }
        if ($align !== null) {
            $cell->align = $align;
        }
        if ($valign !== null) {
            $cell->valign = $valign;
        }
        if (!$attrs->isEmpty()) {
            $cell->attrs ??= new Attrs();
            $cell->attrs->merge($attrs);
        }

        return $next;
    }

    /**
     * Splits a continuation row into fragment content spans (C2-B-175, C2-B-185).
     *
     * @param string $s
     * @param int $j
     * @param array<int> $seps
     *
     * @return array<int>
     */
    public static function fragments(string $s, int $j, array $seps): array
    {
        $out = [];
        $start = $j + 1;
        foreach ($seps as $sep) {
            $k = $start + strspn($s, " \t", $start, $sep - $start);
            $out[] = $k;
            $out[] = LineShapes::trimEnd($s, $k, $sep);
            $start = $sep + 1;
        }

        return $out;
    }

    /**
     * Makes the table node of a pipe table frame.
     *
     * @param \MarkupCarve\Carve\Block\Frame $f
     *
     * @return \MarkupCarve\Carve\Node
     */
    public static function pipe(Frame $f): Node
    {
        $rows = [];
        foreach ($f->rows as $item) {
            if ($item->isRow) {
                $rows[] = $item;
            }
        }
        $declared = self::count($f->attrs, 'header-rows');
        $foot = self::count($f->attrs, 'footer-rows');
        $spans = new TypedTableSpans();
        $spans->configure($rows, $declared, $foot, self::bodyPlan($f->attrs, 0) === []);
        $head = $spans->headRows();
        $plan = self::bodyPlan($f->attrs, $spans->footStart() - $head);
        $spans->prepare($rows, self::bodyStarts($plan, $head));
        // It holds the cells of the last row, which a wide table needs the memory of.
        unset($spans);
        $width = 0;
        $rowNodes = [];
        foreach ($rows as $row) {
            $width = max($width, count($row->cells));
            $rowNodes[] = self::rowNode($row, $row->cells);
            $row->cells = [];
        }
        $table = Node::span(NodeType::Table, $f->start, $f->end);
        $table->layout['sourceFormat'] = 'pipe';
        $attrs = $f->attrs;
        $table->f['columns'] = self::columns($width, $attrs);
        $table->children = self::partitionBodies(self::groups($f->rows, $rowNodes, $head, $foot), $plan);
        if ($attrs !== null) {
            self::consumeKeys($attrs, $plan);
            $attrs->applyTo($table);
        }

        return $table;
    }

    /**
     * @param \MarkupCarve\Carve\Block\TableItem $row
     * @param array<int, \MarkupCarve\Carve\Block\TableCell> $cells
     *
     * @return \MarkupCarve\Carve\Node
     */
    private static function rowNode(TableItem $row, array $cells): Node
    {
        // C2-A-158: a row that a continuation row joined carries no position.
        $node = $row->cont !== [] ? Node::of(NodeType::TableRow, []) : Node::span(NodeType::TableRow, $row->start, $row->end);
        if ($row->cont !== []) {
            // C2-L-013, C2-L-019: the range from the row to its last continuation row.
            $node->layout['continuationLines'] = count($row->cont);
            $node->layout['startOffset'] = $row->start;
            $node->layout['endOffset'] = max($row->end, $row->continuationEnd);
        }
        $node->children = [];
        foreach ($cells as $cell) {
            $node->children[] = self::cellNode($cell);
        }
        $row->attrs?->applyTo($node);

        return $node;
    }

    /**
     * @param \MarkupCarve\Carve\Block\TableCell $cell
     *
     * @return \MarkupCarve\Carve\Node
     */
    private static function cellNode(TableCell $cell): Node
    {
        if ($cell->span !== '') {
            // C2-A-158: a cell that holds a span mark spans the text between its pipes.
            $node = Node::span(NodeType::TableCell, $cell->start, $cell->end);
            $node->children = [];
            $node->f['header'] = false;
            $node->f['span'] = $cell->span;

            return $node;
        }
        $bare = $cell->joined || $cell->start < 0 || $cell->end < $cell->start;
        $node = $bare ? Node::of(NodeType::TableCell) : Node::span(NodeType::TableCell, $cell->start, $cell->end);
        $node->f = ['header' => $cell->header];
        if ($cell->colspan > 1) {
            $node->f['colspan'] = $cell->colspan;
        }
        if ($cell->rowspan > 1) {
            $node->f['rowspan'] = $cell->rowspan;
        }
        if ($cell->align !== null) {
            $node->f['align'] = $cell->align;
        }
        if ($cell->valign !== null) {
            $node->f['valign'] = $cell->valign;
        }
        $lines = $cell->lines;
        $para = $cell->joined || $lines === []
            ? Node::of(NodeType::CellParagraph)
            : Node::span(NodeType::CellParagraph, $lines[0], $lines[1]);
        $para->lines = $lines;
        if ($cell->joined) {
            $para->layout['wrapAt'] = $cell->wrapAt;
            $para->layout['spansRows'] = $cell->rowspan > 1;
            $para->layout['spansCols'] = $cell->colspan > 1;
            // C2-L-013: the range of a joined cell, from its own row to the end of the fragment that ends last in the source.
            $node->layout['startOffset'] = $cell->start;
            $node->layout['contentEnd'] = $lines === [] ? $cell->end : max($lines);
        }
        $node->children = [$para];
        $cell->attrs?->applyTo($node);

        return $node;
    }

    /**
     * C2-B-211, C2-B-212, C2-B-220: the columns with their authored alignment and width.
     *
     * @param int $width
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    private static function columns(int $width, ?Attrs $attrs): array
    {
        $aligns = $attrs?->exact('aligns');
        $valigns = $attrs?->exact('valigns');
        $widths = $attrs?->exact('widths');
        $alignList = self::validList($aligns, false) ? explode(',', (string)$aligns) : [];
        $valignList = self::validValigns($valigns) ? explode(',', (string)$valigns) : [];
        $widthList = self::validList($widths, true) ? explode(',', (string)$widths) : [];
        $columns = [];
        for ($c = 0; $c < $width; $c++) {
            $col = Node::of(NodeType::TableColumn);
            $a = trim($alignList[$c] ?? '', " \t");
            if ($a === 'left' || $a === 'right' || $a === 'center') {
                $col->f['align'] = $a;
            }
            $v = trim($valignList[$c] ?? '', " \t");
            if ($v === 'top' || $v === 'middle' || $v === 'bottom') {
                $col->f['valign'] = $v;
            }
            $w = trim($widthList[$c] ?? '', " \t");
            // C2-B-220: anchored, no nested repetition, linear; once per column of a table.
            if ($w !== '' && preg_match('/^[0-9]+(\.[0-9]+)?$/', $w) === 1 && (float)$w > 0 && (float)$w <= 100) {
                $col->f['width'] = (float)$w / 100;
            }
            $columns[] = $col;
        }

        return $columns;
    }

    /**
     * C2-B-211, C2-B-212: every list entry must be valid before any column changes.
     *
     * @param string|null $value
     * @param bool $width
     *
     * @return bool
     */
    public static function validList(?string $value, bool $width): bool
    {
        if ($value === null || $value === '') {
            return false;
        }
        foreach (explode(',', $value) as $entry) {
            $entry = trim($entry, " \t");
            if ($width) {
                // C2-B-220: anchored decimal entry, with no nested repetition.
                if (preg_match('/^[0-9]+(\.[0-9]+)?$/', $entry) !== 1 || (float)$entry <= 0 || (float)$entry > 100) {
                    return false;
                }
            } elseif ($entry !== 'left' && $entry !== 'right' && $entry !== 'center') {
                return false;
            }
        }

        return true;
    }

    public static function validValigns(?string $value): bool
    {
        if ($value === null || $value === '') {
            return false;
        }
        foreach (explode(',', $value) as $entry) {
            if (!in_array(trim($entry, " \t"), ['top', 'middle', 'bottom'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * C2-B-227: only valid and applicable keys are consumed.
     *
     * @param \MarkupCarve\Carve\Attrs $attrs
     * @param array<array{rows: int, headers: int, columns: int|null}>|null $plan
     *
     * @return void
     */
    private static function consumeKeys(Attrs $attrs, ?array $plan): void
    {
        foreach (['aligns', 'widths'] as $key) {
            if (self::validList($attrs->exact($key), $key === 'widths')) {
                $attrs->removeExact($key);
            }
        }
        if (self::validValigns($attrs->exact('valigns'))) {
            $attrs->removeExact('valigns');
        }
        if (self::count($attrs, 'footer-rows') !== null) {
            $attrs->removeExact('footer-rows');
        }
        if (self::count($attrs, 'header-rows') !== null) {
            $attrs->removeExact('header-rows');
        }
        if ($plan !== null) {
            foreach (['body-rows', 'body-header-rows', 'body-header-cols'] as $key) {
                $attrs->removeExact($key);
            }
        }
    }
}
