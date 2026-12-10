<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

/**
 * C2-H-220: how an aligned child stands between the two trees.
 *
 * @internal
 */
enum DiffStepKind
{
    /**
     * Equal under C2-A-161 and aligned as an anchor or in the common head or tail.
     */
    case Same;

    /**
     * Paired in a gap: type and fields agree, children or text may differ.
     */
    case Pair;

    case Old;

    case New;
}
