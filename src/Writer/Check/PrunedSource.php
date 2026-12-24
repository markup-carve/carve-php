<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * A group source `PruneRounds` settled.
 *
 * @internal
 */
final readonly class PrunedSource
{
    /**
     * @param string $source
     * @param array<int, true> $kept The offsets in `source` of the tried backslashes that stay.
     * @param \MarkupCarve\Carve\Writer\Check\Node|null $parsed The tree of `source`, or null where no backslash went.
     */
    public function __construct(public string $source, public array $kept, public ?Node $parsed)
    {
    }
}
