<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use RuntimeException;

/**
 * Thrown to the claim of the source node whose result is claimed again without end.
 *
 * @internal
 */
final class EndlessClaim extends RuntimeException
{
    public function __construct(public readonly ClaimLink $link)
    {
        parent::__construct('its result is claimed again without end');
    }

    /**
     * C2-X-050: the finding of the claim, whose core node stays.
     */
    public static function message(string $extension): string
    {
        return 'The extension ' . $extension
            . ' transform failed: its result is claimed again without end; the core source node was retained';
    }
}
