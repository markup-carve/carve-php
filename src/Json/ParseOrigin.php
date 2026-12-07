<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Generated\Option\HeadingIds;

/**
 * Where a readonly document of `Carve::parse()` came from: its source when positions were kept, the heading id mode
 * it was resolved with (null after an engine parse that may hold what the readonly renderer does not read), and
 * whether includes were expanded into it.
 *
 * @internal
 */
final readonly class ParseOrigin
{
    /**
     * @param string|null $source
     * @param \MarkupCarve\Carve\Generated\Option\HeadingIds|null $headingIds
     * @param bool $includes
     * @param bool $snippets False only when the parse saw no snippet definition or use.
     * @param array<string, string> $includeSources The text of each expanded include file, by id.
     */
    public function __construct(
        public ?string $source,
        public ?HeadingIds $headingIds,
        public bool $includes = false,
        public bool $snippets = true,
        public array $includeSources = [],
    ) {
    }
}
