<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Node\Admonition;

/**
 * The document-wide generated title ids used while rendering diff fragments.
 *
 * @internal
 */
trait TypedDiffIdContext
{
    /**
     * @var array<int|string, string>
     */
    private array $diffTitleIds = [];

    public function diffTitleId(Admonition $node): ?string
    {
        return $this->inline->notes?->titleId($node);
    }

    /**
     * @param array<int|string, string> $ids
     */
    public function diffTitleIds(array $ids): void
    {
        $this->diffTitleIds = $ids;
        $this->inline->diffTitleIds = $ids;
    }
}
