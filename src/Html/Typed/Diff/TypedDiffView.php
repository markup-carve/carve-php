<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Html\Typed\TypedCopyCarriers;
use MarkupCarve\Carve\Html\Typed\TypedResolution;

/**
 * One side of a diff: the render view of its tree, and the definitions its marks and references resolved to, which a
 * fragment of the view does not hold.
 *
 * @internal
 */
final readonly class TypedDiffView
{
    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $document
     * @param \MarkupCarve\Carve\Html\Typed\TypedResolution $resolution
     * @param bool $includes
     * @param \MarkupCarve\Carve\Html\Typed\TypedCopyCarriers|null $carriers The roundtrip carriers of the expanded uses (C2-H-215).
     */
    public function __construct(
        public Document $document,
        public TypedResolution $resolution,
        public bool $includes,
        public ?TypedCopyCarriers $carriers = null,
    ) {
    }
}
