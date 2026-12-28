<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\Generated\Tables;
use function count;

/**
 * C2-I-074: the line starts of a scan behind which no bracket closes that is open there. What follows one reads the same
 * behind any front that leaves an image open, so a later scan knows there that its open images stay open.
 *
 * @internal
 */
final class OpenLines
{
    /**
     * The line starts so far, with ascending depths.
     *
     * @var array<int>
     */
    private array $starts = [];

    /**
     * @var array<int> The open brackets at each.
     */
    private array $depths = [];

    /**
     * @var array<int, int> The open entries at each line start, by its offset, in the order of `$starts`.
     */
    private array $entries = [];

    /**
     * The most entries that were open where the scan read an opener.
     */
    private int $peak = 0;

    public function start(int $at, int $brackets, int $entries): void
    {
        $this->starts[] = $at;
        $this->depths[] = $brackets;
        $this->entries[$at] = $entries;
    }

    /**
     * A closing bracket leaves that many brackets open, or -1 where none was.
     */
    public function close(int $depth): void
    {
        for ($last = count($this->depths) - 1; $last >= 0 && $this->depths[$last] > $depth; $last--) {
            array_pop($this->depths);
            unset($this->entries[array_pop($this->starts)]);
        }
    }

    /**
     * The scan reached the end of the content.
     */
    public function finish(int $peak): void
    {
        $this->peak = $peak;
    }

    public function has(int $at): bool
    {
        return isset($this->entries[$at]);
    }

    /**
     * Whether what is open at a line start stays open behind it for a scan with room for that many more entries: as many
     * as this scan had there, or enough for all it opened where it found room for every opener (C2-I-118).
     */
    public function staysOpen(int $at, int $room): bool
    {
        $entries = $this->entries[$at] ?? null;

        if ($entries === null) {
            return false;
        }

        return $room === Tables::INLINE_DEPTH - $entries
            || ($this->peak < Tables::INLINE_DEPTH && $this->peak - $entries < $room);
    }
}
