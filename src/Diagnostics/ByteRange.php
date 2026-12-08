<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

use InvalidArgumentException;
use JsonSerializable;

/**
 * The `range` of a diagnostic or include site (C2-T-020): half-open, in UTF-8 bytes of the file it is counted in.
 */
final readonly class ByteRange implements JsonSerializable
{
    public function __construct(public int $startOffset, public int $endOffset)
    {
        if ($startOffset < 0 || $endOffset < $startOffset) {
            throw new InvalidArgumentException('invalid diagnostic byte range');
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
