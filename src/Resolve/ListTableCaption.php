<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Node;

/**
 * The caption of a claimed list table, which its fallback does not hold: a refused one degrades as the div it claimed.
 *
 * @internal
 */
final readonly class ListTableCaption
{
    /**
     * @return array<\MarkupCarve\Carve\Node>
     */
    public function of(Node $node): array
    {
        return Walk::key($node) === "carve.listTable\0" . '1' ? $node->slots()['caption'] ?? [] : [];
    }
}
