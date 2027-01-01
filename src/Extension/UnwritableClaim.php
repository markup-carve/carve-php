<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use RuntimeException;

/**
 * C2-X-051: the writer reports a loss for the source record of a claim.
 *
 * @internal
 */
final class UnwritableClaim extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('the writer cannot return this source without a loss report');
    }
}
