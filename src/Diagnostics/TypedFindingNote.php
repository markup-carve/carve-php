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
    public function __construct(
        public Frame $frame,
        public DiagnosticCode $code,
        public int $from = -1,
        public ?string $message = null,
        public ?ByteRange $range = null,
        public ?TypedFindingOrigin $origin = null,
    ) {
    }
}
