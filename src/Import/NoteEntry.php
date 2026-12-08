<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * A note section item and the carriers accepted for it.
 *
 * @internal
 */
final readonly class NoteEntry
{
    public function __construct(
        public HtmlNode $item,
        public ?string $label,
        public bool $inline,
    ) {
    }
}
