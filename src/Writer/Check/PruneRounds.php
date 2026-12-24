<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Json\TreeEquality;

/**
 * C2-W-088, C2-W-010: takes the prunable backslashes of a group out together, so one parse decides many (carve-js
 * `pruneInRounds`). A backslash alone in a node that then differs is kept; of several there, the first is tried without
 * the others in the next round.
 *
 * @internal
 */
final class PruneRounds
{
    /**
     * @var int A group these rounds do not settle is pruned one backslash per parse.
     */
    private const MAX_ROUNDS = 16;

    /**
     * @var list<int> The ascending offsets in the written source of the backslashes that were taken out.
     */
    private array $removed = [];

    /**
     * @var list<int> The offsets in the written source of the backslashes that stay.
     */
    private array $kept = [];

    /**
     * @var list<int> The offsets that wait for a later round.
     */
    private array $waiting = [];

    private ?Node $parsed = null;

    /**
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param string $source
     */
    public function __construct(private readonly WriterState $w, private readonly array $group, private readonly string $source)
    {
    }

    /**
     * The source without the backslashes of `candidates` the group reads back without, or null where the rounds do not
     * settle them all.
     *
     * @param list<int> $candidates Ascending offsets in the source.
     */
    public function prune(array $candidates): ?PrunedSource
    {
        $pending = $candidates;
        for ($round = 0; $pending !== []; $round++) {
            if ($round === self::MAX_ROUNDS || $this->w->exhausted()) {
                return null;
            }
            $drop = [...$this->removed, ...$pending];
            sort($drop);
            $places = [];
            foreach ($drop as $before => $at) {
                $places[$at] = $at - $before;
            }
            $parsed = Compare::parseChunk($this->w, self::without($this->source, $drop));
            $ranges = $this->differing($parsed);
            if ($ranges === []) {
                $this->removed = $drop;
                $this->parsed = $parsed;
                $pending = [];
            } else {
                $undecided = $this->place($ranges, $pending, $places);
                if ($undecided === null) {
                    return null;
                }
                $pending = $undecided;
            }
            if ($pending === []) {
                $pending = $this->waiting;
                sort($pending);
                $this->waiting = [];
            }
        }

        return $this->result();
    }

    /**
     * @param string $source
     * @param list<int> $drop The ascending offsets of the backslashes to take out.
     */
    public static function without(string $source, array $drop): string
    {
        $text = '';
        $from = 0;
        foreach ($drop as $at) {
            $text .= substr($source, $from, $at - $from);
            $from = $at + 1;
        }

        return $text . substr($source, $from);
    }

    private function result(): PrunedSource
    {
        $kept = [];
        $before = 0;
        sort($this->kept);
        foreach ($this->kept as $at) {
            while (isset($this->removed[$before]) && $this->removed[$before] < $at) {
                $before++;
            }
            $kept[$at - $before] = true;
        }

        return new PrunedSource(self::without($this->source, $this->removed), $kept, $this->parsed);
    }

    /**
     * Keeps or puts off the pending backslashes inside each differing range. Returns those still pending, or null where a
     * range holds none: its node differs because of a backslash elsewhere, which the rounds cannot find.
     *
     * @param list<array{int, int}> $ranges
     * @param list<int> $pending
     * @param array<int, int> $places The offset of each backslash in the parsed source.
     *
     * @return list<int>|null
     */
    private function place(array $ranges, array $pending, array $places): ?array
    {
        $decided = [];
        foreach ($ranges as [$start, $end]) {
            $inside = [];
            for ($k = self::firstAtLeast($pending, $places, $start); isset($pending[$k]) && $places[$pending[$k]] < $end; $k++) {
                $inside[] = $pending[$k];
            }
            if ($inside === []) {
                return null;
            }
            if (count($inside) === 1) {
                $this->kept[] = $inside[0];
                $decided[$inside[0]] = true;

                continue;
            }
            foreach (array_slice($inside, 1) as $at) {
                $this->waiting[] = $at;
                $decided[$at] = true;
            }
        }

        return array_values(array_filter($pending, static fn (int $at): bool => !isset($decided[$at])));
    }

    /**
     * @param list<int> $pending
     * @param array<int, int> $places
     * @param int $least
     */
    private static function firstAtLeast(array $pending, array $places, int $least): int
    {
        $low = 0;
        $high = count($pending);
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if ($places[$pending[$middle]] < $least) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }

    /**
     * The byte ranges of the topmost nodes of `parsed` that differ from the group, none where it reads back.
     *
     * @return list<array{int, int}>
     */
    private function differing(Node $parsed): array
    {
        return self::differingNodes($parsed->children(), $this->group, [0, PHP_INT_MAX]);
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $actual
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $expected
     * @param array{int, int} $whole The range of their parent.
     *
     * @return list<array{int, int}>
     */
    private static function differingNodes(array $actual, array $expected, array $whole): array
    {
        $lines = self::lines($actual);
        $written = self::lines($expected);
        // An escape moves the nodes of its line, so inline lists with line breaks compare line by line.
        if (count($lines) > 1 || count($written) > 1) {
            return count($lines) === count($written) ? self::differingLines($lines, $written, $whole) : [$whole];
        }
        // Adjacent texts compare as one (C2-A-040), so their lists do not compare item by item.
        if (count($actual) !== count($expected) || self::adjacentTexts($actual) || self::adjacentTexts($expected)) {
            return [$whole];
        }
        $ranges = [];
        foreach ($actual as $at => $node) {
            if (Compare::treesEqual($node, $expected[$at])) {
                continue;
            }
            $range = $node->start === null || $node->end === null ? $whole : [$node->start, $node->end];
            array_push($ranges, ...(self::sameBesideChildren($node, $expected[$at])
                ? self::differingNodes($node->children(), $expected[$at]->children(), $range)
                : [$range]));
        }

        return $ranges;
    }

    /**
     * @param list<list<\MarkupCarve\Carve\Writer\Check\Node>> $actual
     * @param list<list<\MarkupCarve\Carve\Writer\Check\Node>> $expected
     * @param array{int, int} $whole
     *
     * @return list<array{int, int}>
     */
    private static function differingLines(array $actual, array $expected, array $whole): array
    {
        $ranges = [];
        foreach ($actual as $at => $line) {
            if (Compare::treesEqual(Node::of(NodeType::Paragraph, $line), Node::of(NodeType::Paragraph, $expected[$at]))) {
                continue;
            }
            $start = $line[0]->start ?? null;
            $end = $line[count($line) - 1]->end ?? null;
            $ranges[] = $start === null || $end === null ? $whole : [$start, $end];
        }

        return $ranges;
    }

    /**
     * The nodes split behind each line break, which stays at the end of its line.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     *
     * @return non-empty-list<list<\MarkupCarve\Carve\Writer\Check\Node>>
     */
    private static function lines(array $nodes): array
    {
        $lines = [[]];
        foreach ($nodes as $node) {
            $lines[count($lines) - 1][] = $node;
            if ($node->isBreak()) {
                $lines[] = [];
            }
        }

        return $lines;
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     */
    private static function adjacentTexts(array $nodes): bool
    {
        foreach ($nodes as $at => $node) {
            if ($at > 0 && $node->kind === NodeType::Text && $nodes[$at - 1]->kind === NodeType::Text) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether two nodes with children differ in nothing but those.
     */
    private static function sameBesideChildren(Node $a, Node $b): bool
    {
        return $a->type === $b->type && $a->hasChildren() && $b->hasChildren()
            && self::printBesideChildren($a) === self::printBesideChildren($b);
    }

    private static function printBesideChildren(Node $node): string
    {
        $fields = $node->fieldMap();
        unset($fields['children']);
        foreach ($node->slotLists() as $name => $list) {
            if ($name !== 'children') {
                $fields[$name] = array_map(static fn (Node $child): array => $child->toArray(), $list);
            }
        }

        return TreeEquality::fingerprint($fields);
    }
}
