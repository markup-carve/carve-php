<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\Generated\Document;

/**
 * The tree of a ProseMirror document with where its nodes came from: for each top-level block the index of the loaded
 * block (null for a block the editor added), and by tree path the JSON pointer of the ProseMirror node or mark.
 */
final readonly class ProseMirrorTree
{
    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document $tree
     * @param array<int|null> $origins
     * @param array<string, string> $pointers
     */
    public function __construct(
        public Document $tree,
        public array $origins,
        public array $pointers,
    ) {
    }
}
