<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\ChildSlot;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Abbreviation;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\CaptionNumber;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Heading;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\InlineExtension;
use MarkupCarve\Carve\Ast\Node\InlineFootnote;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\ListNode;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Xref;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Resolve\ResolveResults;
use WeakMap;

/**
 * The tree of a parse with the results an export reads. A parse resolves the view of an extension node that its renderer
 * writes, or the fallback where none is registered (C2-X-032). The rows and the fallback of a list table hold the same
 * content, so each takes the results of the other.
 *
 * @internal
 */
final class TypedParsedView
{
    /**
     * The node of the other view whose results each node takes.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, \MarkupCarve\Carve\Ast\Node>
     */
    private WeakMap $twins;

    /**
     * The nodes above a node with a twin.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node, true>
     */
    private WeakMap $above;

    private NodeWalker $walker;

    private ResolveResults $results;

    public function __construct()
    {
        $this->twins = new WeakMap();
        $this->above = new WeakMap();
        $this->results = new ResolveResults();
    }

    /**
     * Null where an extension node holds a node without results, so the export resolves the tree again.
     */
    public function of(Document $doc): ?Document
    {
        if ($doc->extensions === null) {
            return $doc;
        }
        $this->walker = new NodeWalker($doc);
        $pending = [[$doc, -1]];
        $nodes = [];
        $parents = [];
        while ($pending !== []) {
            [$node, $parent] = array_pop($pending);
            if ($node instanceof BlockExtension || $node instanceof InlineExtension) {
                if (!$this->paired($node) && !$this->resolved($this->walker->children($node))) {
                    return null;
                }
                if (isset($this->above[$node])) {
                    $this->markAbove($parent, $nodes, $parents);
                }

                continue;
            }
            $at = count($nodes);
            $nodes[] = $node;
            $parents[] = $parent;
            foreach ($this->walker->children($node) as $child) {
                $pending[] = [$child, $at];
            }
        }

        return count($this->twins) === 0 ? $doc : $this->filled($doc);
    }

    /**
     * Whether the rows and the fallback of a list table have one shape, and each result stands in one of them.
     */
    private function paired(BlockExtension|InlineExtension $node): bool
    {
        $title = new TypedListTableTitle();
        if (!$node instanceof BlockExtension || !$title->isListTable($node) || !$this->resolved($title->caption($node))) {
            return false;
        }
        $rows = $node->slots->items['rows'] ?? [];
        $row = $rows[0] ?? null;
        $copy = $node->fallback[0] ?? null;
        if (count($rows) !== 1 || count($node->fallback) !== 1 || !$row instanceof ListNode || !$copy instanceof ListNode) {
            return false;
        }
        $pending = [[$row, $copy, -1]];
        $twins = [];
        $views = [[], []];
        $parents = [];
        while ($pending !== []) {
            [$row, $copy, $parent] = array_pop($pending);
            // The columns of a table take their results from its head, which this does not derive.
            if ($row::class !== $copy::class || $row instanceof Table) {
                return false;
            }
            $unresolved = $this->unresolved($row);
            if ($unresolved !== $this->unresolved($copy)) {
                $twins[] = $unresolved ? [$row, $copy, 0, $parent] : [$copy, $row, 1, $parent];
            } elseif ($unresolved) {
                return false;
            }
            $children = $this->walker->children($row);
            $copies = $this->walker->children($copy);
            if (count($children) !== count($copies) || $row !== $copy && !$this->sameContent($row, $copy, $children === [])) {
                return false;
            }
            $at = count($parents);
            [$views[0][], $views[1][], $parents[]] = [$row, $copy, $parent];
            foreach ($children as $index => $child) {
                $pending[] = [$child, $copies[$index], $at];
            }
        }
        foreach ($twins as [$one, $twin, $view, $parent]) {
            $this->twins[$one] = $twin;
            $this->markAbove($parent, $views[$view], $parents);
            $this->above[$node] = true;
        }

        return true;
    }

    /**
     * Whether two nodes of one class can take each other's results. A host extension may return rows and a fallback that
     * differ in content.
     */
    private function sameContent(Node $node, Node $other, bool $isLeaf): bool
    {
        if ($node instanceof Link && $other instanceof Link) {
            return $node->key === $other->key && $node->namespace === $other->namespace;
        }

        return !$isLeaf || $this->results->cleared($node) == $this->results->cleared($other);
    }

    /**
     * @param int $at
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param list<int> $parents The index of the node above each node, -1 for the first.
     */
    private function markAbove(int $at, array $nodes, array $parents): void
    {
        while ($at >= 0 && !isset($this->above[$nodes[$at]])) {
            $this->above[$nodes[$at]] = true;
            $at = $parents[$at];
        }
    }

    private function filled(Document $doc): Document
    {
        $rewriter = new ChildListRewriter($this->filledList(...), enter: fn (Node $node): bool => isset($this->above[$node]));

        return $rewriter->document($doc);
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     * @param \MarkupCarve\Carve\Ast\ChildSlot $slot
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function filledList(array $nodes, ChildSlot $slot): array
    {
        return array_map($this->filledNode(...), $nodes);
    }

    private function filledNode(Node $node): Node
    {
        $twin = $this->twins[$node] ?? null;
        if ($twin === null) {
            return $node;
        }
        $out = $this->results->taken($node, $twin);
        if (isset($this->above[$node])) {
            $this->above[$out] = true;
        }

        return $out;
    }

    /**
     * @param array<object> $pending
     */
    private function resolved(array $pending): bool
    {
        while ($pending !== []) {
            $node = array_pop($pending);
            if (!$node instanceof Node) {
                continue;
            }
            if ($this->unresolved($node)) {
                return false;
            }
            array_push($pending, ...$this->walker->children($node));
        }

        return true;
    }

    private function unresolved(Node $node): bool
    {
        return match (true) {
            $node instanceof SnippetUse => true,
            $node instanceof Heading => $node->generatedId === null && $node->attrs?->id === null,
            $node instanceof FootnoteRef, $node instanceof InlineFootnote, $node instanceof Math => $node->number === null,
            $node instanceof CaptionNumber => $node->n === null,
            $node instanceof Link, $node instanceof Xref => $node->href === null,
            $node instanceof Image => $node->src === null,
            $node instanceof Abbreviation => $node->expansion === null,
            default => false,
        };
    }
}
