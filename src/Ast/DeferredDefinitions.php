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
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, true>|null
     */
    private static ?WeakMap $pending = null;

    /**
     * @var list<\MarkupCarve\Carve\Ast\Node>
     */
    private array $nodes = [];

    public function defer(Node $node): void
    {
        self::$pending ??= new WeakMap();
        self::$pending[$node] = true;
        $this->nodes[] = $node;
    }

    public static function allows(string $field, string $expected, mixed $node): bool
    {
        // A mapping can wrap helper blocks before the editor moves their definitions to the document.
        return $field === 'children' && $expected === BlockContent::class && $node instanceof Node && isset(self::$pending[$node]);
    }

    public function release(): void
    {
        foreach ($this->nodes as $node) {
            unset(self::$pending[$node]);
        }
        $this->nodes = [];
    }
}
