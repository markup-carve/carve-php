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
    public function __construct(public TypedFindings $findings, public int $start, public int $end)
    {
    }

    public function holds(int $offset): bool
    {
        return $offset >= $this->start && $offset < $this->end;
    }
}
