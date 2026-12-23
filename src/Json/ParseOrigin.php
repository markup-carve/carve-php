<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Block\ContentLines;
use MarkupCarve\Carve\Block\JoinedText;
use MarkupCarve\Carve\Block\OwnLines;
use MarkupCarve\Carve\Option\HeadingIds;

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
     * @param \MarkupCarve\Carve\Option\HeadingIds|null $headingIds
     * @param bool $includes
     * @param bool $snippets False only when the parse saw no snippet definition or use.
     * @param array<string, string> $includeSources The text of each expanded include file, by id.
     * @param array<string>|null $rendered The extensions with a renderer that an engine parse with extensions resolved
     *   the tree with, by name and version; a render resolves it alike only with the same set (C2-X-032).
     * @param \MarkupCarve\Carve\Block\OwnLines|null $ownLines The own lines of the captioned blocks of a parse with
     *   positions (C2-H-062).
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes The quote glyphs its heading ids
     *   resolved with, those of the render it was parsed for.
     * @param \MarkupCarve\Carve\Block\JoinedText|null $joinedText The pieces of the joined table texts of a parse with
     *   positions.
     * @param \MarkupCarve\Carve\Block\ContentLines|null $contentLines The lines of the contents of a parse with positions.
     */
    public function __construct(
        public ?string $source,
        public ?HeadingIds $headingIds,
        public bool $includes = false,
        public bool $snippets = true,
        public array $includeSources = [],
        public ?array $rendered = null,
        public ?OwnLines $ownLines = null,
        public ?array $quotes = null,
        public ?JoinedText $joinedText = null,
        public ?ContentLines $contentLines = null,
    ) {
    }
}
