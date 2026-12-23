<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use function count;

/**
 * C2-I-089, C2-I-074: the spans of the notes that are text or of images, to ask whether an offset lies inside one.
 *
 * @internal
 */
final class TextNoteSpans
{
    /**
     * @var array<int>
     */
    private array $starts;

    /**
     * Per entry of `$starts`, the furthest end of the spans up to it.
     *
     * @var array<int>
     */
    private array $reaches = [];

    /**
     * @param array<int, int> $textNotes
     */
    public function __construct(array $textNotes)
    {
        $this->starts = array_keys($textNotes);
        sort($this->starts, SORT_NUMERIC);
        $furthest = -1;
        foreach ($this->starts as $start) {
            $furthest = max($furthest, $textNotes[$start]);
            $this->reaches[] = $furthest;
        }
    }

    /**
     * Whether a span that starts before `$pos` reaches past it, or past `$to` where that is given.
     */
    public function covers(int $pos, ?int $to = null): bool
    {
        $lo = 0;
        $hi = count($this->starts);
        while ($lo < $hi) {
            $mid = ($lo + $hi) >> 1;
            if ($this->starts[$mid] < $pos) {
                $lo = $mid + 1;
            } else {
                $hi = $mid;
            }
        }

        return $lo > 0 && $this->reaches[$lo - 1] > ($to ?? $pos);
    }

    /**
     * The first of the offsets that lies in no span.
     *
     * @param array<int> $offsets
     */
    public function firstOutside(array $offsets): ?int
    {
        sort($offsets);
        $next = 0;
        foreach ($offsets as $offset) {
            while (isset($this->starts[$next]) && $this->starts[$next] < $offset) {
                $next++;
            }
            if ($next === 0 || $this->reaches[$next - 1] <= $offset) {
                return $offset;
            }
        }

        return null;
    }
}
