<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use Generator;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeWalker;

/**
 * The nodes of a view a document transform replaced, each with the node that stands in its place. A child both trees
 * share stands between the changed ones; between two such children, the nodes of one kind pair in order where both
 * lists hold equally many.
 *
 * @internal
 */
final readonly class ChangedNodes
{
    public function __construct(private Node $before, private Node $after)
    {
    }

    /**
     * @return \Generator<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node>
     */
    public function pairs(): Generator
    {
        $old = new NodeWalker($this->before);
        $new = new NodeWalker($this->after);
        $stack = [[$this->before, $this->after]];
        while ($stack !== []) {
            [$from, $to] = array_pop($stack);

            yield $from => $to;

            $before = $old->children($from);
            $after = $new->children($to);
            $aligned = $this->aligned($before, $after);
            if ($aligned !== null) {
                array_push($stack, ...$aligned);

                continue;
            }
            foreach ($this->gaps($before, $after) as [$removed, $added]) {
                array_push($stack, ...$this->paired($removed, $added));
            }
        }
    }

    /**
     * The changed children of two lists of the same kinds, or null for other lists.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node> $from
     * @param list<\MarkupCarve\Carve\Ast\Node> $to
     *
     * @return list<array{\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node}>|null
     */
    private function aligned(array $from, array $to): ?array
    {
        if (count($from) !== count($to)) {
            return null;
        }
        $pairs = [];
        foreach ($from as $at => $node) {
            if ($node === $to[$at]) {
                continue;
            }
            if ($node::class !== $to[$at]::class) {
                return null;
            }
            $pairs[] = [$node, $to[$at]];
        }

        return $pairs;
    }

    /**
     * The runs between the children both lists share.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node> $from
     * @param list<\MarkupCarve\Carve\Ast\Node> $to
     *
     * @return \Generator<array{list<\MarkupCarve\Carve\Ast\Node>, list<\MarkupCarve\Carve\Ast\Node>}>
     */
    private function gaps(array $from, array $to): Generator
    {
        $places = [];
        foreach ($to as $at => $node) {
            $places[spl_object_id($node)] ??= $at;
        }
        $next = 0;
        $removed = [];
        foreach ($from as $node) {
            $at = $places[spl_object_id($node)] ?? -1;
            if ($at < $next) {
                $removed[] = $node;

                continue;
            }
            if ($removed !== []) {
                yield [$removed, array_slice($to, $next, $at - $next)];
            }
            $removed = [];
            $next = $at + 1;
        }
        if ($removed !== []) {
            yield [$removed, array_slice($to, $next)];
        }
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $removed
     * @param list<\MarkupCarve\Carve\Ast\Node> $added
     *
     * @return list<array{\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node}>
     */
    private function paired(array $removed, array $added): array
    {
        $kinds = $this->byKind($added);
        $pairs = [];
        foreach ($this->byKind($removed) as $kind => $nodes) {
            $others = $kinds[$kind] ?? [];
            if (count($nodes) !== count($others)) {
                continue;
            }
            foreach ($nodes as $at => $node) {
                $pairs[] = [$node, $others[$at]];
            }
        }

        return $pairs;
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return array<class-string<\MarkupCarve\Carve\Ast\Node>, list<\MarkupCarve\Carve\Ast\Node>>
     */
    private function byKind(array $nodes): array
    {
        $kinds = [];
        foreach ($nodes as $node) {
            $kinds[$node::class][] = $node;
        }

        return $kinds;
    }
}
