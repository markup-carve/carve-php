<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * The closed block facts needed to word a parse finding, independent of the AST representation.
 *
 * @internal
 */
final readonly class ParseMessageAnchor
{
    /**
     * @param \MarkupCarve\Carve\Ast\NodeType $kind
     * @param int $start
     * @param int $end
     * @param bool $plusEnded A plus on the next line ended the block (C2-B-256).
     * @param int|null $endLine The line the block ends on in its own file, where the node holds a position.
     */
    public function __construct(
        public NodeType $kind,
        public int $start,
        public int $end,
        public bool $plusEnded = false,
        public ?int $endLine = null,
    ) {
    }
}
