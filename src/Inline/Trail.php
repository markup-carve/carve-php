<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

/**
 * A pass beside the one in the note of a `NoteWalk`: where it starts next.
 *
 * @internal
 */
final class Trail
{
    public ScanMark $mark;

    public ?ScanMark $next = null;

    /**
     * The last place that the pass came to in front of the mark in the note: its next mark is made there.
     */
    public int $goal = -1;

    public function __construct(ScanMark $mark)
    {
        $this->mark = $mark;
    }

    /**
     * The `%%` at an offset is settled next.
     */
    public function advance(int $at): void
    {
        if ($this->next !== null && $this->next->at <= $at) {
            $this->mark = $this->next;
            $this->next = null;
        }
    }
}
