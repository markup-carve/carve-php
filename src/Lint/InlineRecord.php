<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use stdClass;

/**
 * One inline node as the data rules read it; declared fields for the same reason as {@see LineRecord}.
 *
 * @internal
 */
final class InlineRecord extends stdClass
{
    public bool $glob_slash = false;

    public bool $has_attrs = false;

    public mixed $node = null;

    public mixed $nodeSource = null;

    public function __construct(
        public string $type,
        public string $path,
        public string $parent,
        public string $leaf,
        public int $start,
        public int $end,
        public string $text,
    ) {
    }
}
