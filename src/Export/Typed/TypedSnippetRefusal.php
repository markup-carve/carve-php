<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\Node;

/**
 * A use the readonly expansion wrote as its spelling (C2-N-093, C2-N-094).
 *
 * @internal
 */
final readonly class TypedSnippetRefusal
{
    /**
     * @param string $code The code the engine reports, `snippet-budget` for a use past a budget.
     * @param \MarkupCarve\Carve\Ast\Node $placed The node written in the use's place.
     * @param \MarkupCarve\Carve\Ast\Generated\SnippetUse $use
     * @param \MarkupCarve\Carve\Ast\Generated\SnippetUse|null $authored The authored use, where the use stands in a copy.
     */
    public function __construct(
        public string $code,
        public Node $placed,
        public SnippetUse $use,
        public ?SnippetUse $authored,
    ) {
    }
}
