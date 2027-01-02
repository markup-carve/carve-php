<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Snippet;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Node;
use function is_string;

/**
 * The snippet definitions that an include brought into a container of the mutable tree, which holds no definition of its
 * own (C2-A-052).
 *
 * @internal
 */
final class IncludedDefinitions
{
    /**
     * @param \MarkupCarve\Carve\Node $root
     *
     * @return list<\MarkupCarve\Carve\Node> In the order of the expanded tree.
     */
    public function below(Node $root): array
    {
        $found = [];
        $pending = [$root];
        while (($node = array_pop($pending)) !== null) {
            if ($node->kind === NodeType::SnippetDefinition) {
                $found[] = $node;
            } elseif ($node->kind === NodeType::BlockExtension) {
                array_push($found, ...$this->ofExtension($node));
            } elseif (!isset(Expander::HOLDS_NO_INCLUDE[$node->type])) {
                // The caption of an include without children holds no definition.
                array_push($pending, ...array_reverse(Expander::kids($node)));
            }
        }

        return $found;
    }

    /**
     * @param \MarkupCarve\Carve\Node $node
     *
     * @return list<\MarkupCarve\Carve\Node>
     */
    private function ofExtension(Node $node): array
    {
        $fallback = [];
        foreach ($node->fallbackNodes() as $block) {
            $fallback[spl_object_id($block)] = true;
        }
        $found = [];
        $repeated = [];
        foreach (Expander::kids($node) as $child) {
            if (isset($fallback[spl_object_id($child)])) {
                array_push($repeated, ...$this->below($child));
            } else {
                array_push($found, ...$this->below($child));
            }
        }

        return [...$found, ...$this->surplus($found, $repeated, $this->name(...))];
    }

    private function name(Node $definition): string
    {
        return is_string($definition->f['name'] ?? null) ? $definition->f['name'] : '';
    }

    /**
     * The fallback of an extension repeats the content of its slots, and may hold more.
     *
     * @template T of object
     *
     * @param list<T> $known
     * @param list<T> $repeated
     * @param callable(T): string $name
     *
     * @return list<T> The definitions of `$repeated` past those that `$known` holds too.
     */
    public function surplus(array $known, array $repeated, callable $name): array
    {
        $left = array_count_values(array_map($name, $known));
        $out = [];
        foreach ($repeated as $definition) {
            $key = $name($definition);
            $left[$key] = ($left[$key] ?? 0) - 1;
            if ($left[$key] < 0) {
                $out[] = $definition;
            }
        }

        return $out;
    }
}
