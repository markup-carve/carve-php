<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use League\CommonMark\Reference\ReferenceInterface;

/**
 * Another spelling of a label that names the definition of the first one.
 *
 * @internal
 */
final class ReferenceAlias implements ReferenceInterface
{
    public function __construct(private readonly string $label, public readonly ReferenceInterface $original)
    {
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function getDestination(): string
    {
        return $this->original->getDestination();
    }

    public function getTitle(): string
    {
        return $this->original->getTitle();
    }
}
