<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Node\ListItem;
use WeakMap;

/**
 * The accessible names of task items across renders: those written, and those a diff gives an item whose blocks it
 * degraded, read from the authored item.
 *
 * @internal
 */
final class TypedTaskLabels
{
    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node\ListItem, string>
     */
    private WeakMap $written;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node\ListItem, string>
     */
    private WeakMap $given;

    public function __construct()
    {
        $this->written = new WeakMap();
        $this->given = new WeakMap();
    }

    public function written(ListItem $item): ?string
    {
        return $this->written[$item] ?? null;
    }

    public function record(ListItem $item, string $label): void
    {
        $this->written[$item] = $label;
    }

    public function given(ListItem $item): ?string
    {
        return $this->given[$item] ?? null;
    }

    public function give(ListItem $item, string $label): void
    {
        $this->given[$item] = $label;
    }

    public function share(TypedTaskLabels $source): void
    {
        $this->written = $source->written;
        $this->given = $source->given;
    }
}
