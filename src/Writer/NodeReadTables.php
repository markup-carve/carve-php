<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use BackedEnum;
use MarkupCarve\Carve\Ast\Generated\TableColumn;
use MarkupCarve\Carve\Ast\Node;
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
     * Whether a table cell is a header cell.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $cell
     */
    public function header(Node|array|null $cell): bool
    {
        $value = $cell instanceof Node ? $cell->header ?? null : $cell['header'] ?? null;

        return $value === true;
    }

    /**
     * The `span` of a mark cell (`colspan` or `rowspan`), null on a cell with content.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $cell
     */
    public function span(Node|array|null $cell): ?string
    {
        $value = $cell instanceof Node ? $cell->span ?? null : $cell['span'] ?? null;

        return $value instanceof BackedEnum ? (string)$value->value : (is_string($value) ? $value : null);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $cell
     */
    public function colspan(Node|array|null $cell): ?int
    {
        $value = $cell instanceof Node ? $cell->colspan ?? null : $cell['colspan'] ?? null;

        return is_int($value) ? $value : null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $cell
     */
    public function rowspan(Node|array|null $cell): ?int
    {
        $value = $cell instanceof Node ? $cell->rowspan ?? null : $cell['rowspan'] ?? null;

        return is_int($value) ? $value : null;
    }

    /**
     * The `align` of a cell or a column.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function align(Node|array|null $node): ?string
    {
        $value = $node instanceof Node ? $node->align ?? null : $node['align'] ?? null;

        return $value instanceof BackedEnum ? (string)$value->value : (is_string($value) ? $value : null);
    }

    /**
     * The `valign` of a cell or a column.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function valign(Node|array|null $node): ?string
    {
        $value = $node instanceof Node ? $node->valign ?? null : $node['valign'] ?? null;

        return $value instanceof BackedEnum ? (string)$value->value : (is_string($value) ? $value : null);
    }

    /**
     * The `width` of a column; the decoded array holds an integral width as an integer.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $column
     */
    public function width(Node|array|null $column): ?float
    {
        $width = $column instanceof Node ? ($column instanceof TableColumn ? $column->width : null) : $column['width'] ?? null;

        return is_int($width) || is_float($width) ? (float)$width : null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $body
     */
    public function rowHeadColumns(Node|array|null $body): ?int
    {
        $value = $body instanceof Node ? $body->rowHeadColumns ?? null : $body['rowHeadColumns'] ?? null;

        return is_int($value) ? $value : null;
    }

    /**
     * The columns of a table.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $table
     *
     * @return array<int, array<DecodedValue>|\MarkupCarve\Carve\Ast\Node>
     */
    public function columns(Node|array|null $table): array
    {
        return $this->nodes($table, 'columns') ?? [];
    }

    /**
     * The key-value pairs of a node's attributes, in order.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     *
     * @return array<int, array{0: string, 1: string}>
     */
    public function keyValues(Node|array|null $node): array
    {
        if ($node instanceof Node) {
            $attrs = property_exists($node, 'attrs') ? $node->attrs : null;
            $pairs = $attrs instanceof Attributes ? $attrs->keyValues : null;
        } else {
            $attrs = $node['attrs'] ?? null;
            $pairs = is_array($attrs) ? $attrs['keyValues'] ?? null : null;
        }
        $out = [];
        foreach (is_array($pairs) ? $pairs : [] as $pair) {
            if (is_array($pair) && is_string($pair[0] ?? null)) {
                $out[] = [$pair[0], is_string($pair[1] ?? null) ? $pair[1] : ''];
            }
        }

        return $out;
    }

    /**
     * The names of the fields a node holds, in the order of its decoded array: `type`, the set fields, `children`,
     * `pos`.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     *
     * @return array<int, string>
     */
    public function fieldNames(Node|array $node): array
    {
        if (!$node instanceof Node) {
            return array_map(strval(...), array_keys($node));
        }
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
