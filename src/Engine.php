<?php

declare(strict_types=1);

namespace MarkupCarve\Carve;

use MarkupCarve\Carve\Generated\Tables;
use WeakMap;

/**
 * The engine operations on the internal tree with array options, behind the typed `Carve` facade.
 *
 * @internal
 */
final class Engine
{
    use ParseOperations;
    use OutputOperations;
    use TreeOperations;

    /**
     * The specification this engine implements, and the commit of markup-carve/carve it pins.
     *
     * @var array{version: string, commit: string}
     */
    public const SPEC_VERSION = Tables::SPEC_VERSION;

    /**
     * The node types of the pinned tree schema: those a document holds as blocks, and those a paragraph holds.
     *
     * @var array{block: array<string>, inline: array<string>}
     */
    public const NODE_TYPES = Tables::NODE_TYPES;

    /**
     * The source of each tree `parse()` returned, so `render()` of that tree keeps its source lines.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Node, string>|null
     */
    private static ?WeakMap $sources = null;
}
