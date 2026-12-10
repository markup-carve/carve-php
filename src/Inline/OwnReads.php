<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\Generated\Tables;
use function count;

/**
 * C2-I-089 with C2-I-118, candidate passes: the own readings of the notes an open note that closes swallowed. Read on
 * its own, such a note opens where the outermost note did, so past the cap a closer may pop its `[` in the swallowed
 * reading while its own reading keeps it open.
 *
 * Notes at the same level relative to the openers counted since share a group; the groups form a deque whose front is
 * the last index and whose back is `$bottom`.
 *
 * @internal
 */
final class OwnReads
{
    public bool $on = false;

    /**
     * Open entries below the outermost closing note.
     */
    private int $base = 0;

    private int $shift = 0;

    /**
     * @var array<int, int> Per group its level minus the shift.
     */
    private array $level = [];

    /**
     * @var array<int, int>
     */
    private array $first = [];

    /**
     * @var array<int, int>
     */
    private array $last = [];

    private int $bottom = 0;

    /**
     * @var array<int, int> The offset of each member's `[`.
     */
    private array $starts = [];

    /**
     * @var array<int, int> Per member the next member of its group, or -1.
     */
    private array $next = [];

    public function start(int $base): void
    {
        $this->on = true;
        $this->base = $base;
        $this->drop();
    }

    public function stop(): void
    {
        $this->on = false;
        $this->drop();
    }

    /**
     * An open delimiter takes depth the own readings do not count.
     */
    public function drop(): void
    {
        if ($this->starts === [] && $this->shift === 0) {
            return;
        }
        $this->level = [];
        $this->first = [];
        $this->last = [];
        $this->bottom = 0;
        $this->shift = 0;
        $this->starts = [];
        $this->next = [];
    }

    /**
     * Whether a note's `[` opened with `$open` entries and `$swallowed` swallowed notes open reads on its own.
     */
    public function reads(int $open, int $swallowed): bool
    {
        return $open === $this->base + 1 + $swallowed && $this->ceiling() > 0;
    }

    public function add(int $start): void
    {
        $id = count($this->starts);
        $this->starts[] = $start;
        $this->next[] = -1;
        $front = count($this->level) - 1;
        if (!$this->isEmpty() && $this->level[$front] + $this->shift === 0) {
            $this->next[$this->last[$front]] = $id;
            $this->last[$front] = $id;

            return;
        }
        $this->level[] = -$this->shift;
        $this->first[] = $id;
        $this->last[] = $id;
    }

    public function open(): void
    {
        $this->shift++;
        if ($this->isEmpty()) {
            return;
        }
        $top = $this->ceiling() - $this->shift;
        $back = $this->bottom;
        if ($this->level[$back] <= $top) {
            return;
        }
        $this->level[$back] = $top;
        if ($back + 1 < count($this->level) && $this->level[$back + 1] === $top) {
            $this->next[$this->last[$back + 1]] = $this->first[$back];
            $this->last[$back + 1] = $this->last[$back];
            $this->bottom++;
        }
    }

    public function close(): void
    {
        $front = count($this->level) - 1;
        if (!$this->isEmpty() && $this->level[$front] + $this->shift === 0) {
            array_pop($this->level);
            array_pop($this->first);
            array_pop($this->last);
            if ($this->isEmpty()) {
                $this->level = [];
                $this->first = [];
                $this->last = [];
                $this->bottom = 0;
            }
        }
        $this->shift--;
    }

    /**
     * The `[` of every note no closer popped, as keys.
     *
     * @return array<int, true>
     */
    public function unclosed(): array
    {
        $out = [];
        $groups = count($this->level);
        for ($group = $this->bottom; $group < $groups; $group++) {
            for ($id = $this->first[$group]; $id !== -1; $id = $this->next[$id]) {
                $out[$this->starts[$id]] = true;
            }
        }

        return $out;
    }

    /**
     * The most brackets above a note's `[` before an opener is text.
     */
    private function ceiling(): int
    {
        return max(0, Tables::INLINE_DEPTH - $this->base - 1);
    }

    private function isEmpty(): bool
    {
        return count($this->level) === $this->bottom;
    }
}
