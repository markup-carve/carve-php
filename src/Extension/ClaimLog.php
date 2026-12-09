<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * The transform calls of the last typed claim pass that completed, for an engine path that takes over after it, so no
 * host transform runs twice (carve-php#6861).
 *
 * @internal
 */
final class ClaimLog
{
    public ?ClaimReplay $replay = null;
}
