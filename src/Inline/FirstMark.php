<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

/**
 * How the scan with every caret pair open stands where a part of a content ends (C2-I-089). It may leave other entries open
 * than the later scans do, and the one over the next part goes on from there (C2-I-118).
 *
 * @internal
 */
final readonly class FirstMark
{
    /**
     * @param \MarkupCarve\Carve\Inline\ScanMark $scan
     * @param int $room How many more entries may be open.
     * @param int $met The last `%%` that the scan met and that is not settled, or -1.
     */
    public function __construct(public ScanMark $scan, public int $room, public int $met)
    {
    }

    /**
     * How many brackets are open above the last open note, or in all without one.
     */
    public function above(): int
    {
        $above = 0;
        foreach (array_reverse($this->scan->frames) as $frame) {
            if ($frame[0] === Scanner::F_FOOTNOTE) {
                break;
            }
            $above++;
        }

        return $above;
    }

    /**
     * Whether one of the notes is open here.
     */
    public function hasOpenNote(TextNotes $notes): bool
    {
        foreach ($this->scan->frames as $frame) {
            if ($frame[0] === Scanner::F_FOOTNOTE && $notes->has($frame[2])) {
                return true;
            }
        }

        return false;
    }
}
