<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Generated\Option\HeadingIds;
use MarkupCarve\Carve\Node;
use WeakMap;

/**
 * The source of each readonly tree `Carve::parse()` returned, so a later render or export of that tree keeps its
 * source lines, and the engine tree of a readonly document.
 *
 * @internal
 */
final class TypedSources
{
    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Generated\Document, \MarkupCarve\Carve\Json\ParseOrigin>|null
     */
    private static ?WeakMap $sources = null;

    /**
     * The engine tree a document of `parse()` was read from. It keeps facts the AST JSON does not carry, such as the
     * include file a reference's definition came from.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Generated\Document, \MarkupCarve\Carve\Node>|null
     */
    private static ?WeakMap $engineTrees = null;

    public static function remember(
        Document $doc,
        ?string $source,
        ?HeadingIds $headingIds = null,
        bool $includes = false,
        bool $snippets = true,
    ): void {
        self::$sources ??= new WeakMap();
        self::$sources[$doc] = new ParseOrigin($source, $headingIds, $includes, $snippets);
    }

    /**
     * The origin of a document `parse()` returned; null for any other document. A readonly document cannot change, so
     * the results of its typed parse stand for a render with the same heading id mode.
     */
    public static function origin(Document $doc): ?ParseOrigin
    {
        return self::$sources !== null && isset(self::$sources[$doc]) ? self::$sources[$doc] : null;
    }

    /**
     * The engine tree of a readonly document; a document of `parse()` keeps its source.
     */
    public static function internal(Document $doc): Node
    {
        if (self::$engineTrees !== null && isset(self::$engineTrees[$doc])) {
            return self::$engineTrees[$doc];
        }
        $node = TypedTree::toInternal($doc);
        $source = self::origin($doc)?->source;
        if ($source === null) {
            return $node;
        }
        // The engine copies a tree with a source before it changes anything, so the readonly document's engine form
        // can serve every later call; a tree without one is read, which takes its packed positions.
        self::$engineTrees ??= new WeakMap();

        return self::$engineTrees[$doc] = Engine::rememberSource($node, $source);
    }

    /**
     * Source text as it is, or the engine tree of a readonly document.
     */
    public static function input(Document|string $input): Node|string
    {
        return is_string($input) ? $input : self::internal($input);
    }

    /**
     * The readonly form of an engine tree; with a source its positions carry lines and columns and it is remembered,
     * with the heading id mode of a parse whose includes the readonly renderer can write.
     */
    public static function typed(Node $doc, ?string $source, ?HeadingIds $headingIds = null, bool $snippets = true): Document
    {
        $typed = TypedTree::fromInternal($doc, $source);
        if ($source !== null) {
            self::remember($typed, $source, $headingIds, $headingIds !== null, $snippets);
            self::$engineTrees ??= new WeakMap();
            self::$engineTrees[$typed] = Engine::rememberSource($doc, $source);
        }

        return $typed;
    }
}
