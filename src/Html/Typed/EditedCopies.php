<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use Closure;
use Generator;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Extension\TableChart;
use MarkupCarve\Carve\Html\Typed\Diff\DiffNodeKeys;

/**
 * The nodes of a snippet copy a document transform edited in place, each with the node it became (C2-H-215). A node with
 * a position is found by it; this pairs those without one, as in an inline copy. An import replaces the content of a
 * carrier with the use, so a node pairs only with a new node of the same fields and kinds of children, or of the same
 * content under other attributes.
 *
 * @internal
 */
final readonly class EditedCopies
{
    public function __construct(private Node $view, private Node $changed)
    {
    }

    /**
     * @param \Closure(\MarkupCarve\Carve\Ast\Node): bool $carries Whether a node of the view has something to hand on.
     *
     * @return \Generator<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node>
     */
    public function pairs(Closure $carries): Generator
    {
        $keys = new DiffNodeKeys();
        $content = new DiffNodeKeys(true);
        $old = $new = null;
        foreach ((new ChangedNodes($this->view, $this->changed))->pairs() as $from => $to) {
            if (!$carries($from) || ($from->pos ?? null) instanceof Position) {
                continue;
            }
            $old ??= $this->ids($this->view);
            $new ??= $this->ids($this->changed);
            // A node both trees hold was moved, not edited.
            if (isset($new[spl_object_id($from)]) || isset($old[spl_object_id($to)])) {
                continue;
            }
            if ($keys->sameButContent($from, $to) || $content->equal($from, $to)) {
                yield $from => $to;
            }
        }

        yield from $this->fallbackCopies($carries);
    }

    /**
     * C2-X-091: the table of a chart moves into its slot, and its fallback holds a copy that nothing else pairs with it.
     *
     * @param \Closure(\MarkupCarve\Carve\Ast\Node): bool $carries
     *
     * @return \Generator<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node>
     */
    private function fallbackCopies(Closure $carries): Generator
    {
        foreach ((new NodeWalker($this->changed))->all() as $node) {
            $table = $node instanceof BlockExtension && $node->name === TableChart::NAME ? $node->slots?->items['table'][0] ?? null : null;
            $copy = $table === null ? null : $node->fallback[0] ?? null;
            if ($table === null || !$copy instanceof Node) {
                continue;
            }
            foreach ((new ChangedNodes($table, $copy))->pairs() as $from => $to) {
                if ($carries($from)) {
                    yield $from => $to;
                }
            }
        }
    }

    /**
     * @return array<int, true>
     */
    private function ids(Node $tree): array
    {
        return array_fill_keys(array_map(spl_object_id(...), (new NodeWalker($tree))->all()), true);
    }
}
