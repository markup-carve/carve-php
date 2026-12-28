<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Inline\Image;
use Djot\Node\Inline\Link;

/**
 * A reference link or image with the source range of its label and attributes.
 *
 * @internal
 */
final class DjotInlineReference
{
    public function __construct(
        public readonly Link|Image $node,
        public readonly string $key,
        public readonly int $start,
        public readonly int $labelEnd,
        public int $end,
    ) {
    }
}
