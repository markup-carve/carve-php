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

        // Two references with one key differ in their text, which tells the lost one unless the text changed as well.
        return (count($keys) > count($found) ? $this->between($paths, $keys, $found, true) : null)
            ?? $this->between($paths, $keys, $found, false) ?? [];
    }

    /**
     * @param list<string> $paths
     * @param list<array{string, string|null, \MarkupCarve\Carve\Ast\Node}> $keys
     * @param list<array{string, string|null, \MarkupCarve\Carve\Ast\Node}> $found
     * @param bool $text Whether references that read back unchanged have the same text too.
     *
     * @return array<string, bool|null>|null Null where `$text` is set and the forms do not tell which ones are lost.
     */
    private function between(array $paths, array $keys, array $found, bool $text): ?array
    {
        $count = count($keys);
        $behind = count($found) - $count;
        $changed = [];
        for ($at = 0; $at < $count && $this->same($keys[$at], $found[$at] ?? null, $text); $at++) {
            $changed[$paths[$at]] = false;
        }
        for ($end = $count - 1; $end >= $at && $end + $behind >= $at && $this->same($keys[$end], $found[$end + $behind], $text); $end--) {
            $changed[$paths[$end]] = false;
        }
        $matches = $this->matches(array_slice($keys, $at, $end - $at + 1), array_slice($found, $at, $end - $at + 1 + $behind));
        if ($text && $matches === []) {
            return null;
        }
        foreach ($matches as $k => $to) {
            $key = $keys[$at + $k];
            $read = $to === null ? null : $found[$at + $to];
            // A reference of another form is no changed key.
            $changed[$paths[$at + $k]] = $read === null ? null : $key[0] === $read[0] && $key[1] !== null && $key[1] !== $read[1];
        }

        return $changed;
    }

    /**
     * @param array{string, string|null, \MarkupCarve\Carve\Ast\Node} $key
     * @param array{string, string|null, \MarkupCarve\Carve\Ast\Node}|null $read
     * @param bool $text
     */
    private function same(array $key, ?array $read, bool $text): bool
    {
        return $read !== null && $key[0] === $read[0] && $key[1] === $read[1]
            && (!$text || $this->text($key[2]) === $this->text($read[2]));
    }

    private function text(Node $node): string
    {
        $text = $this->read->string($node, 'value')
            ?? ($this->read->is($node, NodeType::SoftBreak) || $this->read->is($node, NodeType::HardBreak) ? "\n" : '');
        foreach ($this->read->childList($node) as $child) {
            $text .= $this->text($child);
        }

        return $text;
    }

    /**
     * The reference in `$found` of each one in `$keys`, null for none; empty where the forms allow more than one match.
     *
     * @param list<array{string, string|null, \MarkupCarve\Carve\Ast\Node}> $keys
     * @param list<array{string, string|null, \MarkupCarve\Carve\Ast\Node}> $found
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
     * @param array<string, array{string, string|null, \MarkupCarve\Carve\Ast\Node}> $keys
     */
    private function collect(Node $node, string $path, array $lost, array &$keys): void
    {
        if ($lost[$path] ?? false) {
            return;
        }
        $form = $this->read->is($node, NodeType::Link) ? $this->read->string($node, 'refForm') : null;
        if ($form !== null && in_array($form, Position::CONTENT_KEYS, true)) {
            $keys[$path . '/key'] = [$form, $this->read->string($node, 'key'), $node];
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
