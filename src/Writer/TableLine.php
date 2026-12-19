<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Generated\WriterBlocks as Shape;

/**
 * One written line of a pipe table: a row (`|`) or a continuation row (`+`), its cell segments and the row attributes
 * glued behind the closing pipe (C2-W-065, C2-W-067).
 *
 * @internal
 */
final readonly class TableLine
{
    /**
     * @param string $lead
     * @param array<string> $segments
     * @param string $tail
     */
    public function __construct(public string $lead, public array $segments, public string $tail = '')
    {
    }

    /**
     * The line with each segment padded to the width of its column (C2-W-118).
     *
     * @param array<int> $widths
     */
    public function padded(array $widths): self
    {
        $segments = [];
        foreach ($this->segments as $at => $segment) {
            $segments[] = $segment . str_repeat(' ', $widths[$at] - Width::of($segment));
        }

        return new self($this->lead, $segments, $this->tail);
    }

    public function joined(): string
    {
        return $this->lead . implode(Shape::PIPE, $this->segments) . Shape::PIPE . $this->tail;
    }

    /**
     * A continuation row whose fragments are all empty.
     */
    public function blankContinuation(): bool
    {
        return $this->lead === Shape::CONTINUE && trim(implode('', $this->segments)) === '';
    }
}
