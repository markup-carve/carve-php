<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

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
     */
    public function __construct(public string $html, public array $losses)
    {
    }
}
