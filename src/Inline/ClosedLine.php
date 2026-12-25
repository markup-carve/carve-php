<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

/**
 * A line of a scan that no later bracket reached back into, with the `%%` that were kept on it (C2-I-074).
 *
 * @internal
 */
final readonly class ClosedLine
{
    /**
     * @param int $end The offset of the line end. An atom that crosses an earlier line end makes that line a part of this one.
     * @param int $depth The open brackets at the line end.
     * @param int $from The number of the first `%%` kept on the line.
     * @param int $to One more than the number of the last.
     * @param int $reopened The most entries that the text behind such a `%%` closes and a comment there leaves open.
     * @param bool $opens Whether that text leaves entries open that a comment there never opens.
     */
    public function __construct(
        public int $end,
        public int $depth,
        public int $from,
        public int $to,
        public int $reopened,
        public bool $opens,
    ) {
    }
}
