<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * A supplied table row as it is written, with the marks of its counts (C2-W-145).
 *
 * @internal
 */
final readonly class RowLayout
{
    /**
     * @param array<int, int> $places The place in the written row of each supplied cell.
     * @param int $width The number of cells written.
     * @param array<int, non-empty-array<int|null>> $spans The row spans that start in the row, by the place of their cell:
     *   for each further row, the place of the mark among its supplied cells, null for one that only the count gives.
     */
    public function __construct(public array $places, public int $width, public array $spans)
    {
    }
}
