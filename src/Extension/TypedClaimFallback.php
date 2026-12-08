<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use RuntimeException;

/**
 * A claim the typed claim pass does not match byte for byte; the caller parses with the engine instead.
 *
 * @internal
 */
final class TypedClaimFallback extends RuntimeException
{
    /**
     * @param \MarkupCarve\Carve\Extension\ClaimReplay|null $replay The transform calls the typed pass made before it fell back.
     */
    public function __construct(public readonly ?ClaimReplay $replay = null)
    {
        parent::__construct();
    }
}
