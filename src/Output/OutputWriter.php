<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Output;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Options;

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
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree A tree of `Carve::parse()` or `Carve::decodeTree()`.
     * @param \MarkupCarve\Carve\Options|null $options
     */
    public function write(Document $tree, ?Options $options = null): string;
}
