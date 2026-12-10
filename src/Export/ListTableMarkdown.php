<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export;

use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;
use WeakMap;

/**
 * A recognized list-table extension as the table node the Markdown writer already handles (carve#2392, ported from
 * carve-js `src/export/list-table.ts`).
 *
 * @internal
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

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Node, \MarkupCarve\Carve\Node>|null
     */
    private static ?WeakMap $spanSources = null;

    public static function spanSource(Node $cell): ?Node
    {
        return self::$spanSources !== null ? (self::$spanSources[$cell] ?? null) : null;
    }

    public static function asTable(Node $node): ?Node
    {
        if (PlainText::str($node->f['name'] ?? '') !== 'carve.listTable' || ($node->f['version'] ?? null) !== '1') {
            return null;
        }
        $slots = is_array($node->f['slots'] ?? null) ? $node->f['slots'] : [];

        return self::gridTable(
            PlainText::nodes($slots['rows'] ?? [])[0] ?? null,
            $node->attrs(),
            PlainText::nodes($slots['caption'] ?? []),
        );
    }

    /**
     * A div named `list-table` (C2-W-039) that the extension did not claim, read as 0.1.17 read it: a row may hold
     * several lists, which C2-X-078 leaves a core div.
     *
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return \MarkupCarve\Carve\Node|null
     */
    public static function divAsTable(Node $node): ?Node
    {
        $attrs = $node->attrs();
        $children = $node->children ?? [];
        if (!$attrs instanceof Attrs || ($attrs->classes[0] ?? null) !== 'list-table' || count($children) !== 1) {
            return null;
        }
        $title = $node->f['title'] ?? null;

        return self::gridTable($children[0], $attrs, is_array($title) ? PlainText::nodes($title) : []);
    }

    /**
     * @param \MarkupCarve\Carve\Node|null $outer
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     * @param array<\MarkupCarve\Carve\Node> $title
     *
     * @return \MarkupCarve\Carve\Node|null
     */
    private static function gridTable(?Node $outer, ?Attrs $attrs, array $title): ?Node
    {
        $grid = self::rowsOf($outer, $attrs);
        if ($grid === null) {
            return null;
        }
        [$rows, $width] = $grid;
        $aligns = explode(',', Exporter::attrValue($attrs, 'aligns') ?? '');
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
        if ($title !== []) {
            $table->f['caption'] = new Node('caption', [new Node('paragraph', $title)]);
        }

        return $table;
    }

    /**
     * Every list in a row gives cells; any other block joins the cell before it (0.1.17).
     *
     * @param \MarkupCarve\Carve\Node $row
     *
     * @return array<array{0: \MarkupCarve\Carve\Node, 1: array<\MarkupCarve\Carve\Node>}>|null
     */
    private static function rowEntries(Node $row): ?array
    {
        $items = [];
        $blocks = [];
        foreach ($row->children ?? [] as $block) {
            if ($block->type === 'list') {
                foreach ($block->children ?? [] as $item) {
                    $items[] = $item;
                    $blocks[] = $item->children ?? [];
                }
            } elseif ($items === []) {
                return null;
            } else {
                $blocks[count($blocks) - 1][] = $block;
            }
        }
        $entries = [];
        foreach ($items as $at => $item) {
            $entries[] = [$item, $blocks[$at]];
        }

        return $entries === [] ? null : $entries;
    }

    /**
     * @param \MarkupCarve\Carve\Node|null $outer
     * @param \MarkupCarve\Carve\Attrs|null $attrs
     *
     * @return array{0: array<\MarkupCarve\Carve\Node>, 1: int}|null
     */
    private static function rowsOf(?Node $outer, ?Attrs $attrs): ?array
    {
        if ($outer?->type !== 'list' || ($outer->children ?? []) === []) {
            return null;
        }
        $headRows = self::count($attrs, 'header-rows');
        $headCols = self::count($attrs, 'header-cols');
        $rows = [];
        $width = 0;
        foreach ($outer->children as $index => $row) {
            $entries = self::rowEntries($row);
            if ($entries === null) {
                return null;
            }
            $width = max($width, count($entries));
            $rowHead = $index < $headRows || Exporter::attrValue($entries[0][0]->attrs(), 'header-row') !== null;
            $cells = [];
            foreach ($entries as $column => [$item, $blocks]) {
                $header = $rowHead || $column < $headCols || Exporter::attrValue($item->attrs(), 'header') !== null;
                $cells[] = self::cell($item, $blocks, $header);
            }
            $rows[] = new Node('table_row', $cells);
        }

        return [$rows, $width];
    }

    private static function count(?Attrs $attrs, string $key): int
    {
        $written = Exporter::attrValue($attrs, $key);

        return $written !== null && preg_match('/^[0-9]+$/D', $written) === 1
            ? (int)min((float)$written, self::MAX_HEADER_COUNT) : 0;
    }

    /**
     * @param \MarkupCarve\Carve\Node $item
     * @param array<\MarkupCarve\Carve\Node> $blocks
     * @param bool $header
     *
     * @return \MarkupCarve\Carve\Node
     */
    private static function cell(Node $item, array $blocks, bool $header): Node
    {
        $mark = self::span($item, $blocks);
        if ($mark !== null) {
            $cell = new Node('table_cell', []);
            $cell->f['header'] = false;
            $cell->f['span'] = $mark;
            self::$spanSources ??= new WeakMap();
            self::$spanSources[$cell] = $item;

            return $cell;
        }
        $cell = new Node('table_cell', self::flatCell($blocks));
        $cell->f['header'] = $header;

        return $cell;
    }

    /**
     * A cell is a span mark only as the bare `^` or `<`; an escaped `\^` spans two source bytes and stays text.
     *
     * @param \MarkupCarve\Carve\Node $item
     * @param array<\MarkupCarve\Carve\Node> $blocks
     *
     * @return string|null
     */
    private static function span(Node $item, array $blocks): ?string
    {
        if (isset($item->f['attrs']) || count($blocks) !== 1 || $blocks[0]->type !== 'paragraph') {
            return null;
        }
        $inlines = $blocks[0]->children ?? [];
        if (count($inlines) !== 1 || $inlines[0]->type !== 'text') {
            return null;
        }
        if ($inlines[0]->start >= 0 && $inlines[0]->end - $inlines[0]->start !== 1) {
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
            // The closing line ending writes no space before the next block of the cell, as 0.1.17.
            $value = (string)preg_replace('/(?:\r\n|\r|\n)$/D', '', PlainText::str($block->f['value'] ?? ''));
            $text->f['value'] = (string)preg_replace('/\r\n|\r|\n/', ' ', $value);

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
