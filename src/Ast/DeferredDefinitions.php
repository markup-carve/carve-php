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
    private const DEFINITIONS = [
        'footnote', 'link_reference_definition', 'abbreviation_def', 'snippet_definition', 'citation_definition', 'frontmatter',
    ];

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, self>|null
     */
    private static ?WeakMap $pending = null;

    /**
     * @var list<\MarkupCarve\Carve\Ast\Node>
     */
    private array $nodes = [];

    public static function isDefinition(mixed $type): bool
    {
        return in_array($type, self::DEFINITIONS, true);
    }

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
        if (!self::isDefinition($node->type()->value)) {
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
