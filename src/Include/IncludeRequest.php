<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

use MarkupCarve\Carve\Ast\Value\IncludeNodeOptions;

/**
 * What a host resolver is asked for (C2-N-008): the `path` as written, the directive's options and section, `from`
 * the id of the including file (null for the top-level document) and `budget` the bytes left of the size cap
 * (C2-N-065).
 */
final readonly class IncludeRequest
{
    public function __construct(
        public string $path,
        public int $budget,
        public ?IncludeNodeOptions $options = null,
        public ?string $section = null,
        public ?string $from = null,
    ) {
    }
}
