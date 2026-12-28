<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\Value\Attributes;

/**
 * Field reads of `NodeRead` for the writer's tables.
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
trait NodeReadTables
{
    /**
     * C2-W-145: `written_colspan` of `data/limits.json`.
     *
     * @var int
     */
    private const WRITTEN_COLSPAN = 1000;

    /**
     * Whether a table cell is a header cell.
     */
    public function header(?Node $cell): bool
    {
        $value = $cell->header ?? null;

        return $value === true;
    }

    /**
     * C2-W-145: the columns the cell at `$at` is written with. A count that no mark cell gives has a limit; the mark
     * cells are nodes of the tree, which the writer keeps.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $cells The cells of the row.
     * @param int $at
     */
    public function writtenColspan(array $cells, int $at): int
    {
        $colspan = $this->colspan($cells[$at]) ?? 1;
        // A mark cell adds no marks for a count of its own.
        if ($colspan <= self::WRITTEN_COLSPAN || $this->span($cells[$at]) !== null) {
            return $colspan;
        }
        $marked = 1;
        while ($marked < $colspan && $this->span($cells[$at + $marked] ?? null) === 'colspan') {
            $marked++;
        }

        return max(self::WRITTEN_COLSPAN, $marked);
    }

    /**
     * The `span` of a mark cell (`colspan` or `rowspan`), null on a cell with content.
     */
    public function span(?Node $cell): ?string
    {
        return $this->stringOf($cell->span ?? null);
    }

    /**
     * Whether a cell holds one text and nothing else.
     */
    public function isTextCell(Node $cell): bool
    {
        $block = $cell instanceof TableCell && count($cell->children) === 1 ? $cell->children[0] : null;

        return $block instanceof CellParagraph && count($block->children) === 1 && $block->children[0] instanceof Text;
    }

    public function colspan(?Node $cell): ?int
    {
        $value = $cell->colspan ?? null;

        return is_int($value) ? $value : null;
    }

    public function rowspan(?Node $cell): ?int
    {
        $value = $cell->rowspan ?? null;

        return is_int($value) ? $value : null;
    }

    /**
     * The `align` of a cell or a column.
     */
    public function align(?Node $node): ?string
    {
        return $this->stringOf($node->align ?? null);
    }

    /**
     * The `valign` of a cell or a column.
     */
    public function valign(?Node $node): ?string
    {
        return $this->stringOf($node->valign ?? null);
    }

    /**
     * The `width` of a column.
     */
    public function width(?Node $column): ?float
    {
        return $column instanceof TableColumn && $column->width !== null ? (float)$column->width : null;
    }

    public function rowHeadColumns(?Node $body): ?int
    {
        $value = $body->rowHeadColumns ?? null;

        return is_int($value) ? $value : null;
    }

    /**
     * The columns of a table.
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>
     */
    public function columns(?Node $table): array
    {
        return $this->nodes($table, 'columns') ?? [];
    }

    /**
     * The key-value pairs of a node's attributes, in order.
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public function keyValues(?Node $node): array
    {
        $attrs = $node->attrs ?? null;
        $pairs = $attrs instanceof Attributes ? $attrs->keyValues : null;
        $out = [];
        foreach ($pairs ?? [] as [$key, $value]) {
            $out[] = [$key, $value];
        }

        return $out;
    }

    /**
     * The names of the fields a node holds, in the order of its decoded array: `type`, the set fields, `children`,
     * `pos`.
     *
     * @return array<int, string>
     */
    public function fieldNames(Node $node): array
    {
        $names = ['type'];
        $tail = [];
        foreach (get_object_vars($node) as $field => $value) {
            if ($value === null || $field === 'id') {
                continue;
            }
            if ($field === 'children' || $field === 'pos') {
                $tail[$field] = $field;
            } else {
                $names[] = $field;
            }
        }
        ksort($tail);
        // `id` is declared on the base node, so it comes first in the fields; the schema order has it after the others.
        $id = $node->id === null ? [] : ['id'];

        return [...$names, ...$id, ...array_values($tail)];
    }
}
