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
    /**
     * @var string
     */
    public const FAILURE = 'its result is claimed again without end';

    public function __construct(public readonly ClaimLink $link)
    {
        parent::__construct(self::FAILURE);
    }
}
