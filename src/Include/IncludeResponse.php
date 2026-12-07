<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

/**
 * A host resolver's answer: the text with a stable file id, or a failure. A `SizeExceeded` failure names the file
 * in `id`.
 */
final readonly class IncludeResponse
{
    public function __construct(
        public ?string $text = null,
        public ?string $id = null,
        public ?IncludeFailure $failure = null,
    ) {
    }
}
