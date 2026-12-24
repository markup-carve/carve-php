<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Diagnostics\Findings;
use MarkupCarve\Carve\Resolve\Facts;

/**
 * The resolved view of a render after the heading shift and the document transforms, with what its HTML and findings need.
 *
 * @internal
 */
final readonly class TransformedView
{
    /**
     * @param \MarkupCarve\Carve\Node $doc
     * @param string|null $source
     * @param \MarkupCarve\Carve\Resolve\Facts|null $facts
     * @param \MarkupCarve\Carve\Diagnostics\Findings $findings The parse findings of a source.
     * @param \MarkupCarve\Carve\Node $findingsRoot The tree whose nodes the parse findings name.
     * @param array<\MarkupCarve\Carve\Diagnostics\Diagnostic> $failures The failed transforms.
     * @param \MarkupCarve\Carve\Node|null $shiftAbove The first heading the shift raised above level 6.
     * @param string|null $shiftPath Its place before the transforms.
     */
    public function __construct(
        public Node $doc,
        public ?string $source,
        public ?Facts $facts,
        public Findings $findings,
        public Node $findingsRoot,
        public array $failures,
        public ?Node $shiftAbove,
        public ?string $shiftPath,
    ) {
    }
}
