<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\Document;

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
     * @param \MarkupCarve\Carve\Ast\Generated\Document|null $authored The tree a loss on a copy names a node of, for an
     *   expanded view.
     */
    public function __construct(public string $html, public array $losses, public ?Document $authored = null)
    {
    }
}
