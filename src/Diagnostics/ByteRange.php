<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

use InvalidArgumentException;

/**
 * Internal engine type.
 *
 * @internal
 */
final readonly class ByteRange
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
    public function toArray(): array
    {
        return ['startOffset' => $this->startOffset, 'endOffset' => $this->endOffset];
    }
}
