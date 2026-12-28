<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * What an attribute group finds before it.
 *
 * @internal
 */
enum DjotInlineTip
{
    case None;
    case Text;
    case Node;

    /**
     * Quotes, breaks and symbols take a group without showing it.
     */
    case Inert;
}
