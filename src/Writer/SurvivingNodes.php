<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;

/**
 * Tells which nodes of a tree its written source gives as often as the tree holds them, by the fields that tree
 * equality compares.
 *
 * @internal
 */
final class SurvivingNodes
{
    private readonly ReadbackPrint $prints;

    public function __construct(private readonly NodeRead $read, private readonly Node $source)
    {
        $this->prints = new ReadbackPrint(new ReadonlyInput(kinds: true, readBack: true, nodeIds: false));
    }

    /**
     * Those of `$nodes` that the source gives less often than `$tree` holds them.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param array<string, \MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return array<string, \MarkupCarve\Carve\Ast\Node>
     */
    public function missing(Node $tree, array $nodes): array
    {
        if ($nodes === []) {
            return [];
        }
        $keys = [];
        $types = [];
        foreach ($nodes as $path => $node) {
            $keys[$path] = $this->key($node);
            $types[$node::class] = true;
        }
        $missing = array_fill_keys($keys, 0);
        $this->count($tree, 1, $types, $missing);
        $this->count($this->source, -1, $types, $missing);

        return array_filter($nodes, static fn (string $path): bool => $missing[$keys[$path]] > 0, ARRAY_FILTER_USE_KEY);
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $root
     * @param int $by
     * @param array<class-string, true> $types
     * @param array<string, int> $missing
     */
    private function count(Node $root, int $by, array $types, array &$missing): void
    {
        $pending = [$root];
        while ($pending !== []) {
            $node = array_pop($pending);
            if (isset($types[$node::class])) {
                $key = $this->key($node);
                if (isset($missing[$key])) {
                    $missing[$key] += $by;
                }
            }
            foreach ($this->read->fieldValues($node) as $value) {
                foreach ($value instanceof Node ? [$value] : $value as $child) {
                    if ($child instanceof Node) {
                        $pending[] = $child;
                    }
                }
            }
        }
    }

    private function key(Node $node): string
    {
        return 'k' . $this->prints->printNode($node);
    }
}
