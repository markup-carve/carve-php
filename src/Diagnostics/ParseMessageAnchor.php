<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

use MarkupCarve\Carve\Ast\NodeType;
use function substr_count;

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
     * @param int $linesAbove The lines of the file above the source, for a selection of an included file.
     */
    public function __construct(
        public NodeType $kind,
        public int $start,
        public int $end,
        public bool $plusEnded = false,
        public int $linesAbove = 0,
    ) {
    }

    /**
     * The 1-based line the block ends on, counted in its own file.
     */
    public function endLine(string $source): int
    {
        return $this->linesAbove + substr_count($source, "\n", 0, $this->end) + 1;
    }

    public function plusEnding(string $source): string
    {
        return 'a continuation marker on line ' . ($this->endLine($source) + 1) . ' ends it';
    }
}
