<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * How the typed claim pass treats a claimed node with a caption or with slot copies the resolve touched (C2-X-032).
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
     * The copies keep the resolve's results, and a claimed node may hold a caption: the readonly render reads them as
     * the engine render does.
     */
    case Resolved;

    /**
     * The copies keep the parse's state, as the engine's `parse()` leaves them; a caption is refused.
     */
    case Unresolved;

    /**
     * The copies keep the parse's state, as the engine's render view holds them; a claimed node may hold a caption.
     */
    case View;
}
