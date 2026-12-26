<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use WeakMap;

/**
 * C2-X-002: the slot each item of an extension node's slots sits in, for a definition with a parent.
 *
 * @internal
 */
final class SlotPlaces
{
    /**
     * The slots a node sits in, in the order the pass visits them.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, list<\MarkupCarve\Carve\Extension\ParentSlot>>
     */
    private WeakMap $places;

    public function __construct()
    {
        $this->places = new WeakMap();
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\BlockExtension|\MarkupCarve\Carve\Ast\Node\InlineExtension $node
     * @param list<string> $declared The slots the rewriter visits first, before the others in stored order.
     */
    public function note(BlockExtension|InlineExtension $node, array $declared): void
    {
        $items = $node->slots->items ?? [];
        foreach (array_unique([...$declared, ...array_keys($items)]) as $slot) {
            $parent = new ParentSlot($node->name, (string)$slot);
            foreach ($items[$slot] ?? [] as $item) {
                $places = $this->places[$item] ?? [];
                $places[] = $parent;
                $this->places[$item] = $places;
            }
        }
    }

    public function of(Node $item): ?ParentSlot
    {
        $places = $this->places[$item] ?? null;
        if ($places === null) {
            return null;
        }
        $parent = array_shift($places);
        $this->places[$item] = $places;

        return $parent;
    }
}
