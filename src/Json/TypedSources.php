<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Block\JoinedText;
use MarkupCarve\Carve\Block\OwnLines;
use MarkupCarve\Carve\Engine;
use MarkupCarve\Carve\Lint\LabelAnswers;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Option\HeadingIds;
use WeakMap;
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
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node\Document, \MarkupCarve\Carve\Json\ParseOrigin>|null
     */
    private static ?WeakMap $sources = null;

    /**
     * The engine tree a document of `parse()` was read from. It keeps facts the AST JSON does not carry, such as the
     * include file a reference's definition came from.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node\Document, \MarkupCarve\Carve\Node>|null
     */
    private static ?WeakMap $engineTrees = null;

    /**
     * The heading id value an engine tree was resolved with, for a document read from it without its parse: an export
     * that infers the value from the ids takes it when the ids fit several values (C2-H-131).
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node\Document, \MarkupCarve\Carve\Option\HeadingIds>|null
     */
    private static ?WeakMap $resolvedHeadingIds = null;

    /**
     * The answers of the label lint on a prepared parse (carve-php#7706).
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node\Document, \MarkupCarve\Carve\Lint\LabelAnswers>|null
     */
    private static ?WeakMap $labelAnswers = null;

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
     * @param \MarkupCarve\Carve\Block\JoinedText|null $joinedText See ParseOrigin.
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
        ?JoinedText $joinedText = null,
    ): void {
        self::$sources ??= new WeakMap();
        self::$sources[$doc] = new ParseOrigin(
            $source,
            $headingIds,
            $includes,
            $snippets,
            $includeSources,
            $rendered,
            $ownLines,
            $quotes,
            $joinedText,
        );
    }

    public static function rememberResolvedHeadingIds(Document $doc, HeadingIds $headingIds): void
    {
        self::$resolvedHeadingIds ??= new WeakMap();
        self::$resolvedHeadingIds[$doc] = $headingIds;
    }

    public static function resolvedHeadingIds(Document $doc): ?HeadingIds
    {
        return self::$resolvedHeadingIds[$doc] ?? null;
    }

    /**
     * The origin of a document `parse()` returned; null for any other document. A readonly document cannot change, so
     * the results of its typed parse stand for a render with the same heading id mode.
     */
    public static function origin(Document $doc): ?ParseOrigin
    {
        return self::$sources !== null && isset(self::$sources[$doc]) ? self::$sources[$doc] : null;
    }

    public static function labelAnswers(Document $doc): LabelAnswers
    {
        self::$labelAnswers ??= new WeakMap();

        return self::$labelAnswers[$doc] ??= new LabelAnswers();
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
            self::$engineTrees ??= new WeakMap();
            self::$engineTrees[$typed] = Engine::rememberSource($doc, $source);
        }

        return $typed;
    }
}
