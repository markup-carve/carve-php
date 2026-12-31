<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Node\Document;

/**
 * The HTML of a render of readonly nodes and the losses it logged, in order.
 *
 * @internal
 */
final readonly class TypedRendered
{
    /**
     * @param string $html
     * @param list<\MarkupCarve\Carve\Html\RenderLoss> $losses
     * @param \MarkupCarve\Carve\Ast\Node\Document|null $authored The tree a loss on a copy names a node of, for an
     *   expanded view.
     * @param bool $escapedRaw The render escaped raw HTML (C2-H-052).
     */
    public function __construct(
        public string $html,
        public array $losses,
        public ?Document $authored = null,
        public bool $escapedRaw = false,
    ) {
    }
}
