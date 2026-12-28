<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Generated\WriterPositions as Position;

/**
 * C2-W-075: which references read back with their keys. They are matched in document order, since a block that splits
 * or vanishes shifts the blocks behind it.
 *
 * @internal
 */
final readonly class ReadKeys
{
    public function __construct(private NodeRead $read)
    {
    }

    /**
     * Whether each key changed, by its path. The references between the first and the last changed key are left out where
     * another number of them reads back.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Ast\Node $readBack
     * @param array<string, bool> $lost The loss paths, true for a lost node.
     *
     * @return array<string, bool>
     */
    public function changed(Node $tree, Node $readBack, array $lost): array
    {
        $keys = [];
        $this->collect($tree, '', $lost, $keys);
        if ($keys === []) {
            return [];
        }
        $found = [];
        $this->collect($readBack, '', [], $found);
        $paths = array_keys($keys);
        $keys = array_values($keys);
        $found = array_values($found);
        $count = count($keys);
        $behind = count($found) - $count;
        $changed = [];
        for ($at = 0; $at < $count && $keys[$at] === ($found[$at] ?? null); $at++) {
            $changed[$paths[$at]] = false;
        }
        for ($end = $count - 1; $end >= $at && $end + $behind >= $at && $keys[$end] === $found[$end + $behind]; $end--) {
            $changed[$paths[$end]] = false;
        }
        for (; $behind === 0 && $at <= $end; $at++) {
            // A reference of another form is no changed key.
            $changed[$paths[$at]] = $keys[$at][0] === $found[$at][0] && $keys[$at][1] !== null && $keys[$at][1] !== $found[$at][1];
        }

        return $changed;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path
     * @param array<string, bool> $lost
     * @param array<string, array{string, string|null}> $keys
     */
    private function collect(Node $node, string $path, array $lost, array &$keys): void
    {
        if ($lost[$path] ?? false) {
            return;
        }
        $form = $this->read->is($node, NodeType::Link) ? $this->read->string($node, 'refForm') : null;
        if ($form !== null && in_array($form, Position::CONTENT_KEYS, true)) {
            $keys[$path . '/key'] = [$form, $this->read->string($node, 'key')];
        }
        foreach ($this->read->childList($node) as $at => $child) {
            $this->collect($child, $path . '/children/' . $at, $lost, $keys);
        }
        $caption = $this->read->node($node, 'caption');
        if ($caption instanceof Node) {
            $this->collect($caption, $path . '/caption', $lost, $keys);
        }
    }
}
