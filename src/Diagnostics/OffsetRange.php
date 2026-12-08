<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

/**
 * Internal engine type.
 *
 * @internal
 */
final readonly class OffsetRange
{
    /**
     * The range of engine offsets that use -1 for none; an end before the start gives the empty range.
     */
    public function __invoke(int $start, int $end): ?ByteRange
    {
        return $start < 0 ? null : new ByteRange($start, max($start, $end));
    }
}
