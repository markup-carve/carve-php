<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

/**
 * The entries that are open at a line start, as the text behind it sees them. Two scans that have the same ones there read
 * the rest alike.
 *
 * @internal
 */
final class OpenStack
{
    /**
     * @param \MarkupCarve\Carve\Inline\OpenEntry|null $top
     * @param string $marks The places of the marks between word characters in front of the line (C2-I-053).
     * @param int $belowImages How many brackets are open below the first image opener; the largest number without one.
     */
    public function __construct(
        private readonly ?OpenEntry $top,
        private readonly string $marks,
        public readonly int $belowImages,
    ) {
    }

    /**
     * Whether two stacks are the same down to where that many brackets are closed, and in the delimiters that are open
     * above the next floor then. Where the rest closes a bracket that is not open, whole stacks have to be the same.
     */
    public function isAlike(self $other, int $closed, bool $whole): bool
    {
        if ($this->marks !== $other->marks) {
            return false;
        }
        $one = $this->top;
        $two = $other->top;
        while ($one !== $two) {
            if (!$whole && $closed === 0 && $this->isFloor($one) && $this->isFloor($two)) {
                return true;
            }
            if ($one === null || $two === null || !$one->isAlike($two)) {
                return false;
            }
            if ($one->role === EntryRole::Bracket) {
                $closed--;
            }
            $one = $one->below;
            $two = $two->below;
        }

        return true;
    }

    private function isFloor(?OpenEntry $entry): bool
    {
        return $entry === null || $entry->role !== EntryRole::Delimiter;
    }
}
