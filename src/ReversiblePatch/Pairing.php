<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ReversiblePatch;

/**
 * An earlier sibling paired with a later one: by host id, by equal semantic key, or as an edit.
 *
 * @internal
 */
final readonly class Pairing
{
    public function __construct(public int $old, public int $next, public bool $byId = false, public bool $duplicate = false)
    {
    }
}
