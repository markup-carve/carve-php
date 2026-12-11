<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Enum\BlockExtensionForm;
use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Div;
use MarkupCarve\Carve\Ast\Node\ListItem;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\JsonValue;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Block\TableBuilder;
use MarkupCarve\Carve\Extension\Output\Attribute;
use MarkupCarve\Carve\Extension\Output\Element;
use MarkupCarve\Carve\Extension\Output\Fragment;
use MarkupCarve\Carve\Extension\Output\OutputNode;
use MarkupCarve\Carve\Extension\Output\Text as TextOut;
use function count;
use function in_array;

/**
 * `::: list-table` (`carve.listTable`): a list of rows, each a list of cells, as a table; `^` and `<`
 * cells span from above and from the left. Both channels write the same HTML.
 */
final class ListTable
{
    /**
     * @var int
     */
    private const MAX_ROWS = 10000;

    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    /**
     * @var int
     */
    private const MAX_CELLS = 100000;

    public static function bundle(): Bundle
    {
        return new Bundle([
            new ExtensionDefinition(
                'carve.listTable',
                '1',
                ['rows', 'caption'],
                matcher: new Matcher(BlockExtensionForm::Div, 'list-table'),
                transform: new ClosureTransform(self::transform(...)),
                renderer: new ClosureRenderer(self::render(...)),
                buildTimeRenderer: new ClosureRenderer(self::render(...)),
            ),
        ]);
    }

    /**
     * @internal Called by the extension bundle; hosts use the bundle.
     */
    public static function transform(Claim $claim): ?BlockExtension
    {
        $div = $claim->typedNode();
        if ($claim->form !== BlockExtensionForm::Div || !$div instanceof Div) {
            return null;
        }
        $list = self::tableList($div->children);
        if ($list === null) {
            return null;
        }
        $caption = array_values(array_filter($div->title ?? [], static fn (object $n): bool => $n instanceof TypedNode));
        $label = $div->groupLabel;

        return new BlockExtension(
            [],
            'carve.listTable',
            $div->children,
            '1',
            props: $label === null ? null : new JsonValue(json_encode(['label' => $label], self::JSON)),
            slots: new NodeSlots(['rows' => [$list], 'caption' => $caption]),
        );
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $body
     */
    private static function tableList(array $body): ?ListNode
    {
        $list = $body[0] ?? null;
        if (count($body) !== 1 || !$list instanceof ListNode) {
            return null;
        }
        $rows = $list->children;
        if ($rows === [] || count($rows) > self::MAX_ROWS) {
            return null;
        }
        $total = 0;
        $width = 0;
        foreach ($rows as $row) {
            $cells = $row instanceof ListItem ? self::typedCells($row) : [];
            if ($cells === []) {
                return null;
            }
            $total += count($cells);
            $width = max($width, count($cells));
            if ($total > self::MAX_CELLS || $width * count($rows) > self::MAX_CELLS) {
                return null;
            }
        }

        return $list;
    }

    /**
     * @return array<\MarkupCarve\Carve\Extension\Output\OutputNode>
     */
    private static function label(?JsonValue $props, string $pad): array
    {
        $label = (new Props($props))->string('label') ?? '';

        if ($label === '') {
            return [];
        }

        return [new Element('p', [new Attribute('class', 'div-label')], [new TextOut($label)]), new TextOut("\n" . $pad)];
    }

    private static function headerCount(?Attributes $attrs, string $key): int
    {
        $value = AuthorAttrs::value($attrs, $key);
        if ($value === null) {
            return 0;
        }

        return preg_match('/^\d+$/', $value) === 1 && (int)$value <= self::MAX_ROWS ? (int)$value : 0;
    }

    private static function marker(ListItem $item): ?string
    {
        $blocks = $item->children;
        $paragraph = $blocks[0] ?? null;
        if ($item->attrs !== null || count($blocks) !== 1 || !$paragraph instanceof Paragraph) {
            return null;
        }
        $text = $paragraph->children[0] ?? null;
        if (count($paragraph->children) !== 1 || !$text instanceof Text) {
            return null;
        }

        // C2-X-076: only a text node is a mark; a literal-text span `!`<`` is a cell holding `<`.
        return $text->value === '^' || $text->value === '<' ? $text->value : null;
    }

    /**
     * @internal Called by the extension bundle; hosts use the bundle.
     */
    public static function render(TypedNode $node, RenderHost $host): OutputNode
    {
        if (!$node instanceof BlockExtension) {
            return new Fragment();
        }
        [$rows, $rowHeads] = self::extract($node->slots?->items['rows'][0] ?? null);
        if ($rows === []) {
            return $host->blocks($node->fallback);
        }
        $attrs = $node->attrs;
        $count = count($rows);
        $head = min(self::headerCount($attrs, 'header-rows'), $count);
        $foot = min(self::headerCount($attrs, 'footer-rows'), $count - $head);
        $headCols = self::headerCount($attrs, 'header-cols');
        $width = max(0, ...array_map('count', $rows));
        $bodyEnd = $count - $foot;
        $boundaries = self::bodyBoundaries($rowHeads, $head, $bodyEnd);
        self::resolveSpans($rows, self::groupIds($count, $head, $foot, $boundaries));
        // The whole table sits at the depth of the node: every line after the first takes its indent.
        $pad = str_repeat('  ', $host->blockDepth);
        $title = $node->slots?->items['caption'] ?? [];
        $children = [new TextOut("\n" . $pad)];
        if ($title !== []) {
            $caption = new Element('caption', [], [$host->inlines((new ContentKinds($title))->inlines())]);
            array_push($children, new TextOut('  '), $caption, new TextOut("\n" . $pad));
        }
        $consumed = ['header-rows', 'header-cols', 'footer-rows', 'aligns', 'valigns', 'widths'];
        $table = new ListTableData(
            $rows,
            $rowHeads,
            $attrs,
            $head,
            $headCols,
            $width,
            self::entries($attrs, 'aligns'),
            self::entries($attrs, 'valigns'),
        );
        array_push($children, ...self::columns($attrs, $pad), ...self::group($table, 0, $head, 'thead', $host, $pad));
        $last = count($boundaries) - 1;
        for ($i = 0; $i < $last; $i++) {
            array_push($children, ...self::group($table, $boundaries[$i], $boundaries[$i + 1], 'tbody', $host, $pad));
        }
        array_push($children, ...self::group($table, $bodyEnd, $count, 'tfoot', $host, $pad));
        $element = new Element(
            'table',
            $host->attributes($node->withAttrs(AuthorAttrs::without($attrs, $consumed)), AttributeMode::Block),
            $children,
        );

        return new Fragment([...self::label($node->props, $pad), $element]);
    }

    /**
     * The cells of every row, and whether each row is a header row; no rows when a row is no list.
     *
     * @return array{0: array<array<\MarkupCarve\Carve\Extension\ListTableCell>>, 1: array<bool>}
     */
    private static function extract(?TypedNode $list): array
    {
        $rows = [];
        $rowHeads = [];
        foreach ($list instanceof ListNode ? $list->children : [] as $row) {
            $items = $row instanceof ListItem ? self::typedCells($row) : [];
            if ($items === []) {
                return [[], []];
            }
            $rowHeads[] = AuthorAttrs::value($items[0]->attrs, 'header-row') !== null;
            $rows[] = array_map(static fn (ListItem $item): ListTableCell => new ListTableCell($item, self::marker($item)), $items);
        }

        return [$rows, $rowHeads];
    }

    /**
     * The cells of a row: the items of its one list; a row item that holds anything else is no row (C2-X-078).
     *
     * @return array<\MarkupCarve\Carve\Ast\Node\ListItem>
     */
    private static function typedCells(ListItem $row): array
    {
        $list = $row->children[0] ?? null;
        if (count($row->children) !== 1 || !$list instanceof ListNode) {
            return [];
        }

        return array_values(array_filter($list->children, static fn (TypedNode $item): bool => $item instanceof ListItem));
    }

    /**
     * @param array<bool> $rowHeads
     * @param int $end
     * @param int $start
     *
     * @return array<int>
     */
    private static function bodyBoundaries(array $rowHeads, int $start, int $end): array
    {
        $boundaries = [$start];
        $hasData = false;
        for ($row = $start; $row < $end; $row++) {
            if ($rowHeads[$row] && $hasData) {
                $boundaries[] = $row;
                $hasData = false;
            }
            if (!$rowHeads[$row]) {
                $hasData = true;
            }
        }
        $boundaries[] = $end;

        return $boundaries;
    }

    /**
     * @param int $count
     * @param int $head
     * @param int $foot
     * @param array<int> $boundaries
     *
     * @return array<int>
     */
    private static function groupIds(int $count, int $head, int $foot, array $boundaries): array
    {
        $ids = [];
        for ($row = 0; $row < $count; $row++) {
            if ($row < $head) {
                $ids[] = 0;
            } elseif ($row >= $count - $foot) {
                $ids[] = count($boundaries);
            } else {
                $found = -1;
                foreach ($boundaries as $at => $end) {
                    if ($end > $row) {
                        $found = $at;

                        break;
                    }
                }
                $ids[] = $found;
            }
        }

        return $ids;
    }

    /**
     * @param array<array<\MarkupCarve\Carve\Extension\ListTableCell>> $rows
     * @param array<int> $groups
     */
    private static function resolveSpans(array $rows, array $groups): void
    {
        $above = [];
        foreach ($rows as $row => $cells) {
            $current = [];
            $sameGroup = $row > 0 && $groups[$row] === $groups[$row - 1];
            foreach ($cells as $col => $cell) {
                // C2-X-076: a `<` whose left cell a row span covers from above joins nothing.
                $covered = $col > 0 && $cells[$col - 1]->marker === '^' && $current[$col - 1] !== $cells[$col - 1];
                $current[$col] = self::merge($cell, $covered ? null : $current[$col - 1] ?? null, $above[$col] ?? null, $sameGroup);
            }
            $above = $current;
        }
    }

    private static function merge(ListTableCell $cell, ?ListTableCell $left, ?ListTableCell $up, bool $sameGroup): ListTableCell
    {
        if ($cell->marker === '<' && $left !== null) {
            $cell->skip = true;
            $left->colspan++;

            return $left;
        }
        if ($cell->marker === '^' && $sameGroup && $up !== null && $up->colspan === 1) {
            $cell->skip = true;
            $up->rowspan++;

            return $up;
        }

        return $cell;
    }

    /**
     * @return array<\MarkupCarve\Carve\Extension\Output\OutputNode>
     */
    private static function group(ListTableData $table, int $start, int $end, string $name, RenderHost $host, string $pad): array
    {
        if ($start >= $end) {
            return [];
        }
        $rows = [];
        for ($row = $start; $row < $end; $row++) {
            if ($rows !== []) {
                $rows[] = new TextOut("\n" . $pad);
            }
            $rows[] = new TextOut('    ');
            $rows[] = self::row($table, $row, $host, $pad);
        }
        $rows[] = new TextOut("\n" . $pad . '  ');
        $annotation = $host->attributes($table->rows[$start][0]->item, AttributeMode::Bare);

        return [new TextOut('  '), new Element($name, $annotation, [new TextOut("\n" . $pad), ...$rows]), new TextOut("\n" . $pad)];
    }

    private static function row(ListTableData $table, int $row, RenderHost $host, string $pad): Element
    {
        $cells = $table->rows[$row];
        $content = [];
        foreach ($cells as $col => $cell) {
            $written = self::cell($table, $cell, $col, $row, $host, $pad);
            if ($written !== null) {
                $content[] = $written;
            }
        }
        for ($i = count($cells); $i < $table->width; $i++) {
            $content[] = new Element('td');
        }

        return new Element('tr', $host->attributes($cells[0]->item, AttributeMode::Bare), $content);
    }

    private static function cell(ListTableData $table, ListTableCell $cell, int $col, int $row, RenderHost $host, string $pad): ?Element
    {
        if ($cell->skip) {
            return null;
        }
        $attrs = $cell->item->attrs;
        $rowHead = $table->rowHeads[$row] ?? false;
        $heading = $row < $table->head || $rowHead || $col < $table->headCols || AuthorAttrs::value($attrs, 'header') !== null;
        $generated = $heading ? [new Attribute('scope', $row < $table->head || $rowHead ? 'col' : 'row')] : [];
        if ($cell->rowspan > 1) {
            $generated[] = new Attribute('rowspan', (string)$cell->rowspan);
        }
        if ($cell->colspan > 1) {
            $generated[] = new Attribute('colspan', (string)$cell->colspan);
        }
        $style = self::style($cell, $col, $table);
        $kept = AuthorAttrs::without($attrs, ['rowspan', 'colspan', 'scope', 'header', 'header-row', 'align', 'valign']);
        $written = $host->attributes($cell->item->withAttrs($kept), style: $style === '' ? null : $style);

        return new Element($heading ? 'th' : 'td', [...$generated, ...$written], self::content($cell->item, $host, $pad));
    }

    /**
     * The content of a cell: the inlines of a lone paragraph, else each block on its own line.
     *
     * @return array<\MarkupCarve\Carve\Extension\Output\OutputNode>
     */
    private static function content(ListItem $item, RenderHost $host, string $pad): array
    {
        $blocks = $item->children;
        $first = $blocks[0] ?? null;
        if (count($blocks) === 1 && $first instanceof Paragraph) {
            return [$host->inlines($first->children)];
        }
        $out = [];
        foreach ($blocks as $at => $block) {
            // The first block follows the start tag; a later one starts a line at the depth of the table.
            if ($at > 0) {
                $out[] = new TextOut("\n");
            }
            $out[] = $host->blocks([$block], $at > 0 && $pad !== '' ? $host->blockDepth : 0);
        }

        return $out;
    }

    /**
     * C2-X-078: a cell key is read as C2-H-015 reads `align`; another value is no mark.
     *
     * @param string|null $value
     * @param array<string> $allowed
     */
    private static function alignment(?string $value, array $allowed): ?string
    {
        $folded = $value === null ? null : strtolower(trim($value, " \t\n\f\r"));

        return $folded !== null && in_array($folded, $allowed, true) ? $folded : null;
    }

    /**
     * C2-X-078: the column lists follow C2-B-211, so a list with one malformed entry sets no column.
     *
     * @return array<string>
     */
    private static function entries(?Attributes $table, string $key): array
    {
        $value = AuthorAttrs::value($table, $key);
        $valid = $key === 'valigns' ? TableBuilder::validValigns($value) : TableBuilder::validList($value, false);

        return $valid ? array_map(static fn (string $e): string => trim($e, " \t"), explode(',', (string)$value)) : [];
    }

    private static function style(ListTableCell $cell, int $col, ListTableData $table): string
    {
        $own = $cell->item->attrs;
        $h = self::alignment(AuthorAttrs::value($own, 'align'), ['left', 'right', 'center'])
            ?? $table->aligns[$col] ?? null;
        $v = self::alignment(AuthorAttrs::value($own, 'valign'), ['top', 'middle', 'bottom', 'baseline'])
            ?? $table->valigns[$col] ?? null;

        return ($h === null ? '' : 'text-align: ' . $h . ';') . ($h !== null && $v !== null ? ' ' : '')
            . ($v === null ? '' : 'vertical-align: ' . $v . ';');
    }

    /**
     * @return array<\MarkupCarve\Carve\Extension\Output\OutputNode>
     */
    private static function columns(?Attributes $attrs, string $pad): array
    {
        $value = AuthorAttrs::value($attrs, 'widths');
        if (!TableBuilder::validList($value, true)) {
            return [];
        }
        $columns = [];
        foreach (explode(',', (string)$value) as $w) {
            $columns[] = new TextOut("\n" . $pad . '    ');
            $columns[] = new Element('col', [new Attribute('style', 'width: ' . trim($w) . '%;')]);
        }
        $columns[] = new TextOut("\n" . $pad . '  ');

        return [new TextOut('  '), new Element('colgroup', [], $columns), new TextOut("\n" . $pad)];
    }
}
