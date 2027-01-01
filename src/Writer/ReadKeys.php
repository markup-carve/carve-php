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
     * Whether each key changed, by its path, null where the reference is lost. The references between the first and the
     * last changed key are left out where more of them read back, or fewer whose forms do not tell which are lost.
     *
     * @param \MarkupCarve\Carve\Ast\Node $tree
     * @param \MarkupCarve\Carve\Ast\Node $readBack
     * @param array<string, bool> $lost The loss paths, true for a lost node.
     *
     * @return array<string, bool|null>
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
        foreach ($this->matches(array_slice($keys, $at, $end - $at + 1), array_slice($found, $at, $end - $at + 1 + $behind)) as $k => $to) {
            $key = $keys[$at + $k];
            $read = $to === null ? null : $found[$at + $to];
            // A reference of another form is no changed key.
            $changed[$paths[$at + $k]] = $read === null ? null : $key[0] === $read[0] && $key[1] !== null && $key[1] !== $read[1];
        }

        return $changed;
    }

    /**
     * The reference in `$found` of each one in `$keys`, null for none; empty where the forms allow more than one match.
     *
     * @param list<array{string, string|null}> $keys
     * @param list<array{string, string|null}> $found
     *
     * @return array<int, int|null>
     */
    private function matches(array $keys, array $found): array
    {
        if (count($keys) <= count($found)) {
            return count($keys) === count($found) ? array_keys($keys) : [];
        }
        $matches = array_fill(0, count($keys), null);
        $to = 0;
        foreach ($keys as $at => $key) {
            if ($key[0] === ($found[$to][0] ?? null)) {
                $matches[$at] = $to++;
            }
        }
        $last = count($found) - 1;
        for ($at = count($keys) - 1, $from = $last; $at >= 0; $at--) {
            $match = $from >= 0 && $keys[$at][0] === $found[$from][0] ? $from-- : null;
            if ($match !== $matches[$at]) {
                return [];
            }
        }

        return $to > $last ? $matches : [];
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
