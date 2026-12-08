<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Generated\BlockExtension;
use MarkupCarve\Carve\Ast\Generated\ListItem;
use MarkupCarve\Carve\Ast\Generated\ListNode;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerBullet;
use MarkupCarve\Carve\Ast\Value\ListNodeMarkerOrdered;
use MarkupCarve\Carve\Ast\Value\Position;

/**
 * Field reads of `NodeRead` for the writer's blocks (`Blocks*`, `Lists`, `LineEnd*`, `ControlLines`).
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 *
 * @internal
 */
trait NodeReadBlocks
{
    /**
     * The `kind` of a list's marker: `bullet` or `ordered`.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function markerKind(Node|array|null $node): ?string
    {
        if ($node instanceof Node) {
            $marker = $node instanceof ListNode ? $node->marker : null;

            return $marker instanceof ListNodeMarkerOrdered || $marker instanceof ListNodeMarkerBullet ? $marker->kind : null;
        }

        return $this->markerField($node, 'kind');
    }

    /**
     * The delimiter of an ordered list's marker.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function markerDelimiter(Node|array|null $node): ?string
    {
        if ($node instanceof Node) {
            $marker = $node instanceof ListNode ? $node->marker : null;

            return $marker instanceof ListNodeMarkerOrdered ? $marker->delimiter->value : null;
        }

        return $this->markerField($node, 'delimiter');
    }

    /**
     * The bullet character of a bullet list's marker.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function markerChar(Node|array|null $node): ?string
    {
        if ($node instanceof Node) {
            $marker = $node instanceof ListNode ? $node->marker : null;

            return $marker instanceof ListNodeMarkerBullet ? $marker->char->value : null;
        }

        return $this->markerField($node, 'char');
    }

    /**
     * The numbering style of an ordered list's marker.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function markerStyle(Node|array|null $node): ?string
    {
        if ($node instanceof Node) {
            $marker = $node instanceof ListNode ? $node->marker : null;

            return $marker instanceof ListNodeMarkerOrdered ? $marker->style->value : null;
        }

        return $this->markerField($node, 'style');
    }

    /**
     * The start number of an ordered list's marker.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function markerStart(Node|array|null $node): ?int
    {
        if ($node instanceof Node) {
            $marker = $node instanceof ListNode ? $node->marker : null;

            return $marker instanceof ListNodeMarkerOrdered ? $marker->start : null;
        }
        $marker = $node['marker'] ?? null;
        $start = is_array($marker) ? $marker['start'] ?? null : null;

        return is_int($start) ? $start : null;
    }

    /**
     * The mark of a task item's box, null where the item is no task.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function taskMark(Node|array|null $node): ?string
    {
        if ($node instanceof Node) {
            return $node instanceof ListItem ? $node->task?->mark->value : null;
        }
        $task = $node['task'] ?? null;
        $mark = is_array($task) ? $task['mark'] ?? null : null;

        return is_string($mark) ? $mark : null;
    }

    /**
     * Whether the node is a task item.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function isTask(Node|array|null $node): bool
    {
        if ($node instanceof Node) {
            return $node instanceof ListItem && $node->task !== null;
        }

        return is_array($node['task'] ?? null);
    }

    /**
     * The classes of the node's attributes.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     *
     * @return array<int, string>
     */
    public function classes(Node|array|null $node): array
    {
        if ($node instanceof Node) {
            $attrs = $this->attributes($node);

            return $attrs === null ? [] : array_values(array_filter($attrs->classes ?? [], 'is_string'));
        }
        $attrs = $node['attrs'] ?? null;
        $classes = is_array($attrs) ? $attrs['classes'] ?? null : null;

        return is_array($classes) ? array_values(array_filter($classes, 'is_string')) : [];
    }

    /**
     * Whether the node's attributes carry an id.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function hasId(Node|array|null $node): bool
    {
        if ($node instanceof Node) {
            $attrs = $node->attrs ?? null;

            return $attrs instanceof Attributes && $attrs->id !== null;
        }
        $attrs = $node['attrs'] ?? null;

        return is_array($attrs) && isset($attrs['id']);
    }

    /**
     * The authored form of a block extension's source: `fence`, `div`, `leaf` or `inline`.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function sourceForm(Node|array|null $node): ?string
    {
        if ($node instanceof Node) {
            return $node instanceof BlockExtension ? $node->source?->form->value : null;
        }

        return $this->sourceField($node, 'form');
    }

    /**
     * The authored name of a block extension's source.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function sourceName(Node|array|null $node): ?string
    {
        if ($node instanceof Node) {
            return $node instanceof BlockExtension ? $node->source?->name : null;
        }

        return $this->sourceField($node, 'name');
    }

    /**
     * The authored body of a block extension's source.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function sourceBody(Node|array|null $node): ?string
    {
        if ($node instanceof Node) {
            return $node instanceof BlockExtension ? $node->source?->body : null;
        }

        return $this->sourceField($node, 'body');
    }

    /**
     * The authored title of a block extension's source.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function sourceTitle(Node|array|null $node): ?string
    {
        if ($node instanceof Node) {
            return $node instanceof BlockExtension ? $node->source?->title : null;
        }

        return $this->sourceField($node, 'title');
    }

    /**
     * The authored group label of a block extension's source.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function sourceGroupLabel(Node|array|null $node): ?string
    {
        if ($node instanceof Node) {
            return $node instanceof BlockExtension ? $node->source?->groupLabel : null;
        }

        return $this->sourceField($node, 'groupLabel');
    }

    /**
     * The last source line of the node, null where it holds no position.
     *
     * @param \MarkupCarve\Carve\Ast\Node|array<DecodedValue>|null $node
     */
    public function endLine(Node|array|null $node): ?int
    {
        if ($node instanceof Node) {
            $pos = property_exists($node, 'pos') ? $node->pos : null;

            return $pos instanceof Position ? $pos->endLine : null;
        }
        $pos = $node['pos'] ?? null;
        $end = is_array($pos) ? $pos['endLine'] ?? null : null;

        return is_int($end) ? $end : null;
    }

    private function attributes(Node $node): ?Attributes
    {
        $attrs = $node->attrs ?? null;

        return $attrs instanceof Attributes ? $attrs : null;
    }

    /**
     * @param array<DecodedValue>|null $node
     * @param string $field
     */
    private function markerField(?array $node, string $field): ?string
    {
        $marker = $node['marker'] ?? null;
        $value = is_array($marker) ? $marker[$field] ?? null : null;

        return is_string($value) ? $value : null;
    }

    /**
     * @param array<DecodedValue>|null $node
     * @param string $field
     */
    private function sourceField(?array $node, string $field): ?string
    {
        $source = $node['source'] ?? null;
        $value = is_array($source) ? $source[$field] ?? null : null;

        return is_string($value) ? $value : null;
    }
}
