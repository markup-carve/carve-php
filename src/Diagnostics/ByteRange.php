<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

use JsonSerializable;
use MarkupCarve\Carve\CarveOptionError;

/**
 * The `range` of a diagnostic or include site (C2-T-020): half-open, in UTF-8 bytes of the file it is counted in.
 */
final readonly class ByteRange implements JsonSerializable
{
    /**
     * @throws \MarkupCarve\Carve\CarveOptionError For a negative start or an end before the start.
     */
    public function __construct(public int $startOffset, public int $endOffset)
    {
        if ($startOffset < 0) {
            throw new CarveOptionError('range', 'the start is negative', below: '/startOffset');
        }
        if ($endOffset < $startOffset) {
            throw new CarveOptionError('range', 'the end lies before the start', below: '/endOffset');
        }
    }

    /**
     * @return array{startOffset: int, endOffset: int}
     */
    public function jsonSerialize(): array
    {
        return ['startOffset' => $this->startOffset, 'endOffset' => $this->endOffset];
    }
}
