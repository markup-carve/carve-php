<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Json\TypedTree;

/**
 * The writer's node edits and the nodes it makes, behind `NodeRead`: an edit keeps the form of the node it copies, and
 * a made node has the form the writer walks (stage W2f flips it to readonly nodes in one place).
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
trait NodeReadEdit
{
    /**
     * A copy of `$node` with `$fields` set; a field already present keeps its place.
     *
     * @phpstan-return (
     *     $node is array<string, DecodedValue>
     *     ? array<string, DecodedValue>
     *     : ($node is array ? array<DecodedValue> : \MarkupCarve\Carve\Ast\Node)
     * )
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param array<string, DecodedValue|\MarkupCarve\Carve\Ast\Node> $fields
     *
     * @return \MarkupCarve\Carve\Ast\Node|array<DecodedValue>
     */
    public function with(Node|array $node, array $fields): Node|array
    {
        $copy = $node;
        if (is_array($copy)) {
            foreach ($fields as $name => $value) {
                $copy[$name] = $value;
            }
        } else {
            $copy = new ($copy::class)(...array_merge((array)$copy, $this->readonlyFields($fields)));
        }

        return $copy;
    }

    /**
     * A copy of `$node` with `$children`.
     *
     * @phpstan-return (
     *     $node is array<string, DecodedValue>
     *     ? array<string, DecodedValue>
     *     : ($node is array ? array<DecodedValue> : \MarkupCarve\Carve\Ast\Node)
     * )
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param array<DecodedValue> $children
     *
     * @return \MarkupCarve\Carve\Ast\Node|array<DecodedValue>
     */
    public function withChildren(Node|array $node, array $children): Node|array
    {
        return $this->with($node, ['children' => $children]);
    }

    /**
     * A copy of a text-like `$node` with `$value`.
     *
     * @phpstan-return (
     *     $node is array<string, DecodedValue>
     *     ? array<string, DecodedValue>
     *     : ($node is array ? array<DecodedValue> : \MarkupCarve\Carve\Ast\Node)
     * )
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param string $value
     *
     * @return \MarkupCarve\Carve\Ast\Node|array<DecodedValue>
     */
    public function withValue(Node|array $node, string $value): Node|array
    {
        return $this->with($node, ['value' => $value]);
    }

    /**
     * A copy of `$node` without the optional `$fields`.
     *
     * @phpstan-return (
     *     $node is array<string, DecodedValue>
     *     ? array<string, DecodedValue>
     *     : ($node is array ? array<DecodedValue> : \MarkupCarve\Carve\Ast\Node)
     * )
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param string ...$fields
     *
     * @return \MarkupCarve\Carve\Ast\Node|array<DecodedValue>
     */
    public function without(Node|array $node, string ...$fields): Node|array
    {
        if (is_array($node)) {
            $copy = $node;
            foreach ($fields as $name) {
                unset($copy[$name]);
            }

            return $copy;
        }

        return $this->with($node, array_fill_keys($fields, null));
    }

    /**
     * @return array{type: \MarkupCarve\Carve\Ast\NodeType, value: string}
     */
    public function text(string $value): array
    {
        return ['type' => NodeType::Text, 'value' => $value];
    }

    /**
     * @return array{type: \MarkupCarve\Carve\Ast\NodeType}
     */
    public function softBreak(): array
    {
        return ['type' => NodeType::SoftBreak];
    }

    /**
     * @return array{type: \MarkupCarve\Carve\Ast\NodeType, format: string, value: string}
     */
    public function rawInline(string $format, string $value): array
    {
        return ['type' => NodeType::RawInline, 'format' => $format, 'value' => $value];
    }

    /**
     * A paragraph, or the paragraph of a table cell.
     *
     * @param array<DecodedValue> $children
     * @param bool $inCell
     *
     * @return array{type: \MarkupCarve\Carve\Ast\NodeType, children: array<DecodedValue>}
     */
    public function paragraph(array $children, bool $inCell = false): array
    {
        return ['type' => $inCell ? NodeType::CellParagraph : NodeType::Paragraph, 'children' => $children];
    }

    /**
     * A document of `$blocks`.
     *
     * @param array<DecodedValue> $blocks
     *
     * @return array{type: \MarkupCarve\Carve\Ast\NodeType, children: array<DecodedValue>}
     */
    public function document(array $blocks): array
    {
        return ['type' => NodeType::Document, 'children' => $blocks];
    }

    /**
     * A full reference link without children.
     *
     * @return array{type: \MarkupCarve\Carve\Ast\NodeType, key: string|null, refForm: string, href: string}
     */
    public function fullReference(?string $key, string $href): array
    {
        return ['type' => NodeType::Link, 'key' => $key, 'refForm' => 'full', 'href' => $href];
    }

    /**
     * The empty cell of a span mark, `<` or `^` (C2-B-172).
     *
     * @return array{type: \MarkupCarve\Carve\Ast\NodeType, header: false, span: string, children: array{}}
     */
    public function spanMark(string $span): array
    {
        return ['type' => NodeType::TableCell, 'header' => false, 'span' => $span, 'children' => []];
    }

    /**
     * The fields for a readonly node: each node this trait made in the array form, in a field or in a list, becomes
     * the readonly node of its kind.
     *
     * @param array<DecodedValue> $fields
     *
     * @return array<DecodedValue>
     */
    private function readonlyFields(array $fields): array
    {
        foreach ($fields as $name => $value) {
            if (is_array($value) && ($value['type'] ?? null) instanceof NodeType) {
                $fields[$name] = TypedTree::fromEncoded($this->encoded($value));
            } elseif (is_array($value) && array_is_list($value)) {
                $fields[$name] = $this->readonlyFields($value);
            }
        }

        return $fields;
    }

    /**
     * A made node in the engine encoder's array form, which names each kind by its value.
     *
     * @param array<DecodedValue> $node
     *
     * @return array<string, DecodedValue>
     */
    private function encoded(array $node): array
    {
        $out = [];
        foreach ($node as $field => $value) {
            $out[(string)$field] = match (true) {
                $value instanceof NodeType => $value->value,
                is_array($value) => $this->encoded($value),
                default => $value,
            };
        }

        return $out;
    }
}
