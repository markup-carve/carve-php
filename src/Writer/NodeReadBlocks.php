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
     */
    public function markerKind(?Node $node): ?string
    {
        $marker = $node instanceof ListNode ? $node->marker : null;

        return $marker instanceof ListNodeMarkerOrdered || $marker instanceof ListNodeMarkerBullet ? $marker->kind : null;
    }

    /**
     * The delimiter of an ordered list's marker.
     */
    public function markerDelimiter(?Node $node): ?string
    {
        $marker = $node instanceof ListNode ? $node->marker : null;

        return $marker instanceof ListNodeMarkerOrdered ? $marker->delimiter->value : null;
    }

    /**
     * The bullet character of a bullet list's marker.
     */
    public function markerChar(?Node $node): ?string
    {
        $marker = $node instanceof ListNode ? $node->marker : null;

        return $marker instanceof ListNodeMarkerBullet ? $marker->char->value : null;
    }

    /**
     * The numbering style of an ordered list's marker.
     */
    public function markerStyle(?Node $node): ?string
    {
        $marker = $node instanceof ListNode ? $node->marker : null;

        return $marker instanceof ListNodeMarkerOrdered ? $marker->style->value : null;
    }

    /**
     * The start number of an ordered list's marker.
     */
    public function markerStart(?Node $node): ?int
    {
        $marker = $node instanceof ListNode ? $node->marker : null;

        return $marker instanceof ListNodeMarkerOrdered ? $marker->start : null;
    }

    /**
     * The mark of a task item's box, null where the item is no task.
     */
    public function taskMark(?Node $node): ?string
    {
        return $node instanceof ListItem ? $node->task?->mark->value : null;
    }

    /**
     * Whether the node is a task item.
     */
    public function isTask(?Node $node): bool
    {
        return $node instanceof ListItem && $node->task !== null;
    }

    /**
     * The classes of the node's attributes.
     *
     * @return array<int, string>
     */
    public function classes(?Node $node): array
    {
        $attrs = $node === null ? null : $this->attributes($node);

        return $attrs === null ? [] : array_values(array_filter($attrs->classes ?? [], 'is_string'));
    }

    /**
     * Whether the node's attributes carry an id.
     */
    public function hasId(?Node $node): bool
    {
        $attrs = $node->attrs ?? null;

        return $attrs instanceof Attributes && $attrs->id !== null;
    }

    /**
     * The authored form of a block extension's source: `fence`, `div`, `leaf` or `inline`.
     */
    public function sourceForm(?Node $node): ?string
    {
        return $node instanceof BlockExtension ? $node->source?->form->value : null;
    }

    /**
     * The authored name of a block extension's source.
     */
    public function sourceName(?Node $node): ?string
    {
        return $node instanceof BlockExtension ? $node->source?->name : null;
    }

    /**
     * The authored body of a block extension's source.
     */
    public function sourceBody(?Node $node): ?string
    {
        return $node instanceof BlockExtension ? $node->source?->body : null;
    }

    /**
     * The authored title of a block extension's source.
     */
    public function sourceTitle(?Node $node): ?string
    {
        return $node instanceof BlockExtension ? $node->source?->title : null;
    }

    /**
     * The authored group label of a block extension's source.
     */
    public function sourceGroupLabel(?Node $node): ?string
    {
        return $node instanceof BlockExtension ? $node->source?->groupLabel : null;
    }

    /**
     * The last source line of the node, null where it holds no position.
     */
    public function endLine(?Node $node): ?int
    {
        $pos = $node->pos ?? null;

        return $pos instanceof Position ? $pos->endLine : null;
    }

    private function attributes(Node $node): ?Attributes
    {
        $attrs = $node->attrs ?? null;

        return $attrs instanceof Attributes ? $attrs : null;
    }
}
