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
     * @param array<int, non-empty-array<int|null>> $columnSpans The column spans of the row in the same form.
     * @param array<int, true> $columnMarks The places in the written row of its `<` marks.
     */
    public function __construct(
        public array $places,
        public int $width,
        public array $spans,
        public array $columnSpans,
        public array $columnMarks,
    ) {
    }
}
