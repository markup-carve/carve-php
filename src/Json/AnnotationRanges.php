<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use JsonSerializable;

/**
 * The annotation-range sidecar of `decodeTree()` and `validateTree()` (C2-T-005, C2-A-203): ranges over an unchanged
 * tree. `AnnotationRangesReader` reads the sidecar's JSON text; `json_encode()` gives it back.
 */
final readonly class AnnotationRanges implements JsonSerializable
{
    /**
     * @param array<\MarkupCarve\Carve\Json\AnnotationRange> $ranges
     */
    public function __construct(public array $ranges)
    {
        $this->checkList($ranges);
    }

    /**
     * @return array{ranges: array<\MarkupCarve\Carve\Json\AnnotationRange>}
     */
    public function jsonSerialize(): array
    {
        return ['ranges' => $this->ranges];
    }

    /**
     * @param array<object> $ranges Declared `AnnotationRange`; PHP does not check the items of an array.
     *
     * @throws \MarkupCarve\Carve\Json\CarveTreeError
     */
    private function checkList(array $ranges): void
    {
        if (!array_is_list($ranges)) {
            throw new CarveTreeError('/ranges', TreeErrorReason::InvalidAnnotations, 'annotation-range-schema');
        }
        foreach ($ranges as $index => $range) {
            if (!$range instanceof AnnotationRange) {
                throw new CarveTreeError('/ranges/' . $index, TreeErrorReason::InvalidAnnotations, 'annotation-range-schema');
            }
        }
    }
}
