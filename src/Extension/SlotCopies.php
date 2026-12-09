<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * How the typed claim pass treats a claimed node whose caption or slot copies the resolve touched (C2-X-032).
 *
 * @internal
 */
enum SlotCopies
{
    /**
     * The claim takes the engine parse, which lowers what the typed pass cannot tell apart.
     */
    case Refused;

    /**
     * The copies keep the resolve's results: the readonly render reads them as the engine render does.
     */
    case Resolved;

    /**
     * The copies keep the parse's state, as the engine's `parse()` leaves them.
     */
    case Unresolved;
}
