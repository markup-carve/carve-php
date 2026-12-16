<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

use WeakMap;

/**
 * @internal
 */
final class DeferredDefinitions
{
    /**
     * @var array<string>
     */
    public const TYPES = [
        NodeType::Footnote->value,
        NodeType::LinkReferenceDefinition->value,
        NodeType::AbbreviationDef->value,
        NodeType::SnippetDefinition->value,
        NodeType::CitationDefinition->value,
        NodeType::Frontmatter->value,
    ];

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, self>|null
     */
    private static ?WeakMap $pending = null;

    /**
     * @var list<\MarkupCarve\Carve\Ast\Node>
     */
    private array $nodes = [];

    public function remember(Node $node): void
    {
        self::$pending ??= new WeakMap();
        self::$pending[$node] = $this;
        $this->nodes[] = $node;
    }

    public static function allows(string $field, string $expected, mixed $node): bool
    {
        if ($field !== 'children' || $expected !== BlockContent::class || !$node instanceof Node || self::$pending === null) {
            return false;
        }
        if (!in_array($node->type()->value, self::TYPES, true)) {
            return false;
        }
        // A callback can build the definition itself around a helper child.
        foreach ((new NodeWalker($node))->walk() as $part) {
            if (isset(self::$pending[$part])) {
                if ($part !== $node) {
                    self::$pending[$part]->remember($node);
                }

                return true;
            }
        }

        return false;
    }

    public function release(): void
    {
        foreach ($this->nodes as $node) {
            unset(self::$pending[$node]);
        }
        $this->nodes = [];
        if (self::$pending !== null && count(self::$pending) === 0) {
            self::$pending = null;
        }
    }
}
