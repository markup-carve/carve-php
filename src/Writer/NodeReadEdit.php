<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;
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
     * A copy of `$node` with `$each` applied to every node its fields hold, in a field, a list or a map at any depth;
     * null where `$each` changes none. `$each` returns null for a node it leaves as it is. The value objects of a
     * readonly node are not walked, so a caller that must see both forms alike skips `metadata`, `data` and `attrs`.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param \Closure(\MarkupCarve\Carve\Ast\Node|array<DecodedValue>): (\MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null) $each
     * @param array<string> $skip The fields left as they are.
     *
     * @return \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null
     */
    public function withEachNode(Node|array $node, Closure $each, array $skip = []): Node|array|null
    {
        $changes = [];
        foreach (is_array($node) ? $node : $this->fieldValues($node) as $name => $value) {
            if ((is_array($value) || $value instanceof Node) && !in_array($name, $skip, true)) {
                $changed = $this->eachNode($value, $each);
                if ($changed !== null) {
                    $changes[(string)$name] = $changed;
                }
            }
        }
        $copy = $changes === [] ? $node : $this->with($node, $changes);
        $slots = $node instanceof Node && !in_array('slots', $skip, true) ? $this->slots($node) : [];
        $changedSlots = $slots === [] ? null : $this->eachNode($slots, $each);
        if ($changedSlots !== null) {
            return $this->withSlots($copy, $this->slotLists($changedSlots));
        }

        return $changes === [] ? null : $copy;
    }

    /**
     * A copy of `$node` with the key-value pairs of its attributes set to `$pairs`.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $node
     * @param array<int, array{string, string}> $pairs
     *
     * @return \MarkupCarve\Carve\Ast\Node|array<DecodedValue>
     */
    public function withKeyValues(Node|array $node, array $pairs): Node|array
    {
        if ($node instanceof Node) {
            $attrs = $this->attributes($node);

            return $attrs === null ? $node : $this->with($node, ['attrs' => $attrs->withKeyValues($pairs)]);
        }
        $attrs = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];
        $attrs['keyValues'] = $pairs;

        return $this->with($node, ['attrs' => $attrs]);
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
     * `$each` applied to a node, or to the nodes in a list or a map at any depth.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $value
     * @param \Closure(\MarkupCarve\Carve\Ast\Node|array<DecodedValue>): (\MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null) $each
     *
     * @return \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null
     */
    private function eachNode(Node|array $value, Closure $each): Node|array|null
    {
        if ($value instanceof Node || ($value['type'] ?? null) instanceof NodeType) {
            return $each($value);
        }
        $any = false;
        foreach ($value as $key => $item) {
            $changed = is_array($item) || $item instanceof Node ? $this->eachNode($item, $each) : null;
            if ($changed !== null) {
                $value[$key] = $changed;
                $any = true;
            }
        }

        return $any ? $value : null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue> $slots
     *
     * @return array<string, array<int, \MarkupCarve\Carve\Ast\Node|array<DecodedValue>>>
     */
    private function slotLists(Node|array $slots): array
    {
        $out = [];
        foreach (is_array($slots) ? $slots : [] as $name => $blocks) {
            $out[(string)$name] = [];
            foreach (is_array($blocks) ? $blocks : [] as $block) {
                if ($block instanceof Node || is_array($block)) {
                    $out[(string)$name][] = $block;
                }
            }
        }

        return $out;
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
