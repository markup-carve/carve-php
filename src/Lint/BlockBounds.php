<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use stdClass;

/**
 * The source span of a block no rule reads, kept for line ownership and colon containers.
 *
 * @internal
 */
final class BlockBounds extends stdClass
{
    public function __construct(
        public string $type,
        public string $path,
        public int $start,
        public int $end,
        public int $opener_start,
        public ?string $opener_text = null,
        public Line|LineRecord|null $line = null,
        public Line|LineRecord|null $last_line = null,
    ) {
    }
}
