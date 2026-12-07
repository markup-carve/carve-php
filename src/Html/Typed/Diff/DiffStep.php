<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

use MarkupCarve\Carve\Ast\Node;

/**
 * One aligned child: the old item, the new item, or both.
 *
 * @internal
 */
final readonly class DiffStep
{
    /**
     * @param \MarkupCarve\Carve\Html\Typed\Diff\DiffStepKind $kind
     * @param \MarkupCarve\Carve\Ast\Node|string|null $old Set unless the kind is `New`.
     * @param \MarkupCarve\Carve\Ast\Node|string|null $next Set unless the kind is `Old`.
     */
    public function __construct(
        public DiffStepKind $kind,
        public Node|string|null $old = null,
        public Node|string|null $next = null,
    ) {
    }
}
