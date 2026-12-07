<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

/**
 * Authored ids of another parse inside one source range: a definition an include took from outside its selected
 * lines (C2-N-020), whose ids count with the document's.
 *
 * @internal
 */
final readonly class TypedIdSpan
{
    /**
     * @param \MarkupCarve\Carve\Diagnostics\TypedFindings $findings
     * @param int $start
     * @param int $end
     * @param bool $inTreeOnly Count only the ids of nodes that made it into the tree: a section include selects some
     *     blocks of a parse.
     */
    public function __construct(
        public TypedFindings $findings,
        public int $start,
        public int $end,
        public bool $inTreeOnly = false,
    ) {
    }

    public function holds(int $offset): bool
    {
        return $offset >= $this->start && $offset < $this->end;
    }
}
