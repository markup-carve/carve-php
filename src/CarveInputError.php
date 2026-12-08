<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Generated\Option\RenderProfile;
use RuntimeException;

/**
 * A source longer than the `max_length` of its profile, in UTF-8 bytes (C2-H-163).
 */
final class CarveInputError extends RuntimeException implements CarveException
{
    public function __construct(public readonly RenderProfile $profile, public readonly int $limit)
    {
        parent::__construct('the source exceeds the ' . $profile->value . ' profile limit of ' . $limit . ' bytes');
    }
}
