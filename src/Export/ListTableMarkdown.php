<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;

/**
 * A recognized list-table extension as the table node the Markdown writer already handles (carve#2392, ported from
 * carve-js `src/export/list-table.ts`).
 */
final class ListTableMarkdown
{
    /**
     * @var int
     */
    private const MAX_HEADER_COUNT = 10000;

    /**
     * @var array<string, true>
     */
    private const ALIGNS = ['left' => true, 'right' => true, 'center' => true];

    /**
     * @var array<string, string>
     */
    private const SPAN_MARKS = ['^' => 'rowspan', '<' => 'colspan'];

    /**
     * @var array<string, true>
     */
    private const FLAT_CONTAINERS = ['block_quote' => true, 'div' => true, 'section' => true];

    public static function asTable(Node $node): ?Node
    {
        if (PlainText::str($node->f['name'] ?? '') !== 'carve.listTable' || ($node->f['version'] ?? null) !== '1') {
            return null;
        }
        $grid = self::rowsOf($node);
        if ($grid === null) {
            return null;
        }
        [$rows, $width] = $grid;
        $aligns = explode(',', Exporter::attrValue($node->f['attrs'] ?? null, 'aligns') ?? '');
        $columns = [];
        for ($at = 0; $at < $width; $at++) {
            $column = new Node('table_column');
            $align = strtolower(trim($aligns[$at] ?? ''));
            if (isset(self::ALIGNS[$align])) {
                $column->f['align'] = $align;
            }
            $columns[] = $column;
        }
        $table = new Node('table', [new Node('table_body', $rows)]);
        $table->f['columns'] = $columns;
        $slots = is_array($node->f['slots'] ?? null) ? $node->f['slots'] : [];
        $title = PlainText::nodes($slots['caption'] ?? []);
        if ($title !== []) {
            $table->f['caption'] = new Node('caption', [new Node('paragraph', $title)]);
        }

        return $table;
    }

    /**
     * @return array{0: array<\MarkupCarve\Carve\Node>, 1: int}|null
     */
    private static function rowsOf(Node $node): ?array
    {
        $slots = is_array($node->f['slots'] ?? null) ? $node->f['slots'] : [];
        $outer = PlainText::nodes($slots['rows'] ?? [])[0] ?? null;
        if ($outer?->type !== 'list' || ($outer->children ?? []) === []) {
            return null;
        }
        $headRows = self::count($node, 'header-rows');
        $headCols = self::count($node, 'header-cols');
        $rows = [];
        $width = 0;
        foreach ($outer->children as $index => $row) {
            $inner = $row->children ?? [];
            if (count($inner) !== 1 || $inner[0]->type !== 'list' || ($inner[0]->children ?? []) === []) {
                return null;
            }
            $items = $inner[0]->children;
            $width = max($width, count($items));
            $rowHead = $index < $headRows || Exporter::attrValue($items[0]->f['attrs'] ?? null, 'header-row') !== null;
            $cells = [];
            foreach ($items as $column => $item) {
                $header = $rowHead || $column < $headCols || Exporter::attrValue($item->f['attrs'] ?? null, 'header') !== null;
                $cells[] = self::cell($item, $header);
            }
            $rows[] = new Node('table_row', $cells);
        }

        return [$rows, $width];
    }

    private static function count(Node $node, string $key): int
    {
        $written = Exporter::attrValue($node->f['attrs'] ?? null, $key);

        return $written !== null && preg_match('/^[0-9]+$/D', $written) === 1
            ? (int)min((float)$written, self::MAX_HEADER_COUNT) : 0;
    }

    private static function cell(Node $item, bool $header): Node
    {
        $mark = self::span($item);
        if ($mark !== null) {
            $cell = new Node('table_cell', []);
            $cell->f['header'] = false;
            $cell->f['span'] = $mark;

            return $cell;
        }
        $cell = new Node('table_cell', self::flatCell($item->children ?? []));
        $cell->f['header'] = $header;

        return $cell;
    }

    private static function span(Node $item): ?string
    {
        $children = $item->children ?? [];
        if (isset($item->f['attrs']) || count($children) !== 1 || $children[0]->type !== 'paragraph') {
            return null;
        }
        $inlines = $children[0]->children ?? [];
        if (count($inlines) !== 1 || $inlines[0]->type !== 'text') {
            return null;
        }

        return self::SPAN_MARKS[PlainText::str($inlines[0]->f['value'] ?? '')] ?? null;
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $children
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    private static function flatCell(array $children): array
    {
        $inlines = self::flatBlocks($children);

        return $inlines !== null && $inlines !== [] ? [new Node('cell_paragraph', $inlines)] : $children;
    }

    /**
     * @param array<\MarkupCarve\Carve\Node> $children
     *
     * @return array<\MarkupCarve\Carve\Node>|null
     */
    private static function flatBlocks(array $children): ?array
    {
        $inlines = [];
        foreach ($children as $child) {
            $part = self::flatBlock($child);
            if ($part === null) {
                return null;
            }
            if ($part === []) {
                continue;
            }
            if ($inlines !== []) {
                $inlines[] = self::space();
            }
            array_push($inlines, ...$part);
        }

        return $inlines;
    }

    /**
     * @return array<\MarkupCarve\Carve\Node>|null
     */
    private static function flatBlock(Node $block): ?array
    {
        if ($block->type === 'paragraph' || $block->type === 'heading') {
            return $block->children ?? [];
        }
        if ($block->type === 'code_block') {
            $text = new Node('text');
            $text->f['value'] = (string)preg_replace('/\r\n|\r|\n/', ' ', PlainText::str($block->f['value'] ?? ''));

            return [$text];
        }
        if ($block->type === 'list') {
            return self::flatList($block);
        }

        return isset(self::FLAT_CONTAINERS[$block->type]) ? self::flatBlocks($block->children ?? []) : null;
    }

    /**
     * @return array<\MarkupCarve\Carve\Node>|null
     */
    private static function flatList(Node $list): ?array
    {
        $out = [];
        foreach ($list->children ?? [] as $index => $item) {
            $part = self::flatBlocks($item->children ?? []);
            if ($part === null) {
                return null;
            }
            if ($index > 0) {
                $out[] = self::space();
            }
            array_push($out, ...$part);
        }

        return $out;
    }

    private static function space(): Node
    {
        $text = new Node('text');
        $text->f['value'] = ' ';

        return $text;
    }
}
