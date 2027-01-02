<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Block\TableBuilder;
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
     * @param \MarkupCarve\Carve\Writer\TextClusters $clusters
     *
     * @return self
     */
    public function padded(array $widths, TextClusters $clusters): self
    {
        $segments = [];
        foreach ($this->segments as $at => $segment) {
            $segments[] = $segment . str_repeat(' ', $widths[$at] - Width::of($segment, $clusters));
        }

        return new self($this->lead, $segments, $this->tail);
    }

    /**
     * C2-B-169: whether the line splits at other places than between its segments: at a pipe in a verbatim value, or as a
     * backtick of a quoted title pairs with one in a later cell.
     */
    public function splitsOtherwise(): bool
    {
        $line = Shape::PIPE . implode(Shape::PIPE, $this->segments) . Shape::PIPE;

        return count(TableBuilder::split($line, 0, strlen($line))['seps'] ?? []) !== count($this->segments);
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
