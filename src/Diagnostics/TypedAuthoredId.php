<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

use MarkupCarve\Carve\Block\Frame;

/**
 * One authored ID held until its block has a readonly node and a document-order path.
 *
 * @internal
 */
final readonly class TypedAuthoredId
{
    public function __construct(
        public Frame $frame,
        public string $id,
        public ?ByteRange $range,
        public ?TypedFindingOrigin $origin = null,
        public bool $inTreeOnly = false,
    ) {
    }

    public function order(): int
    {
        if ($this->range !== null) {
            return $this->range->startOffset;
        }

        return $this->frame->start;
    }
}
