<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use MarkupCarve\Carve\Ast\Node as TypedNode;
use MarkupCarve\Carve\Ast\Value\NodeSlots;
use MarkupCarve\Carve\Node;
use SplObjectStorage;

/**
 * The readonly form of an engine subtree for a host callback, and the way back: each readonly node maps to the engine
 * node it was read from, so a host helper that renders it works on the engine's own node with its resolved facts.
 *
 * @internal
 */
final class TypedNodeMap
{
    /**
     * @var \SplObjectStorage<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Node>
     */
    private SplObjectStorage $engine;

    public function __construct()
    {
        $this->engine = new SplObjectStorage();
    }

    public function typed(Node $node): TypedNode
    {
        $typed = TypedTree::nodeOf(TreeEncoder::renderViewJson($node, null));
        $this->pair($typed, $node);

        return $typed;
    }

    /**
     * The engine node of a readonly node; one the host built itself is converted.
     */
    public function engineNode(TypedNode|Node $node): Node
    {
        if ($node instanceof Node) {
            return $node;
        }

        return $this->engine->offsetExists($node) ? $this->engine[$node] : TypedTree::toInternal($node);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Node> $nodes
     *
     * @return array<\MarkupCarve\Carve\Node>
     */
    public function engineNodes(array $nodes): array
    {
        return array_map($this->engineNode(...), array_values($nodes));
    }

    private function pair(TypedNode $typed, Node $node): void
    {
        $this->engine[$typed] = $node;
        foreach (get_object_vars($typed) as $field => $value) {
            if ($field === 'children' && is_array($value)) {
                $this->pairList($value, $node->children ?? []);
            } elseif ($value instanceof TypedNode && ($node->f[$field] ?? null) instanceof Node) {
                $this->pair($value, $node->f[$field]);
            } elseif ($value instanceof NodeSlots) {
                $slots = $node->f['slots'] ?? [];
                foreach ($value->items as $name => $list) {
                    $engine = is_array($slots) ? $slots[$name] ?? [] : [];
                    $this->pairList($list, is_array($engine) ? $engine : []);
                }
            } elseif (is_array($value)) {
                $this->pairList($value, is_array($node->f[$field] ?? null) ? $node->f[$field] : []);
            }
        }
    }

    /**
     * @param array<mixed> $typed
     * @param array<mixed> $engine
     */
    private function pairList(array $typed, array $engine): void
    {
        foreach ($typed as $at => $item) {
            $match = $engine[$at] ?? null;
            if ($item instanceof TypedNode && $match instanceof Node) {
                $this->pair($item, $match);
            }
        }
    }
}
