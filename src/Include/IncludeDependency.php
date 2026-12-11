<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

use MarkupCarve\Carve\Diagnostics\ByteRange;

/**
 * One include node of a tree (C2-N-083, C2-N-084): its path as written, the id of its including file (null for the top
 * level without an `includeFile`), its file if read, and when asked for and the node has a position, the byte range of
 * the directive in its including file.
 */
final readonly class IncludeDependency
{
    public function __construct(
        public string $path,
        public ?string $from,
        public ?string $file,
        public bool $read,
        public ?ByteRange $range = null,
    ) {
    }
}
