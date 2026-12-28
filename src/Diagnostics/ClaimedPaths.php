<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Diagnostics;

use MarkupCarve\Carve\Ast\Attributed;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Block\Frame;
use MarkupCarve\Carve\Extension\ClaimMoves;
use MarkupCarve\Carve\Html\Typed\TypedExtensionView;
use WeakMap;
use function strlen;

/**
 * The paths of parse findings once the claim pass ran (C2-X-005). A claim replaces its node in place, so a path
 * on it or outside every claimed node stays. The engine builds a claimed node's content anew, so a finding below it has
 * no node, and finds duplicate ids after the claims, in the view resolution visits (C2-X-032): the slots of an
 * extension with a renderer, the fallback of one without.
 *
 * @internal
 */
final class ClaimedPaths
{
    /**
     * The paths of the claimed nodes in the tree before the claims, outermost first.
     *
     * @var list<string>
     */
    private array $claimed = [];

    /**
     * The extension nodes whose slots resolution visits.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, true>|null
     */
    private ?WeakMap $slotViews = null;

    /**
     * The code blocks of claimed fences, whose captions resolution visits but not the blocks.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, true>
     */
    private WeakMap $hiddenFences;

    private TypedExtensionView $view;

    /**
     * @param \MarkupCarve\Carve\Ast\Node $root The tree before the claims.
     * @param \MarkupCarve\Carve\Extension\ClaimMoves $moves
     * @param \WeakMap<\MarkupCarve\Carve\Ast\Node, string> $paths The finding targets' paths in that tree.
     * @param array<string, \MarkupCarve\Carve\Extension\NodeRenderer> $rendered The extensions with a renderer, by name and
     *   version (`Options::$rendered`).
     */
    public function __construct(private Node $root, private ClaimMoves $moves, private WeakMap $paths, private array $rendered)
    {
        $this->hiddenFences = new WeakMap();
        $this->view = new TypedExtensionView($rendered);
        $nodes = [];
        foreach ($moves->claims() as $node => $extension) {
            $nodes[] = $node;
        }
        foreach ((new TypedNodePaths())->collect($root, $nodes) as $path) {
            $this->claimed[] = $path;
        }
        usort($this->claimed, static fn (string $a, string $b): int => strlen($a) <=> strlen($b));
    }

    /**
     * The path of a parse finding's node: unchanged outside the claimed nodes and on one, whose extension node takes
     * its place; none below one, since the engine builds the claimed content anew.
     */
    public function of(Node $target): ?string
    {
        $path = $this->pathOf($target);

        return $path === null || $this->claimedAt($path, true) ? null : $path;
    }

    /**
     * C2-A-039 after the claims: every id at each place resolution visits it (C2-X-032), in document order, each one
     * after the first with its id. A transform that copies or reorders a node moves which one that is; a node it built
     * with an id counts too, ranged by its own position, as the engine has no id range for it.
     *
     * @param list<\MarkupCarve\Carve\Diagnostics\TypedAuthoredId> $entries
     *
     * @return list<array{0: \MarkupCarve\Carve\Diagnostics\TypedAuthoredId, 1: string}>
     */
    public function duplicates(array $entries): array
    {
        $found = [];
        /** @var \WeakMap<\MarkupCarve\Carve\Ast\Node, list<\MarkupCarve\Carve\Diagnostics\TypedAuthoredId>> $wanted */
        $wanted = new WeakMap();
        foreach ($entries as $entry) {
            $node = $entry->frame->handle;
            $path = $node instanceof Node ? $this->pathOf($node) : null;
            if ($node === null || $path === null) {
                continue;
            }
            if (!$this->claimedAt($path)) {
                $found[$path][] = $entry;

                continue;
            }
            foreach ($this->moves->chain($node) as $standIn) {
                $wanted[$standIn] ??= [];
                $wanted[$standIn][] = $entry;
            }
        }
        $tree = $this->moves->tree;
        if ($tree !== null) {
            $match = fn (Node $node): bool => !isset($this->hiddenFences[$node])
                && (isset($wanted[$node]) || $this->idOf($node) !== null);
            foreach ((new TypedNodePaths($this->resolvedView(...)))->occurrences($tree, $match) as $path => $node) {
                if ($this->claimedAt($path)) {
                    $found[$path] = [...$found[$path] ?? [], ...$wanted[$node] ?? [$this->built($node)]];
                }
            }
        }
        uksort($found, (new TypedNodePaths())->compare(...));
        $seen = [];
        $out = [];
        foreach ($found as $path => $atPath) {
            foreach ($atPath as $entry) {
                if (isset($seen[$entry->id])) {
                    $out[] = [$entry, (string)$path];
                }
                $seen[$entry->id] = true;
            }
        }

        return $out;
    }

    /**
     * The explicit id a node holds; an include's is its own (C2-N-006).
     */
    private function idOf(Node $node): ?string
    {
        return $node instanceof Attributed && !$node instanceof IncludeNode ? $node->attributes()?->id : null;
    }

    /**
     * A node a transform built with an id, as the entry its duplicate is reported for.
     */
    private function built(Node $node): TypedAuthoredId
    {
        $pos = property_exists($node, 'pos') ? $node->pos : null;
        $frame = new Frame(Frame::TABLE, $pos instanceof Position ? $pos->startOffset : -1);
        $frame->handle = $node;

        return new TypedAuthoredId(
            $frame,
            (string)$this->idOf($node),
            $pos instanceof Position ? new ByteRange($pos->startOffset, $pos->endOffset) : null,
        );
    }

    private function pathOf(Node $target): ?string
    {
        $path = $this->paths[$target] ?? (new TypedNodePaths())->collect($this->root, [$target])[$target] ?? null;
        if ($path !== null) {
            $this->paths[$target] = $path;
        }

        return $path;
    }

    /**
     * Whether a path of the tree before the claims is a claimed node or lies below one; `$below` leaves out the node.
     */
    private function claimedAt(string $path, bool $below = false): bool
    {
        foreach ($this->claimed as $at) {
            if (!$below && $path === $at || str_starts_with($path, $at . '/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * C2-X-032: resolution visits the children and slots of an extension node with a renderer, or one the slots of
     * such a node hold, and its fallback otherwise; C2-X-082 adds the caption of a claimed fence, whose code block it
     * does not visit (`TypedExtensionView::kids()`).
     */
    private function resolvedView(Node $node, string $slot): bool
    {
        if (isset($this->hiddenFences[$node])) {
            return $slot !== 'caption';
        }
        if (!$node instanceof BlockExtension && !$node instanceof InlineExtension || !str_contains($node->name, '.')) {
            return false;
        }
        $fence = $node instanceof BlockExtension ? $this->view->captionedFence($node) : null;
        if ($fence !== null) {
            $this->hiddenFences[$fence] = true;

            return false;
        }

        return $this->slotView($node) ? $slot === 'fallback' : $slot === 'children' || $slot === 'slots';
    }

    private function slotView(BlockExtension|InlineExtension $node): bool
    {
        if ($this->slotViews === null) {
            $this->slotViews = new WeakMap();
            foreach ((new NodeWalker($this->moves->tree ?? $node))->walk() as $inside) {
                if (!$inside instanceof BlockExtension && !$inside instanceof InlineExtension) {
                    continue;
                }
                if (!isset($this->slotViews[$inside]) && !isset($this->rendered[$inside->name . "\0" . $inside->version])) {
                    continue;
                }
                $this->slotViews[$inside] = true;
                foreach ($inside->slots->items ?? [] as $list) {
                    foreach ($list as $held) {
                        if ($held instanceof BlockExtension || $held instanceof InlineExtension) {
                            $this->slotViews[$held] = true;
                        }
                    }
                }
            }
        }

        return isset($this->slotViews[$node]);
    }
}
