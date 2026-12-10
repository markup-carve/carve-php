<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Layout;

/**
 * A comment a lazy line carries, by its byte range and text.
 */
final readonly class LazyComment
{
    public function __construct(
        public int $start,
        public int $end,
        public string $value,
    ) {
    }
}
