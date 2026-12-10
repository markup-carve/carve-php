<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Include;

use MarkupCarve\Carve\Block\TypedPositions;
use MarkupCarve\Carve\Diagnostics\TypedFindingOrigin;
use MarkupCarve\Carve\Resolve\TypedDefinitions;

/**
 * What the parse of an included file inherits from the file that includes it (C2-N-019, C2-N-020).
 *
 * @internal
 */
final readonly class TypedIncludedSource
{
    /**
     * @param array<string, string> $abbreviations Folded terms of the including files, with their expansions.
     * @param array<string, true> $linkKeys Folded link keys of the including files.
     * @param \MarkupCarve\Carve\Diagnostics\TypedFindingOrigin $origin
     * @param \MarkupCarve\Carve\Block\TypedPositions $positions
     * @param \MarkupCarve\Carve\Resolve\TypedDefinitions $scope
     * @param bool $standalone Resolve and close the file on its own, to find a section in it (C2-N-025).
     */
    public function __construct(
        public array $abbreviations,
        public array $linkKeys,
        public TypedFindingOrigin $origin,
        public TypedPositions $positions,
        public TypedDefinitions $scope,
        public bool $standalone = false,
    ) {
    }
}
