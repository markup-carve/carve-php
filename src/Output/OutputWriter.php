<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Output;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Generated\Options;

/**
 * A writer of one output target. It reads a tree and the typed options; it validates its own options and throws
 * `CarveOptionError` for one it does not take.
 */
interface OutputWriter
{
    /**
     * The target name, unique in a registry: `html`, `carve`, `markdown`, `plain`, `ansi` or a host's own.
     *
     * @return string
     */
    public function target(): string;

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\Document $tree A tree of `Carve::parse()` or `Carve::decodeTree()`.
     * @param \MarkupCarve\Carve\Generated\Options|null $options
     */
    public function write(Document $tree, ?Options $options = null): string;
}
