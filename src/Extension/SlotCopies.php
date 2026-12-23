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
     * The copies keep the resolve's results; a claimed node with a caption or with resolved nodes in its slots resolves
     * the tree again, as a host renderer reads the view the engine resolves after the claims.
     */
    case Refused;

    /**
     * The copies keep the resolve's results, and a claimed node may hold a caption: the readonly render reads them as
     * the engine render does.
     */
    case Resolved;

    /**
     * As `Resolved`; where the tree resolves again, the references outside the visited view resolve against it too, as
     * a lint reports each reference at its source (C2-W-107).
     */
    case Linted;

    /**
     * The copies keep the parse's state, as the engine's `parse()` leaves them; an extension node with a registered
     * renderer resolves its view, not its fallback.
     */
    case Unresolved;

    /**
     * The copies keep the parse's state, as the engine's render view holds them; a claimed node may hold a caption.
     */
    case View;
}
