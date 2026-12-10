<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

use MarkupCarve\Carve\Block\Frame;

/**
 * One finding held against an open block until its readonly node has a final tree path.
 *
 * @internal
 */
final readonly class TypedFindingNote
{
    /**
     * @param \MarkupCarve\Carve\Block\Frame $frame
     * @param \MarkupCarve\Carve\Diagnostics\DiagnosticCode $code
     * @param int $from
     * @param string|null $message
     * @param \MarkupCarve\Carve\Diagnostics\ByteRange|null $range
     * @param \MarkupCarve\Carve\Diagnostics\TypedFindingOrigin|null $origin
     * @param bool $detached The block is not in the tree (a section include left it out): the finding has no path.
     */
    public function __construct(
        public Frame $frame,
        public DiagnosticCode $code,
        public int $from = -1,
        public ?string $message = null,
        public ?ByteRange $range = null,
        public ?TypedFindingOrigin $origin = null,
        public bool $detached = false,
    ) {
    }
}
