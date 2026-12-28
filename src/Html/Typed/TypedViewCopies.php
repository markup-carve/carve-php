<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Diagnostics\Message;
use MarkupCarve\Carve\Export\Typed\TypedMarkdownSnippets;
use MarkupCarve\Carve\Export\Typed\TypedSnippetRefusal;
use MarkupCarve\Carve\Extension\View\ViewRewrite;
use MarkupCarve\Carve\Html\RenderLoss;
use MarkupCarve\Carve\Snippet\Expander;
use WeakMap;

/**
 * A changed view of snippet copies, as the engine renders it: the uses the expansion refused are reported before the
 * render's own losses (C2-N-093), and a loss is located in the final view as if each copy still stood as its use: a
 * container the expansion rebuilt counts as its authored form, and a copied node names the authored node it stands
 * for (C2-N-092).
 *
 * @internal
 */
final class TypedViewCopies
{
    /**
     * The authored node each node of the view stands for: a copied node, a node of a decoded view, or a container the
     * expansion rebuilt.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node>
     */
    private WeakMap $authored;

    /**
     * The authored form of each container of the view the expansion rebuilt.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node>
     */
    private WeakMap $rebuilt;

    /**
     * The position of each node of the expanded view in its walk.
     *
     * @var array<int, int>
     */
    private array $index = [];

    /**
     * The nodes of the view in the order of that walk, or null where the view is the expanded tree itself.
     *
     * @var array<int, object>|null
     */
    private ?array $nodes = null;

    private ?Document $view = null;

    public function __construct(private readonly Document $tree)
    {
        $this->authored = new WeakMap();
        $this->rebuilt = new WeakMap();
    }

    /**
     * The losses of the uses the expansion of `$expanded` refused, each on the authored use. Null where the engine's
     * expansion carries a budget this render does not (C2-N-094).
     *
     * @return array<\MarkupCarve\Carve\Html\RenderLoss>|null
     */
    public function losses(TypedMarkdownSnippets $expansion, Document $expanded, Document $view): ?array
    {
        if (!$expansion->withinHalfBudgets()) {
            return null;
        }
        $this->map($expansion, $expanded, $view);
        $losses = [];
        foreach ($expansion->standIns()->refusals as $refusal) {
            if ($refusal->code === 'snippet-node-budget' || $refusal->code === 'derived-text-budget') {
                return null;
            }
            $losses[] = $this->loss($refusal);
        }

        return $losses;
    }

    /**
     * The render losses as diagnostics, located in `$doc` as the engine locates the losses of a view of copies.
     *
     * @param \MarkupCarve\Carve\Html\Typed\TypedRenderLosses $losses
     * @param \MarkupCarve\Carve\Ast\Node\Document $doc
     * @param array<\MarkupCarve\Carve\Html\RenderLoss> $counted
     * @param string|null $source
     *
     * @return array<\MarkupCarve\Carve\Diagnostics\Diagnostic>
     */
    public function located(TypedRenderLosses $losses, Document $doc, array $counted, ?string $source): array
    {
        $authored = $this->authored;
        $rebuilt = $this->rebuilt;
        $inCopy = $this->copiedNodes($doc);
        $mapped = array_values(array_map(static function (RenderLoss $loss) use ($authored, $rebuilt, $inCopy): RenderLoss {
            // The paths hold a rebuilt container as its authored form, so a loss on the container names that form.
            $node = $loss->at === null ? null : $authored[$loss->at] ?? $rebuilt[$loss->at] ?? null;

            // An edited node inside a copy stands for no authored node. The engine cannot give it a path or range.
            $at = $loss->at;
            $pos = $at !== null && property_exists($at, 'pos') ? $at->pos : null;
            if ($node === null && $at !== null && isset($inCopy[spl_object_id($at)]) && $pos === null) {
                return $loss->locatedAt(new Text(''));
            }

            return $node === null ? $loss : $loss->locatedAt($node);
        }, $counted));
        $paths = ViewRewrite::document($doc, $this->authoredForm(...), true, false);
        // Each rebuilt node stands as one authored node, so a node outside them keeps its path in the view; the
        // containers above a rebuilt node are new objects in `$paths`.
        $outside = static fn (Node $node): bool => isset($rebuilt[$node]);

        return $losses->diagnostics($doc, $mapped, $source, $paths, $outside);
    }

    /**
     * The authored form of a node of the view, for the paths of the losses; null for a node that has none.
     */
    private function authoredForm(Node $node): ?Node
    {
        return $this->rebuilt[$node] ?? null;
    }

    private function map(TypedMarkdownSnippets $expansion, Document $expanded, Document $view): void
    {
        $this->view = $view;
        $at = 0;
        foreach ((new NodeWalker($expanded))->walk() as $node) {
            $this->index[spl_object_id($node)] = $at++;
        }
        $this->nodes = $expanded === $view ? null : iterator_to_array((new NodeWalker($view))->walk(), false);
        $inTree = new WeakMap();
        foreach ((new NodeWalker($this->tree))->walk() as $node) {
            $inTree[$node] = true;
        }
        $standIns = $expansion->standIns();
        foreach ((new NodeWalker($expanded))->walk() as $node) {
            $authored = $standIns->of($node);
            $placed = $this->placed($node);
            if ($authored instanceof Node && $placed instanceof Node && $authored !== $placed && isset($inTree[$authored])) {
                $this->authored[$placed] = $authored;
            }
        }
        $this->pair($this->tree, $expanded, new NodeWalker($this->tree), new NodeWalker($expanded));
    }

    /**
     * The nodes still inside a copy after a transform rewrote its containers. Pairing stops where the transform
     * changed the shape, so unrelated inserted nodes never inherit an authored location.
     *
     * @return array<int, true>
     */
    private function copiedNodes(Document $doc): array
    {
        $inside = [];
        if ($this->view === null) {
            return $inside;
        }
        $walker = new NodeWalker($doc);
        $pending = [[$this->view, $doc]];
        while ($pending !== []) {
            [$before, $after] = array_pop($pending);
            if ($before::class !== $after::class) {
                continue;
            }
            $copy = ($this->authored[$before] ?? null) instanceof SnippetUse;
            if ($copy) {
                foreach ((new NodeWalker($after))->walk() as $descendant) {
                    $inside[spl_object_id($descendant)] = true;
                }

                continue;
            }
            $oldChildren = $walker->children($before);
            $newChildren = $walker->children($after);
            array_push($pending, ...$this->pairedChildren($oldChildren, $newChildren));
        }

        return $inside;
    }

    /**
     * Match nodes a transform kept by identity, then rewritten containers that retain a child identity.
     *
     * @param list<\MarkupCarve\Carve\Ast\Node> $before
     * @param list<\MarkupCarve\Carve\Ast\Node> $after
     *
     * @return list<array{\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node}>
     */
    private function pairedChildren(array $before, array $after): array
    {
        $pairs = [];
        $used = [];
        $unmatched = [];
        $byIdentity = [];
        foreach ($after as $at => $new) {
            $byIdentity[spl_object_id($new)] ??= $at;
        }
        foreach ($before as $old) {
            $at = $byIdentity[spl_object_id($old)] ?? null;
            if ($at === null) {
                $unmatched[] = $old;

                continue;
            }
            $used[$at] = true;
            $pairs[] = [$old, $after[$at]];
        }
        if ($unmatched === []) {
            return $pairs;
        }
        $descendants = $this->descendantPositions($after);
        foreach ($unmatched as $old) {
            $match = $this->sharedDescendantPosition($old, $after, $descendants, $used);
            if ($match !== null) {
                $used[$match] = true;
                $pairs[] = [$old, $after[$match]];
            }
        }

        return $pairs;
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return array<int, array<int, true>>
     */
    private function descendantPositions(array $nodes): array
    {
        $positions = [];
        foreach ($nodes as $at => $root) {
            foreach ((new NodeWalker($root))->walk() as $node) {
                if ($node !== $root) {
                    $positions[spl_object_id($node)][$at] = true;
                }
            }
        }

        return $positions;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $old
     * @param list<\MarkupCarve\Carve\Ast\Node> $after
     * @param array<int, array<int, true>> $descendants
     * @param array<int, true> $used
     */
    private function sharedDescendantPosition(Node $old, array $after, array $descendants, array $used): ?int
    {
        $matches = [];
        foreach ((new NodeWalker($old))->walk() as $node) {
            if ($node === $old) {
                continue;
            }
            foreach ($descendants[spl_object_id($node)] ?? [] as $at => $_) {
                if (!isset($used[$at]) && $old::class === $after[$at]::class) {
                    $matches[$at] = true;
                    if (count($matches) > 1) {
                        return null;
                    }
                }
            }
        }

        return array_key_first($matches);
    }

    /**
     * Walks the authored tree and the expanded one together while their shapes agree. A node of the view that is not the
     * authored node is recorded with its authored form: a container whose lists the expansion changed (a block use made
     * a paragraph, an inline use its copy), or any node of a decoded view.
     */
    private function pair(Node $authored, Node $expanded, NodeWalker $authoredWalker, NodeWalker $expandedWalker): void
    {
        $placed = $this->placed($expanded);
        if ($placed instanceof Node && $placed !== $authored) {
            $this->rebuilt[$placed] = $authored;
        }
        if ($authored === $expanded || $authored::class !== $expanded::class) {
            return;
        }
        $kids = $authoredWalker->children($authored);
        $copies = $expandedWalker->children($expanded);
        if (count($kids) !== count($copies)) {
            return;
        }
        foreach ($kids as $i => $kid) {
            $this->pair($kid, $copies[$i], $authoredWalker, $expandedWalker);
        }
    }

    /**
     * The node of the view that stands for `$node` of the expanded view.
     */
    private function placed(object $node): ?object
    {
        $at = $this->index[spl_object_id($node)] ?? null;
        if ($at === null) {
            return null;
        }

        return $this->nodes === null ? $node : $this->nodes[$at] ?? null;
    }

    /**
     * A use refused inside a copy is reported at the authored use's range with no path; any other at the use itself.
     */
    private function loss(TypedSnippetRefusal $refusal): RenderLoss
    {
        $node = $refusal->authored !== null ? new Text('', pos: $refusal->authored->pos) : $refusal->use;
        $slots = ['name' => $refusal->use->name, 'limit' => Expander::DEPTH];

        return new RenderLoss(
            $refusal->code,
            'warning',
            Message::fill($refusal->code, $slots),
            $refusal->use->pos?->file,
            null,
            $slots,
            null,
            $node,
        );
    }
}
