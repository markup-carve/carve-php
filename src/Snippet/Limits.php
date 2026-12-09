<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Snippet;

/**
 * C2-N-093: `snippet_depth` and `snippet_nodes` of data/limits.json.
 *
 * @internal
 */
final class Limits
{
    /**
     * @var int
     */
    public const DEPTH = 16;

    /**
     * @var int
     */
    public const NODES = 100000;
}
