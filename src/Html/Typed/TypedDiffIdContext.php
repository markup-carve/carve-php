<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

/**
 * The document-wide generated title ids used while rendering diff fragments.
 *
 * @internal
 */
trait TypedDiffIdContext
{
    /**
     * @var array<int, string>
     */
    private array $diffTitleIds = [];

    /**
     * @param array<int, string> $ids
     */
    public function diffTitleIds(array $ids): void
    {
        $this->diffTitleIds = $ids;
        $this->inline->diffTitleIds = $ids;
    }
}
