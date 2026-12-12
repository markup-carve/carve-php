<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Block\OwnLines;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Option\HeadingIds;
use function is_string;

/**
 * The source of each readonly tree `Carve::parse()` returned, so a later render or export of that tree keeps its
 * source lines, and the engine tree of a readonly document.
 *
 * @internal
 */
final class TypedSources
{
    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param string|null $source
     * @param \MarkupCarve\Carve\Option\HeadingIds|null $headingIds
     * @param bool $includes
     * @param bool $snippets False only when the parse saw no snippet definition or use.
     * @param array<string, string> $includeSources The text of each expanded include file, by id.
     * @param array<string>|null $rendered See ParseOrigin.
     * @param \MarkupCarve\Carve\Block\OwnLines|null $ownLines See ParseOrigin.
     * @param array{0: string, 1: string, 2: string, 3: string, 4: string}|null $quotes See ParseOrigin.
     */
    public static function remember(
        Document $doc,
        ?string $source,
        ?HeadingIds $headingIds = null,
        bool $includes = false,
        bool $snippets = true,
        array $includeSources = [],
        ?array $rendered = null,
        ?OwnLines $ownLines = null,
        ?array $quotes = null,
    ): void {
        $doc->context()->origin = new ParseOrigin(
            $source,
            $headingIds,
            $includes,
            $snippets,
            $includeSources,
            $rendered,
            $ownLines,
            $quotes,
        );
    }

    public static function rememberResolvedHeadingIds(Document $doc, HeadingIds $headingIds): void
    {
        $doc->context()->resolvedHeadingIds = $headingIds;
    }

    public static function resolvedHeadingIds(Document $doc): ?HeadingIds
    {
        return $doc->context()->resolvedHeadingIds;
    }

    /**
     * The origin of a document `parse()` returned; null for any other document. A readonly document cannot change, so
     * the results of its typed parse stand for a render with the same heading id mode.
     */
    public static function origin(Document $doc): ?ParseOrigin
    {
        return $doc->context()->origin;
    }

    /**
     * The engine tree of a readonly document; a document of `parse()` keeps its source.
     */
    public static function internal(Document $doc): Node
    {
        if ($doc->context()->engineTree !== null) {
            return $doc->context()->engineTree;
        }

        $node = TypedTree::toInternal($doc);
        $origin = self::origin($doc);
        if ($origin?->ownLines !== null) {
            (new EngineOwnStarts($origin->ownLines))->apply($node);
        }
        // The engine reads each expanded include as a definition scope of its own only with the files' texts.
        $node->includeSources = $origin->includeSources ?? [];
        $source = $origin?->source;
        if ($source === null) {
            return $node;
        }

        // The engine copies a tree with a source before it changes anything, so the readonly document's engine form
        // can serve every later call; a tree without one is read, which takes its packed positions.
        return $doc->context()->engineTree = Engine::rememberSource($node, $source);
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
     *
     * @param \MarkupCarve\Carve\Node $doc
     * @param string|null $source
     * @param \MarkupCarve\Carve\Option\HeadingIds|null $headingIds
     * @param bool $snippets
     * @param array<string>|null $rendered The extensions with a renderer the parse resolved with (ParseOrigin).
     */
    public static function typed(
        Node $doc,
        ?string $source,
        ?HeadingIds $headingIds = null,
        bool $snippets = true,
        ?array $rendered = null,
    ): Document {
        $typed = TypedTree::fromInternal($doc, $source);
        if ($source !== null) {
            self::remember($typed, $source, $headingIds, $headingIds !== null, $snippets, rendered: $rendered);
            $typed->context()->engineTree = Engine::rememberSource($doc, $source);
        }

        return $typed;
    }
}
