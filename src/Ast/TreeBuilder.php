<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

use MarkupCarve\Carve\Ast\Enum\BulletChar;
use MarkupCarve\Carve\Ast\Enum\ListSpacing;
use MarkupCarve\Carve\Ast\Enum\OrderedDelimiter;
use MarkupCarve\Carve\Ast\Enum\OrderedStyle;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Emphasis;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerBullet;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerOrdered;

/**
 * C2-T-082: the tree builders. Each returns the typed node that `decodeTree` gives for its JSON value.
 *
 * Inline children are a list of inline nodes and strings, or one string; a string stands for a text node.
 * The block children of `listItem` take a string as a paragraph holding it.
 */
final class TreeBuilder
{
    public static function text(string $value): Text
    {
        return new Text($value);
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\InlineContent|string>|string $children
     */
    public static function emphasis(array|string $children): Emphasis
    {
        return new Emphasis(self::inlines($children));
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\InlineContent|string>|string $children
     */
    public static function strong(array|string $children): Strong
    {
        return new Strong(self::inlines($children));
    }

    public static function code(string $value): Code
    {
        return new Code($value);
    }

    /**
     * @param string $href
     * @param array<int, \MarkupCarve\Carve\Ast\InlineContent|string>|string $children
     */
    public static function link(string $href, array|string $children): Link
    {
        return new Link(self::inlines($children), href: $href);
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\InlineContent|string>|string $children
     */
    public static function paragraph(array|string $children): Paragraph
    {
        return new Paragraph(self::inlines($children));
    }

    /**
     * @param int<1, 6>|int $level
     * @param array<int, \MarkupCarve\Carve\Ast\InlineContent|string>|string $children
     */
    public static function heading(int $level, array|string $children): Heading
    {
        return new Heading(self::inlines($children), $level);
    }

    /**
     * A string child is a paragraph holding it.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\BlockContent|string>|string $children
     */
    public static function listItem(array|string $children): ListItem
    {
        $blocks = [];
        foreach (is_string($children) ? [$children] : $children as $child) {
            $blocks[] = is_string($child) ? self::paragraph($child) : $child;
        }

        return new ListItem($blocks);
    }

    /**
     * A list with the bullet `-`.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node\ListItem> $items
     * @param \MarkupCarve\Carve\Ast\Enum\ListSpacing $spacing
     */
    public static function bulletList(array $items, ListSpacing $spacing = ListSpacing::Tight): ListNode
    {
        return new ListNode(array_values($items), new ListNodeMarkerBullet(BulletChar::Hyphen), $spacing);
    }

    /**
     * A list numbered `1.` and up; a start of 1 is left out.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node\ListItem> $items
     * @param \MarkupCarve\Carve\Ast\Enum\ListSpacing $spacing
     * @param int|null $start
     */
    public static function orderedList(array $items, ?int $start = null, ListSpacing $spacing = ListSpacing::Tight): ListNode
    {
        $marker = new ListNodeMarkerOrdered(OrderedStyle::Decimal, OrderedDelimiter::Period, $start === 1 ? null : $start);

        return new ListNode(array_values($items), $marker, $spacing);
    }

    /**
     * One column per cell of the longest row; with `$header` the first row is the head row.
     *
     * @param array<int, array<int, string|array<int, \MarkupCarve\Carve\Ast\InlineContent|string>>> $rows
     * @param bool $header
     */
    public static function table(array $rows, bool $header = false): Table
    {
        $rows = array_values($rows);
        $headRows = $header ? array_slice($rows, 0, 1) : [];
        $bodyRows = array_slice($rows, count($headRows));
        $width = 0;
        foreach ($rows as $cells) {
            $width = max($width, count($cells));
        }
        $groups = [];
        if ($headRows !== []) {
            $groups[] = new TableHead(array_map(static fn (array $cells): TableRow => self::tableRow($cells, true), $headRows));
        }
        if ($bodyRows !== []) {
            $groups[] = new TableBody(array_map(static fn (array $cells): TableRow => self::tableRow($cells, false), $bodyRows));
        }
        $columns = [];
        for ($i = 0; $i < $width; $i++) {
            $columns[] = new TableColumn();
        }

        return new Table($groups, $columns);
    }

    /**
     * Appends a final line feed to text that has none.
     */
    public static function codeBlock(string $value, ?string $language = null): CodeBlock
    {
        if ($value !== '' && !str_ends_with($value, "\n")) {
            $value .= "\n";
        }

        return new CodeBlock($value, syntax: $language);
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\InlineContent|string>|string $children
     *
     * @return array<int, \MarkupCarve\Carve\Ast\InlineContent>
     */
    private static function inlines(array|string $children): array
    {
        $nodes = [];
        foreach (is_string($children) ? [$children] : $children as $child) {
            $nodes[] = is_string($child) ? new Text($child) : $child;
        }

        return $nodes;
    }

    /**
     * @param array<int, string|array<int, \MarkupCarve\Carve\Ast\InlineContent|string>> $cells
     * @param bool $header
     */
    private static function tableRow(array $cells, bool $header): TableRow
    {
        $children = [];
        foreach ($cells as $cell) {
            $children[] = new TableCell([new CellParagraph(self::inlines($cell))], $header);
        }

        return new TableRow($children);
    }
}
