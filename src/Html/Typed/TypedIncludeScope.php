<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Generated\IncludeNode;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Extension\View\IncludeScope;
use MarkupCarve\Carve\Extension\View\ViewRewrite;
use WeakMap;

/**
 * C2-N-054 on readonly nodes: the included files a node was read from, innermost first, per occurrence of each
 * include. A node without a position (a snippet copy, a node a transform made) has none, as the engine gives a node
 * it did not read from a file.
 *
 * @internal
 */
final class TypedIncludeScope implements IncludeScope
{
    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, list<string>>
     */
    private WeakMap $chains;

    private bool $walked = false;

    /**
     * The chains of the includes the walk is inside, the innermost last.
     *
     * @var array<list<string>>
     */
    private array $stack = [[]];

    public function __construct(private readonly Document $view)
    {
        $this->chains = new WeakMap();
    }

    /**
     * @return list<string>
     */
    public function chain(Node $node): array
    {
        if (!property_exists($node, 'pos') || $node->pos === null) {
            return [];
        }
        if (!$this->walked) {
            $this->walked = true;
            ViewRewrite::document($this->view, $this->visit(...), true, false);
        }

        return $this->chains[$node] ?? [];
    }

    /**
     * Records the chain of a node below an expanded include, and walks an include's nodes with its file pushed.
     */
    private function visit(Node $node, int $depth, ViewRewrite $walk): ?Node
    {
        $chain = $this->stack[count($this->stack) - 1];
        if ($chain !== [] && !isset($this->chains[$node])) {
            $this->chains[$node] = $chain;
        }
        if (!$node instanceof IncludeNode || $node->file === null) {
            return null;
        }
        $this->stack[] = [$node->file, ...$chain];
        try {
            return $walk->descend($node);
        } finally {
            array_pop($this->stack);
        }
    }
}
