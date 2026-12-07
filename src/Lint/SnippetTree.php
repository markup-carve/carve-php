<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\Heading;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Generated\InlineExtension;
use MarkupCarve\Carve\Ast\Generated\SnippetDefinition;
use MarkupCarve\Carve\Ast\Generated\SnippetUse;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\Metadata;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Resolve\Walk;

/**
 * The snippet facts of a readonly tree the snippet rules read: the registry (C2-N-090), the names uses name
 * (C2-N-096) and the first use that names a heading (C2-B-236).
 *
 * @internal
 */
final class SnippetTree
{
    /**
     * The blocks that hold no include, so no definition below them counts for the registry.
     *
     * @var array<string, true>
     */
    private const HOLDS_NO_INCLUDE = [
        'paragraph' => true,
        'heading' => true,
        'code_block' => true,
        'comment' => true,
        'raw_block' => true,
        'thematic_break' => true,
        'line_block' => true,
        'snippet_use' => true,
    ];

    /**
     * The inlines whose content is not heading text, so a snippet use inside them does not name the heading.
     *
     * @var array<string, true>
     */
    private const NO_HEADING_TEXT = [
        NodeType::FootnoteRef->value => true,
        NodeType::InlineFootnote->value => true,
        NodeType::Xref->value => true,
        NodeType::Symbol->value => true,
        NodeType::RawInline->value => true,
        NodeType::CriticComment->value => true,
        NodeType::Comment->value => true,
        NodeType::CitationGroup->value => true,
    ];

    /**
     * The first definition of each name in document order, includes expanded in place.
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Generated\SnippetDefinition>
     */
    public static function registry(Document $document): array
    {
        $registry = [];
        self::register($document->children, $registry);

        return $registry;
    }

    /**
     * @param array<mixed> $nodes
     * @param array<string, \MarkupCarve\Carve\Ast\Generated\SnippetDefinition> $registry
     */
    private static function register(array $nodes, array &$registry): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof SnippetDefinition) {
                $registry[$node->name] ??= $node;

                continue;
            }
            if (!$node instanceof Node || self::holdsNoDefinition($node)) {
                continue;
            }
            foreach (self::lists($node) as $list) {
                self::register($list, $registry);
            }
        }
    }

    private static function holdsNoDefinition(Node $node): bool
    {
        return $node instanceof IncludeNode ? $node->children === null : isset(self::HOLDS_NO_INCLUDE[$node->type()->value]);
    }

    /**
     * The names every authored use names, those inside definitions included.
     *
     * @return array<string, true>
     */
    public static function usedNames(Document $document): array
    {
        $names = [];
        $pending = [$document];
        while ($pending !== []) {
            $node = array_pop($pending);
            if (!$node instanceof Node) {
                continue;
            }
            if ($node instanceof SnippetUse) {
                $names[$node->name] = true;
            }
            foreach (self::lists($node) as $list) {
                array_push($pending, ...$list);
            }
        }

        return $names;
    }

    public static function hasId(Node $node): bool
    {
        $attrs = property_exists($node, 'attrs') ? $node->attrs : null;

        return $attrs instanceof Attributes && $attrs->id !== null;
    }

    /**
     * The use with the lowest start among the heading text of a heading.
     */
    public static function firstHeadingUse(Heading $heading): ?SnippetUse
    {
        $first = null;
        $pending = Support::kids($heading);
        while ($pending !== []) {
            $node = array_pop($pending);
            if (isset(self::NO_HEADING_TEXT[$node->type()->value]) || ($node instanceof InlineExtension && $node->name === 'index')) {
                continue;
            }
            $start = $node instanceof SnippetUse ? $node->pos?->startOffset : null;
            if ($start !== null && ($first === null || $start < ($first->pos->startOffset ?? 0))) {
                $first = $node;
            }
            array_push($pending, ...Support::kids($node));
        }

        return $first;
    }

    /**
     * The node lists of a node in field order, `children` first, as the engine expander visits them.
     *
     * @return list<array<mixed>>
     */
    public static function lists(Node $node): array
    {
        $lists = [];
        $fields = get_object_vars($node);
        if (is_array($fields['children'] ?? null) && $fields['children'] !== []) {
            $lists[] = $fields['children'];
        }
        foreach ($fields as $key => $value) {
            if ($key === 'children' || isset(Walk::OPAQUE[$key]) || $value === null) {
                continue;
            }
            if ($value instanceof Node) {
                $lists[] = [$value];
            } elseif (is_array($value) && $value !== [] && array_is_list($value) && ($value[0] ?? null) instanceof Node) {
                $lists[] = $value;
            } elseif ($value instanceof NodeSlots || $value instanceof Metadata) {
                foreach (self::mapItems($value) as $item) {
                    if (is_array($item) && $item !== [] && array_is_list($item) && $item[0] instanceof Node) {
                        $lists[] = $item;
                    }
                }
            }
        }

        return $lists;
    }

    /**
     * @return array<mixed>
     */
    private static function mapItems(object $map): array
    {
        $fields = get_object_vars($map);

        return is_array($fields['items'] ?? null) ? $fields['items'] : [];
    }
}
