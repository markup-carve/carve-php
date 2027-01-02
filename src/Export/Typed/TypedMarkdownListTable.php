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
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Section;
use MarkupCarve\Carve\Ast\Node\Strong;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Block\TableBuilder;
use MarkupCarve\Carve\Extension\AuthorAttrs;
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
     * @var string
     */
    private const NAME = 'carve.listTable';

    /**
     * @var string
     */
    private const ROWS = 'rows';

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

    /**
     * What the line of each flattened cell loses.
     *
     * @var \SplObjectStorage<\MarkupCarve\Carve\Ast\Node\TableCell, array<array{0: \MarkupCarve\Carve\Ast\Node, 1: 'caption'|'container'}>>
     */
    private SplObjectStorage $flattened;

    public function __construct(private TypedExportLosses $losses, private TypedMarkdownNodes $nodes)
    {
        $this->spans = new SplObjectStorage();
        $this->flattened = new SplObjectStorage();
    }

    /**
     * The blocks of a cell whose caption or container its line loses, in source order.
     *
     * @return array<array{0: \MarkupCarve\Carve\Ast\Node, 1: 'caption'|'container'}>
     */
    public function flattenedLosses(TableCell $cell): array
    {
        return $this->flattened->offsetExists($cell) ? $this->flattened[$cell] : [];
    }

    /**
     * The numbers of the captions in the rows, by the `spl_object_id` of their node: the resolution numbers the captions
     * of the fallback, which stand in the same order.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param array<\MarkupCarve\Carve\Ast\Node\BlockExtension> $tables
     *
     * @return array<int, int>
     */
    public function rowCaptionNumbers(Document $doc, array $tables): array
    {
        $numbers = [];
        $walker = new NodeWalker($doc);
        foreach ($tables as $table) {
            $rows = $this->rows($table);
            $written = $rows === null ? [] : $this->captionNumbers([$rows], $walker, true);
            $resolved = $written === [] ? [] : $this->captionNumbers($table->fallback, $walker, false);
            foreach (count($written) === count($resolved) ? $written : [] as $at => $number) {
                if ($resolved[$at]->n !== null) {
                    $numbers[spl_object_id($number)] = $resolved[$at]->n;
                }
            }
        }

        return $numbers;
    }

    /**
     * The caption numbers below the nodes in source order, in the rows of the list tables or in their fallback.
     *
     * @param array<object> $nodes
     * @param \MarkupCarve\Carve\Ast\NodeWalker $walker
     * @param bool $inRows
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node\CaptionNumber>
     */
    private function captionNumbers(array $nodes, NodeWalker $walker, bool $inRows): array
    {
        $found = [];
        $pending = array_reverse($nodes);
        while ($pending !== []) {
            $node = array_pop($pending);
            if ($node instanceof CaptionNumber) {
                $found[] = $node;
            } elseif ($node instanceof BlockExtension) {
                $rows = $inRows ? $this->rows($node) : null;
                $fallback = $node->fallback !== [] ? $node->fallback : $node->children;
                array_push($pending, ...array_reverse($rows !== null ? [$rows] : $fallback));
            } elseif ($node instanceof Node && !$node instanceof Text) {
                array_push($pending, ...array_reverse($walker->children($node)));
            }
        }

        return $found;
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

        return $this->gridTable($node->slots->items[self::ROWS][0] ?? null, $node->attrs, (new TypedListTableTitle())->caption($node));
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
        return [...$node->slots->items[self::ROWS] ?? [], ...(new TypedListTableTitle())->caption($node)];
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
        $written = AuthorAttrs::value($attrs, 'aligns');
        $aligns = TableBuilder::validList($written, false) ? explode(',', (string)$written) : [];
        $columns = [];
        for ($at = 0; $at < $width; $at++) {
            $columns[] = new TableColumn(align: TableAlign::tryFrom(trim($aligns[$at] ?? '', " \t")));
        }
        $inlines = array_values(array_filter($title, static fn (object $node): bool => $node instanceof InlineContent));
        $caption = $inlines === [] ? null : new Caption([new Paragraph($inlines)]);

        // C2-X-076: the rows `header-rows` counts are the head, so a row of joining span marks there is a header row.
        $headRows = AuthorAttrs::headerCount($attrs, 'header-rows');
        $head = array_slice($rows, 0, $headRows);
        $body = array_slice($rows, $headRows);
        $sections = [
            ...($head === [] ? [] : [new TableHead($head)]),
            ...($body === [] ? [] : [new TableBody($body)]),
        ];

        return new Table($sections, $columns, $caption);
    }

    /**
     * Every list in a row gives cells; any other block joins the cell before it (0.1.17).
     *
     * @return array<int, array{0: \MarkupCarve\Carve\Ast\Node\ListItem, 1: array<int, \MarkupCarve\Carve\Ast\Node>}>|null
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
        $grid = [];
        $rowHeads = [];
        foreach ($outer->children as $row) {
            $entries = $row instanceof ListItem ? $this->rowEntries($row) : null;
            if ($entries === null) {
                return null;
            }
            $grid[] = $entries;
            $rowHeads[] = AuthorAttrs::value($entries[0][0]->attrs, 'header-row') !== null;
        }
        $headRows = AuthorAttrs::headerCount($attrs, 'header-rows');
        $headCols = AuthorAttrs::headerCount($attrs, 'header-cols');
        $starts = $this->groupStarts($rowHeads, $attrs);
        $rows = [];
        $width = 0;
        $above = [];
        foreach ($grid as $index => $entries) {
            $width = max($width, count($entries));
            [$marks, $above] = $this->joiningMarks($entries, $above, $starts[$index]);
            $rowHead = $index < $headRows || $rowHeads[$index];
            $cells = [];
            foreach ($entries as $column => [$item, $blocks]) {
                $header = $rowHead || $column < $headCols || AuthorAttrs::value($item->attrs, 'header') !== null;
                $cells[] = $this->cell($item, $blocks, $header, $marks[$column]);
            }
            $rows[] = new TableRow($cells);
        }

        return [$rows, $width];
    }

    /**
     * Whether each row starts a group: the head, a body or the foot, as the HTML renderer of the extension splits them.
     *
     * @param array<int, bool> $rowHeads
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attrs
     *
     * @return array<int, bool>
     */
    private function groupStarts(array $rowHeads, ?Attributes $attrs): array
    {
        $count = count($rowHeads);
        $head = min(AuthorAttrs::headerCount($attrs, 'header-rows'), $count);
        $foot = $count - min(AuthorAttrs::headerCount($attrs, 'footer-rows'), $count - $head);
        $hasData = false;
        $starts = [];
        foreach ($rowHeads as $index => $rowHead) {
            $startsBody = $index > $head && $index < $foot && $rowHead && $hasData;
            if ($index >= $head) {
                $hasData = !$rowHead || ($hasData && !$startsBody);
            }
            $starts[] = $index === 0 || $index === $head || $index === $foot || $startsBody;
        }

        return $starts;
    }

    /**
     * C2-X-076: the span mark of each cell of a row that joins another cell; a mark that joins nothing is text. The
     * second list tells for each slot of the row whether the cell that covers it is one column wide.
     *
     * @param array<int, array{0: \MarkupCarve\Carve\Ast\Node\ListItem, 1: array<int, \MarkupCarve\Carve\Ast\Node>}> $entries
     * @param array<int, bool> $above The second list of the row above.
     * @param bool $startsGroup
     *
     * @return array{0: array<int, string|null>, 1: array<int, bool>}
     */
    private function joiningMarks(array $entries, array $above, bool $startsGroup): array
    {
        $marks = [];
        $single = [];
        foreach ($entries as $column => [$item, $blocks]) {
            $mark = $this->span($item, $blocks);
            $joins = $mark === 'rowspan'
                ? !$startsGroup && ($above[$column] ?? false)
                : $mark === 'colspan' && $column > 0 && $marks[$column - 1] !== 'rowspan';
            $widens = $joins && $mark === 'colspan';
            if ($widens) {
                $single[$column - 1] = false;
            }
            $single[$column] = !$widens;
            $marks[$column] = $joins ? $mark : null;
        }

        return [$marks, $single];
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\ListItem $item
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $blocks
     * @param bool $header
     * @param string|null $mark The span mark, where it joins another cell.
     */
    private function cell(ListItem $item, array $blocks, bool $header, ?string $mark): TableCell
    {
        if ($mark !== null) {
            $cell = new TableCell([], false, TableCellSpan::from($mark));
            $this->losses->copied($cell, $item);
            $this->spans[$cell] = $item;

            return $cell;
        }
        $losses = [];
        $inlines = $this->flatBlocks($blocks, $losses);
        if ($inlines === null || $inlines === []) {
            return new TableCell($blocks, $header);
        }
        $cell = new TableCell([new CellParagraph($inlines)], $header);
        if ($losses !== []) {
            $this->flattened[$cell] = $losses;
        }

        return $cell;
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
     * The blocks as one line of inlines, a caption behind its block.
     *
     * @param array<object> $children
     * @param array<array{0: \MarkupCarve\Carve\Ast\Node, 1: 'caption'|'container'}> $losses Takes what the line loses.
     *
     * @return array<int, \MarkupCarve\Carve\Ast\InlineContent>|null
     */
    private function flatBlocks(array $children, array &$losses): ?array
    {
        $inlines = [];
        foreach ($children as $child) {
            $caption = $this->nodes->captionOf($child);
            if ($caption !== null && $child instanceof Node) {
                $losses[] = [$child, 'caption'];
            }
            $block = $this->flatBlock($child, $losses);
            $behind = $block === null || $caption === null ? [] : $this->flatBlocks($caption->children, $losses);
            if ($block === null || $behind === null) {
                return null;
            }
            foreach ([$block, $behind] as $part) {
                if ($part !== [] && $inlines !== []) {
                    $inlines[] = new Text(' ');
                }
                array_push($inlines, ...$part);
            }
        }

        return $inlines;
    }

    /**
     * @param object $block
     * @param array<array{0: \MarkupCarve\Carve\Ast\Node, 1: 'caption'|'container'}> $losses
     *
     * @return array<int, \MarkupCarve\Carve\Ast\InlineContent>|null
     */
    private function flatBlock(object $block, array &$losses): ?array
    {
        if ($block instanceof BlockExtension || $block instanceof Div) {
            $rows = $this->rows($block);
            if ($rows !== null) {
                return $this->flatTable($block, $rows, $losses);
            }
            if ($block instanceof Div) {
                return $this->flatDiv($block, $losses);
            }
        }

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
            $block instanceof ListNode => $this->flatList($block, $losses),
            $block instanceof BlockQuote, $block instanceof Section => $this->flatBlocks($block->children, $losses),
            default => null,
        };
    }

    /**
     * A list table in a cell, the same with and without the extension: its label, its cells, then its caption.
     *
     * @param \MarkupCarve\Carve\Ast\Node\BlockExtension|\MarkupCarve\Carve\Ast\Node\Div $node
     * @param \MarkupCarve\Carve\Ast\Node\ListNode $rows
     * @param array<array{0: \MarkupCarve\Carve\Ast\Node, 1: 'caption'|'container'}> $losses
     *
     * @return array<int, \MarkupCarve\Carve\Ast\InlineContent>|null
     */
    private function flatTable(BlockExtension|Div $node, ListNode $rows, array &$losses): ?array
    {
        $cells = $this->flatList($rows, $losses);
        $caption = $node instanceof Div ? $node->title ?? [] : (new TypedListTableTitle())->caption($node);
        if ($cells === null) {
            return null;
        }
        if ($caption !== []) {
            $losses[] = [$node, 'caption'];
        }
        $label = $node instanceof Div ? $node->groupLabel : (new TypedListTableTitle())->label($node);

        return $this->spaced([$this->flatLabel($label), $cells, $caption]);
    }

    /**
     * A div in a cell: its title and label in bold, as outside a table, then its blocks.
     *
     * @param \MarkupCarve\Carve\Ast\Node\Div $node
     * @param array<array{0: \MarkupCarve\Carve\Ast\Node, 1: 'caption'|'container'}> $losses
     *
     * @return array<int, \MarkupCarve\Carve\Ast\InlineContent>|null
     */
    private function flatDiv(Div $node, array &$losses): ?array
    {
        $losses[] = [$node, 'container'];
        $title = $node->title ?? [];
        $content = $this->flatBlocks($node->children, $losses);

        return $content === null
            ? null : $this->spaced([$title === [] ? [] : [new Strong($title)], $this->flatLabel($node->groupLabel), $content]);
    }

    /**
     * The label of a container, in bold as outside a table.
     *
     * @return array<int, \MarkupCarve\Carve\Ast\InlineContent>
     */
    private function flatLabel(?string $label): array
    {
        return $label === null || $label === '' ? [] : [new Strong([new Text($label)])];
    }

    /**
     * The parts that hold something, one space apart.
     *
     * @param array<array<int, \MarkupCarve\Carve\Ast\InlineContent>> $parts
     *
     * @return array<int, \MarkupCarve\Carve\Ast\InlineContent>
     */
    private function spaced(array $parts): array
    {
        $out = [];
        foreach ($parts as $part) {
            if ($part !== [] && $out !== []) {
                $out[] = new Text(' ');
            }
            array_push($out, ...$part);
        }

        return $out;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\ListNode $list
     * @param array<array{0: \MarkupCarve\Carve\Ast\Node, 1: 'caption'|'container'}> $losses
     *
     * @return array<int, \MarkupCarve\Carve\Ast\InlineContent>|null
     */
    private function flatList(ListNode $list, array &$losses): ?array
    {
        $out = [];
        foreach ($list->children as $index => $item) {
            $part = $this->flatBlocks($item instanceof ListItem ? $item->children : [], $losses);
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
