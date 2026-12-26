<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

/**
 * The include sites a node had before the document transforms ran.
 *
 * @internal
 */
final readonly class KeptIncludeSites
{
    /**
     * @param array<\MarkupCarve\Carve\Diagnostics\IncludeSite> $sites
     */
    public function __construct(public array $sites)
    {
    }
}
