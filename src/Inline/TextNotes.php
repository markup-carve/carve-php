<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use function count;

/**
 * C2-I-089: the notes that are text, each with the end of the span in which its caret pairs are ordinary brackets. One
 * that never closed holds only its `^[`.
 *
 * @internal
 */
final class TextNotes
{
    /**
     * @var array<int, int> The end of each span, by the caret of its note.
     */
    private array $ends = [];

    /**
     * The carets in source order, and up to each the furthest end: of the earlier passes, and of the current one.
     *
     * @var array<int>
     */
    private array $starts = [];

    /**
     * @var array<int>
     */
    private array $reach = [];

    /**
     * @var array<int>
     */
    private array $newStarts = [];

    /**
     * @var array<int>
     */
    private array $newReach = [];

    /**
     * @param self|null $around The notes that are text for the scan which this one reads ahead of.
     */
    public function __construct(private readonly ?self $around = null)
    {
    }

    public function isEmpty(): bool
    {
        return $this->ends === [] && ($this->around === null || $this->around->isEmpty());
    }

    /**
     * The carets of the notes that never closed.
     *
     * @return array<int>
     */
    public function unclosed(): array
    {
        return array_keys(array_filter($this->ends, static fn (int $end, int $start): bool => $end === $start + 1, ARRAY_FILTER_USE_BOTH));
    }

    /**
     * Adds the note at a caret, with the close it had while every caret pair opened, or -1. A pass adds in source order.
     */
    public function add(int $start, int $close): void
    {
        $end = $close < 0 ? $start + 1 : $close;
        $this->ends[$start] = $end;
        $this->newStarts[] = $start;
        $last = end($this->newReach);
        $this->newReach[] = $last === false ? $end : max($last, $end);
    }

    /**
     * The next pass starts again from the front.
     */
    public function endPass(): void
    {
        ksort($this->ends, SORT_NUMERIC);
        $this->starts = array_keys($this->ends);
        $this->reach = [];
        $this->newStarts = [];
        $this->newReach = [];
        $reach = -1;
        foreach ($this->ends as $end) {
            $reach = max($reach, $end);
            $this->reach[] = $reach;
        }
    }

    public function has(int $start): bool
    {
        return isset($this->ends[$start]) || ($this->around !== null && $this->around->has($start));
    }

    /**
     * C2-I-118: whether the note at a caret never closed. Read as text it still bounds what was read inside it.
     */
    public function neverClosed(int $start): bool
    {
        return isset($this->ends[$start])
            ? $this->ends[$start] === $start + 1 : $this->around !== null && $this->around->neverClosed($start);
    }

    /**
     * Whether an offset stands inside a span.
     */
    public function covers(int $at): bool
    {
        return $this->reaches($this->starts, $this->reach, $at) || $this->reaches($this->newStarts, $this->newReach, $at)
            || ($this->around !== null && $this->around->covers($at));
    }

    /**
     * @param array<int> $starts
     * @param array<int> $reach
     * @param int $at
     */
    private function reaches(array $starts, array $reach, int $at): bool
    {
        $low = 0;
        $high = count($starts);
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if ($starts[$middle] < $at) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low > 0 && $reach[$low - 1] > $at;
    }
}
