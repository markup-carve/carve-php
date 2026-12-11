<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Ast\Value\Attributes;
use MarkupCarve\Carve\Ast\Value\Metadata;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionObject;
use ReflectionProperty;
use ReflectionType;

/**
 * The snippet facts of a readonly tree the snippet rules read: the registry (C2-N-090), the names uses name
 * (C2-N-096) and the first use that names a heading (C2-B-236).
 *
 * @internal
 */
final class SnippetTree
{
    /**
     * @var array<string, \MarkupCarve\Carve\Ast\Node\SnippetDefinition>
     */
    private array $registry = [];

    /**
     * @var array<class-string, array<int, string>>
     */
    private array $nodeFields = [];

    /**
     * The expanded includes around the first definition of each name, outermost first.
     *
     * @var array<string, list<\MarkupCarve\Carve\Ast\Node\IncludeNode>>
     */
    private array $scopes = [];

    public function __construct(private readonly Document $document)
    {
    }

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
     * The fields that hold no node a snippet walk enters.
     *
     * @var array<string, true>
     */
    private const OPAQUE = [
        'attrs' => true,
        'data' => true,
        'props' => true,
        'payload' => true,
        'source' => true,
        'resources' => true,
        'extensions' => true,
        'columns' => true,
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
     * @return array<string, \MarkupCarve\Carve\Ast\Node\SnippetDefinition>
     */
    public function registry(): array
    {
        $this->registry = [];
        $this->scopes = [];
        $this->register($this->document->children, []);

        return $this->registry;
    }

    /**
     * The expanded includes around each definition `registry()` gave, outermost first (C2-N-092: a copy resolves in its
     * definition's file).
     *
     * @return array<string, list<\MarkupCarve\Carve\Ast\Node\IncludeNode>>
     */
    public function scopes(): array
    {
        return $this->scopes;
    }

    /**
     * @param array<mixed> $nodes
     * @param list<\MarkupCarve\Carve\Ast\Node\IncludeNode> $includes
     */
    private function register(array $nodes, array $includes): void
    {
        foreach ($nodes as $node) {
            if ($node instanceof SnippetDefinition) {
                if (!isset($this->registry[$node->name])) {
                    $this->registry[$node->name] = $node;
                    $this->scopes[$node->name] = $includes;
                }

                continue;
            }
            if (!$node instanceof Node || $this->holdsNoDefinition($node)) {
                continue;
            }
            $inner = $node instanceof IncludeNode ? [...$includes, $node] : $includes;
            foreach ($this->lists($node) as $list) {
                $this->register($list, $inner);
            }
        }
    }

    private function holdsNoDefinition(Node $node): bool
    {
        return $node instanceof IncludeNode ? $node->children === null : isset(self::HOLDS_NO_INCLUDE[$node->type()->value]);
    }

    /**
     * The names every authored use names, those inside definitions included.
     *
     * @return array<string, true>
     */
    public function usedNames(): array
    {
        $names = [];
        $pending = [$this->document];
        while ($pending !== []) {
            $node = array_pop($pending);
            if (!$node instanceof Node) {
                continue;
            }
            if ($node instanceof SnippetUse) {
                $names[$node->name] = true;
            }
            foreach ($this->lists($node) as $list) {
                array_push($pending, ...$list);
            }
        }

        return $names;
    }

    public function hasId(Node $node): bool
    {
        $attrs = $node->attrs ?? null;

        return $attrs instanceof Attributes && $attrs->id !== null;
    }

    /**
     * The use with the lowest start among the heading text of a heading.
     */
    public function firstHeadingUse(Heading $heading): ?SnippetUse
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
    public function lists(Node $node): array
    {
        $lists = [];
        foreach ($this->nodeFields($node) as $key) {
            $value = $node->{$key};
            if ($key === 'children') {
                if (is_array($value) && $value !== []) {
                    $lists[] = $value;
                }

                continue;
            }
            if ($value === null || isset(self::OPAQUE[$key])) {
                continue;
            }
            if ($value instanceof Node) {
                $lists[] = [$value];
            } elseif (is_array($value) && $value !== [] && array_is_list($value) && ($value[0] ?? null) instanceof Node) {
                $lists[] = $value;
            } elseif ($value instanceof NodeSlots || $value instanceof Metadata) {
                foreach ($this->mapItems($value) as $item) {
                    if (is_array($item) && $item !== [] && array_is_list($item) && $item[0] instanceof Node) {
                        $lists[] = $item;
                    }
                }
            }
        }

        return $lists;
    }

    /**
     * The fields of `$node` whose declared type admits a node, a node list, slots or metadata, `children` first.
     * Read once per class and run: casting every node to an array cost the snippet walks most of their time (carve-php#7243).
     *
     * @return array<int, string>
     */
    public function nodeFields(Node $node): array
    {
        return $this->nodeFields[$node::class] ??= self::declaredNodeFields($node);
    }

    /**
     * @return array<int, string>
     */
    private static function declaredNodeFields(Node $node): array
    {
        $fields = [];
        foreach ((new ReflectionObject($node))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if (!$property->isStatic() && self::mayHoldNodes($property->getType())) {
                $fields[] = $property->getName();
            }
        }
        $children = array_search('children', $fields, true);
        if ($children !== false) {
            unset($fields[$children]);
            array_unshift($fields, 'children');
        }

        return array_values($fields);
    }

    private static function mayHoldNodes(?ReflectionType $type): bool
    {
        if (!$type instanceof ReflectionNamedType) {
            return true;
        }
        $name = $type->getName();
        if ($type->isBuiltin()) {
            return in_array($name, ['array', 'iterable', 'mixed', 'object'], true);
        }
        if (!class_exists($name)) {
            return interface_exists($name);
        }

        return is_a($name, Node::class, true) || is_a($name, NodeSlots::class, true) || is_a($name, Metadata::class, true)
            || !(new ReflectionClass($name))->isFinal();
    }

    /**
     * @return array<mixed>
     */
    private function mapItems(object $map): array
    {
        $fields = (array)$map;

        return is_array($fields['items'] ?? null) ? $fields['items'] : [];
    }
}
