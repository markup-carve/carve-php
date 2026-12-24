<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use WeakMap;

/**
 * C2-H-186: the elements whose carrier the import reads as a snippet use.
 *
 * Of carriers with one ordinal only the first the reader comes to is a use, and only the reader knows which it reaches,
 * so a copy of the tree is then imported.
 *
 * @internal
 */
final class SnippetUses
{
    /**
     * @var \WeakMap<\MarkupCarve\Carve\Import\HtmlNode, true>
     */
    private WeakMap $uses;

    /**
     * The node each copy stands for.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Import\HtmlNode, \MarkupCarve\Carve\Import\HtmlNode>
     */
    private WeakMap $originals;

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $root
     * @param \MarkupCarve\Carve\Import\PageBreakCleanup $cleanup
     */
    public function __construct(HtmlNode $root, private readonly PageBreakCleanup $cleanup)
    {
        $this->uses = new WeakMap();
        $this->originals = new WeakMap();
        if ($this->collect($root)) {
            $this->uses = $this->accepted($root);
        }
    }

    public function has(HtmlNode $node): bool
    {
        return isset($this->uses[$node]);
    }

    /**
     * Collects the carriers whose mode is read on their element, and tells whether any two have one ordinal.
     */
    private function collect(HtmlNode $root): bool
    {
        $repeats = false;
        $ordinals = [];
        $pending = [$root];
        while ($pending !== []) {
            $node = array_pop($pending);
            array_push($pending, ...$node->children, ...$node->content ?? []);
            $value = $node->attr('data-carve-snippet');
            $carrier = $value === null ? null : new SnippetCarrier($value);
            if ($carrier === null || $carrier->name === null) {
                continue;
            }
            $repeats = $repeats || isset($ordinals[$carrier->ordinal]);
            $ordinals[$carrier->ordinal] = true;
            if ($this->fits($node, $carrier)) {
                $this->uses[$node] = true;
            }
        }

        return $repeats;
    }

    private function fits(HtmlNode $node, SnippetCarrier $carrier): bool
    {
        return $node->name === 'p'
            ? $carrier->mode === 'block' && !$this->cleanup->takes($node)
            : $carrier->mode === 'inline' && !Elements::isBlock($node);
    }

    /**
     * The nodes whose carrier an import of the tree accepts.
     *
     * @return \WeakMap<\MarkupCarve\Carve\Import\HtmlNode, true>
     */
    private function accepted(HtmlNode $root): WeakMap
    {
        $copy = $this->copy($root);
        $this->cleanup->apply($copy);
        $context = new ImportContext($this->cleanup->rawHtml, [], CopyBudget::for('', null));
        /** @var \WeakMap<\MarkupCarve\Carve\Import\HtmlNode, true> $accepted */
        $accepted = new WeakMap();
        $context->onSnippetUse = function (HtmlNode $node) use ($accepted): void {
            $original = $this->originals[$node] ?? null;
            if ($original !== null) {
                $accepted[$original] = true;
            }
        };
        Notes::collect($copy->children, $context);
        Templates::collect($copy->children, $context);
        if ($copy->children !== []) {
            (new BlockReader(new InlineReader($context)))->flow($copy->children, $copy, true);
        }

        return $accepted;
    }

    private function copy(HtmlNode $node): HtmlNode
    {
        $copy = clone $node;
        $copy->parent = null;
        $this->originals[$copy] = $node;
        $copy->children = $this->copies($node->children, $copy);
        $copy->content = $node->content === null ? null : $this->copies($node->content, $copy);

        return $copy;
    }

    /**
     * @param array<\MarkupCarve\Carve\Import\HtmlNode> $nodes
     * @param \MarkupCarve\Carve\Import\HtmlNode $parent
     *
     * @return array<\MarkupCarve\Carve\Import\HtmlNode>
     */
    private function copies(array $nodes, HtmlNode $parent): array
    {
        $copies = [];
        foreach ($nodes as $node) {
            $copy = $this->copy($node);
            $copy->parent = $node->parent === null ? null : $parent;
            $copies[] = $copy;
        }

        return $copies;
    }
}
