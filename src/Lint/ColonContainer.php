<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use stdClass;

/**
 * One colon container of the source. The data rules read `width`, `line`, `column` and `kind` by name.
 *
 * @internal
 */
final class ColonContainer extends stdClass
{
    public bool $closed = false;

    public bool $ownClosed = false;

    public function __construct(
        public readonly int $width,
        public readonly int $line,
        public readonly int $column,
        public readonly string $kind,
        public readonly int $start,
        public readonly int $end,
        public readonly string $owner,
        public readonly int $firstLine,
        public readonly int $lastLine,
        public readonly string $path,
    ) {
    }
}
