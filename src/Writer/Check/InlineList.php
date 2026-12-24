<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * A long list of inline children as a rescue round compared it.
 *
 * @internal
 */
final class InlineList
{
    /**
     * @var int The children from which on a walk over the list is worth foreseeing.
     */
    public const LONG = 32;

    /**
     * @var array<int, int>|null The child each text below the list stands in, by text node id.
     */
    private ?array $places = null;

    /**
     * @var array<int, string> The type of the node that holds each of these texts.
     */
    private array $types = [];

    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $owner
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     * @param int $flags The spelling flags of the content of `$owner`.
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $read What the parse holds in place of `$nodes`.
     */
    public function __construct(
        public readonly Node $owner,
        public readonly array $nodes,
        public readonly int $flags,
        private array $read = [],
    ) {
    }

    /**
     * Whether a round that asks first at the child `$place` left no child before it unread: the first child that does
     * not read back is that one, or the text in front of it, which took its spelling.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param int $place
     * @param int $from The child `$read` starts with.
     */
    public function leavesNoneBefore(WriterState $w, int $place, int $from = 0): bool
    {
        for ($at = $from; $at < $place; $at++) {
            $read = $this->read[$at - $from] ?? null;
            if ($read === null || !Compare::writerEqual($w, $this->nodes[$at], $read)) {
                return $at === $place - 1;
            }
        }

        return true;
    }

    /**
     * Takes another parse of the list, or none, which lets go of the tree of the last one.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $read
     */
    public function reread(array $read): void
    {
        $this->read = $read;
    }

    /**
     * The index of the child that holds the text of the escape, or null.
     */
    public function placeOf(Escape $escape): ?int
    {
        $this->places ??= $this->readPlaces();

        return $this->places[spl_object_id($escape->node)] ?? null;
    }

    /**
     * @return array<int, int>
     */
    private function readPlaces(): array
    {
        $places = [];
        $pending = [];
        foreach ($this->nodes as $at => $node) {
            $pending[] = [$node, $this->owner->type, $at];
        }
        while (($item = array_pop($pending)) !== null) {
            [$node, $type, $at] = $item;
            if ($node->kind === NodeType::Text) {
                $places[spl_object_id($node)] = $at;
                $this->types[spl_object_id($node)] = $type;
            }
            foreach ($node->slotLists() as $children) {
                foreach ($children as $child) {
                    $pending[] = [$child, $node->type, $at];
                }
            }
        }

        return $places;
    }

    /**
     * Whether the text is a child of the list itself.
     */
    public function holds(Node $text): bool
    {
        $this->places ??= $this->readPlaces();

        return ($this->nodes[$this->places[spl_object_id($text)] ?? -1] ?? null) === $text;
    }

    /**
     * What a backslash at this place is for: the type of the node around the text, the character and the one behind it.
     */
    public function kindOf(Node $text, int $at): string
    {
        $this->places ??= $this->readPlaces();

        return ($this->types[spl_object_id($text)] ?? '') . ' ' . substr($text->value ?? '', $at, 2);
    }

    /**
     * The index of the first child one of the escapes stands in, or null.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape> $escapes
     */
    public function firstPlace(array $escapes): ?int
    {
        $first = null;
        foreach ($escapes as $escape) {
            $place = $this->placeOf($escape);
            if ($place !== null) {
                $first = min($first ?? $place, $place);
            }
        }

        return $first;
    }

    /**
     * The texts below the children from `$from` up to `$to`.
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Node>
     */
    public function texts(int $from, int $to): array
    {
        $texts = [];
        $pending = array_slice($this->nodes, $from, $to - $from);
        while (($node = array_pop($pending)) !== null) {
            if ($node->kind === NodeType::Text) {
                $texts[] = $node;
            }
            foreach ($node->slotLists() as $children) {
                array_push($pending, ...$children);
            }
        }

        return $texts;
    }

    /**
     * The places of the escapes, sorted, to compare two sets of them.
     *
     * @param array<\MarkupCarve\Carve\Writer\Check\Escape> $escapes
     *
     * @return list<string>
     */
    public function keys(array $escapes): array
    {
        $keys = array_map(static fn (Escape $escape): string => spl_object_id($escape->node) . '.' . $escape->at, array_values($escapes));
        sort($keys);

        return $keys;
    }
}
