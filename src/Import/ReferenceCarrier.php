<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * A valid reference carrier read from an HTML link or image.
 *
 * @internal
 */
final readonly class ReferenceCarrier
{
    public function __construct(public string $key, public ReferenceForm $form)
    {
    }
}
