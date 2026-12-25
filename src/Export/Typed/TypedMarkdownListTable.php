<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Enum\TableAlign;
use MarkupCarve\Carve\Ast\Enum\TableCellSpan;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\BlockQuote;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Section;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\Attributes;
use SplObjectStorage;

/**
 * ListTableMarkdown over readonly nodes: a recognized list-table extension, or a div named `list-table`, as the table
 * the Markdown writer already handles (carve#2392). A span mark's cell reports its loss on the list item it stands for.
 *
 * @internal
 */
final class TypedMarkdownListTable
{
    /**
     * @var int
     */
    private const MAX_HEADER_COUNT = 10000;

    /**
     * @var string
     */
    private const NAME = 'carve.listTable';

    /**
     * @var string
     */
    private const ROWS = 'rows';

    /**
     * @var string
     */
    private const CAPTION = 'caption';

    /**
     * @var array<string, true>
     */
    private const ALIGNS = ['left' => true, 'right' => true, 'center' => true];

    /**
     * @var array<string, string>
     */
    private const SPAN_MARKS = ['^' => 'rowspan', '<' => 'colspan'];

    /**
     * The span cells this builder made, which report their loss on the list item they stand for.
     *
     * @var \SplObjectStorage<\MarkupCarve\Carve\Ast\Node\TableCell, \MarkupCarve\Carve\Ast\Node\ListItem>
     */
    private SplObjectStorage $spans;

    public function __construct(private TypedExportLosses $losses)
    {
        $this->spans = new SplObjectStorage();
    }

    /**
     * ListTableMarkdown::spanSource(): whether a cell is the span mark of a list item.
     */
    public function isSpanMark(TableCell $cell): bool
    {
        return $this->spans->offsetExists($cell);
    }

    public function extensionTable(BlockExtension $node): ?Table
    {
        if ($node->name !== self::NAME || $node->version !== '1') {
            return null;
        }

        return $this->gridTable($node->slots->items[self::ROWS][0] ?? null, $node->attrs, $this->caption($node));
    }

    /**
     * A div named `list-table` (C2-W-039) the extension did not claim, read as 0.1.17 read it.
     */
    public function divTable(Div $node): ?Table
    {
        if (($node->attrs->classes[0] ?? null) !== 'list-table' || count($node->children) !== 1) {
            return null;
        }

        return $this->gridTable($node->children[0], $node->attrs, $node->title ?? []);
    }

    /**
     * The list that extensionTable() or divTable() makes a table of, without making it.
     */
    public function rows(BlockExtension|Div $node): ?ListNode
    {
        if ($node instanceof Div) {
            $named = ($node->attrs->classes[0] ?? null) === 'list-table' && count($node->children) === 1;
            $outer = $node->children[0] ?? null;
        } else {
            $named = $node->name === self::NAME && $node->version === '1';
            $outer = $node->slots->items[self::ROWS][0] ?? null;
        }
        if (!$named || !$outer instanceof ListNode || $outer->children === []) {
            return null;
        }

        foreach ($outer->children as $row) {
            if (!$row instanceof ListItem || $this->rowEntries($row) === null) {
                return null;
            }
        }

        return $outer;
    }

    /**
     * The nodes that extensionTable() reads: the rows, then the caption.
     *
     * @return array<object>
     */
    public function slots(BlockExtension $node): array
    {
        return [...$node->slots->items[self::ROWS] ?? [], ...$this->caption($node)];
    }

    /**
     * The caption of a list-table extension, which its fallback does not hold.
     *
     * @return array<object>
     */
    public function caption(BlockExtension $node): array
    {
        return $node->name === self::NAME && $node->version === '1' ? $node->slots->items[self::CAPTION] ?? [] : [];
    }

    /**
     * @param object|null $outer
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attrs
     * @param array<object> $title
     */
    private function gridTable(?object $outer, ?Attributes $attrs, array $title): ?Table
    {
        $grid = $outer instanceof ListNode ? $this->rowsOf($outer, $attrs) : null;
        if ($grid === null) {
            return null;
        }
        [$rows, $width] = $grid;
        $aligns = explode(',', $this->value($attrs, 'aligns') ?? '');
        $columns = [];
        for ($at = 0; $at < $width; $at++) {
            $align = strtolower(trim($aligns[$at] ?? ''));
            $columns[] = new TableColumn(align: isset(self::ALIGNS[$align]) ? TableAlign::from($align) : null);
        }
        $inlines = array_values(array_filter($title, static fn (object $node): bool => $node instanceof InlineContent));
        $caption = $inlines === [] ? null : new Caption([new Paragraph($inlines)]);

        return new Table([new TableBody($rows)], $columns, $caption);
    }

    /**
     * Every list in a row gives cells; any other block joins the cell before it (0.1.17).
     *
     * @return array<array{0: \MarkupCarve\Carve\Ast\Node\ListItem, 1: array<int, \MarkupCarve\Carve\Ast\Node>}>|null
     */
    private function rowEntries(ListItem $row): ?array
    {
        $items = [];
        $blocks = [];
        foreach ($row->children as $block) {
            if ($block instanceof ListNode) {
                foreach ($block->children as $item) {
                    $items[] = $item;
                    $blocks[] = $item instanceof ListItem ? $this->nodes($item->children) : [];
                }
            } elseif ($items === []) {
                return null;
            } elseif ($block instanceof Node) {
                $blocks[count($blocks) - 1][] = $block;
            }
        }
        $entries = [];
        foreach ($items as $at => $item) {
            if ($item instanceof ListItem) {
                $entries[] = [$item, $blocks[$at]];
            }
        }

        return $entries === [] ? null : $entries;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\BlockContent> $blocks
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>
     */
    private function nodes(array $blocks): array
    {
        return array_values(array_filter($blocks, static fn (object $block): bool => $block instanceof Node));
    }

    /**
     * @return array{0: array<int, \MarkupCarve\Carve\Ast\Node\TableRow>, 1: int}|null
     */
    private function rowsOf(ListNode $outer, ?Attributes $attrs): ?array
    {
        if ($outer->children === []) {
            return null;
        }
        $headRows = $this->count($attrs, 'header-rows');
        $headCols = $this->count($attrs, 'header-cols');
        $rows = [];
        $width = 0;
        foreach ($outer->children as $index => $row) {
            $entries = $row instanceof ListItem ? $this->rowEntries($row) : null;
            if ($entries === null) {
                return null;
            }
            $width = max($width, count($entries));
            $rowHead = $index < $headRows || $this->value($entries[0][0]->attrs, 'header-row') !== null;
            $cells = [];
            foreach ($entries as $column => [$item, $blocks]) {
                $header = $rowHead || $column < $headCols || $this->value($item->attrs, 'header') !== null;
                $cells[] = $this->cell($item, $blocks, $header);
            }
            $rows[] = new TableRow($cells);
        }

        return [$rows, $width];
    }

    private function value(?Attributes $attrs, string $key): ?string
    {
        foreach ($attrs->keyValues ?? [] as [$name, $value]) {
            if ($name === $key) {
                return $value;
            }
        }

        return null;
    }

    private function count(?Attributes $attrs, string $key): int
    {
        $written = $this->value($attrs, $key);

        return $written !== null && preg_match('/^[0-9]+$/D', $written) === 1
            ? (int)min((float)$written, self::MAX_HEADER_COUNT) : 0;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\ListItem $item
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $blocks
     * @param bool $header
     */
    private function cell(ListItem $item, array $blocks, bool $header): TableCell
    {
        $mark = $this->span($item, $blocks);
        if ($mark !== null) {
            $cell = new TableCell([], false, TableCellSpan::from($mark));
            $this->losses->copied($cell, $item);
            $this->spans[$cell] = $item;

            return $cell;
        }
        $inlines = $this->flatBlocks($blocks);

        return new TableCell($inlines !== null && $inlines !== [] ? [new CellParagraph($inlines)] : $blocks, $header);
    }

    /**
     * A cell is a span mark only as the bare `^` or `<`; an escaped `\^` spans two source bytes and stays text.
     *
     * @param \MarkupCarve\Carve\Ast\Node\ListItem $item
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $blocks
     */
    private function span(ListItem $item, array $blocks): ?string
    {
        $paragraph = count($blocks) === 1 ? $blocks[0] : null;
        if ($item->attrs !== null || !$paragraph instanceof Paragraph || count($paragraph->children) !== 1) {
            return null;
        }
        $text = $paragraph->children[0];
        if (!$text instanceof Text || ($text->pos !== null && $text->pos->endOffset - $text->pos->startOffset !== 1)) {
            return null;
        }

        return self::SPAN_MARKS[$text->value] ?? null;
    }

    /**
     * @param array<object> $children
     *
     * @return array<int, \MarkupCarve\Carve\Ast\InlineContent>|null
     */
    private function flatBlocks(array $children): ?array
    {
        $inlines = [];
        foreach ($children as $child) {
            $part = $this->flatBlock($child);
            if ($part === null) {
                return null;
            }
            if ($part === []) {
                continue;
            }
            if ($inlines !== []) {
                $inlines[] = new Text(' ');
            }
            array_push($inlines, ...$part);
        }

        return $inlines;
    }

    /**
     * @return array<int, \MarkupCarve\Carve\Ast\InlineContent>|null
     */
    private function flatBlock(object $block): ?array
    {
        return match (true) {
            $block instanceof Paragraph, $block instanceof Heading => $block->children,
            // The closing line ending writes no space before the next block of the cell, as 0.1.17.
            $block instanceof CodeBlock => [
                new Text((string)preg_replace(
                    '/\r\n|\r|\n/',
                    ' ',
                    (string)preg_replace('/(?:\r\n|\r|\n)$/D', '', $block->value),
                )),
            ],
            $block instanceof ListNode => $this->flatList($block),
            $block instanceof BlockQuote, $block instanceof Div, $block instanceof Section => $this->flatBlocks($block->children),
            default => null,
        };
    }

    /**
     * @return array<int, \MarkupCarve\Carve\Ast\InlineContent>|null
     */
    private function flatList(ListNode $list): ?array
    {
        $out = [];
        foreach ($list->children as $index => $item) {
            $part = $this->flatBlocks($item instanceof ListItem ? $item->children : []);
            if ($part === null) {
                return null;
            }
            if ($index > 0) {
                $out[] = new Text(' ');
            }
            array_push($out, ...$part);
        }

        return $out;
    }
}
