<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * The constructs of a tree in document order, and the order of its letters.
 *
 * @internal
 */
final readonly class LiveWalk
{
    /**
     * @param array<\MarkupCarve\Carve\Writer\LiveConstruct> $constructs
     * @param \MarkupCarve\Carve\Writer\LiveOrder $order
     */
    public function __construct(public array $constructs, public LiveOrder $order)
    {
    }
}
