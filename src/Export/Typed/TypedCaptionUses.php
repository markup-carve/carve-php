<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use Closure;
use MarkupCarve\Carve\Ast\ChildListRewriter;
use MarkupCarve\Carve\Ast\DistinctNodes;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Html\Typed\TypedCopyFiles;
use MarkupCarve\Carve\Html\Typed\TypedViewOrigins;
use WeakMap;

/**
 * C2-N-074. The readonly fallback reuses the result of the child walk, including a refusal.
 *
 * @internal
 */
final class TypedCaptionUses
{
    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node\SnippetUse, \MarkupCarve\Carve\Ast\Node\SnippetUse>
     */
    private WeakMap $sources;

    /**
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node\SnippetUse, list<\MarkupCarve\Carve\Ast\Node>>
     */
    private WeakMap $fallbacks;

    public function __construct()
    {
        $this->sources = new WeakMap();
        $this->fallbacks = new WeakMap();
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\IncludeNode $include
     * @param \MarkupCarve\Carve\Html\Typed\TypedViewOrigins|null $origins
     * @param \Closure(\MarkupCarve\Carve\Ast\Node\BlockExtension): ?\MarkupCarve\Carve\Ast\Node\CodeBlock $fence
     */
    public function pair(IncludeNode $include, ?TypedViewOrigins $origins, Closure $fence): void
    {
        $child = $include->children[0] ?? null;
        if ($child instanceof BlockExtension) {
            $child = $fence($child);
        }
        if (($child instanceof CodeBlock || $child instanceof Table) && $child->caption !== null && $include->caption !== null) {
            $this->matchUses(new NodeWalker($child->caption), $include->caption, $child->caption, $origins);
        }
    }

    private function matchUses(NodeWalker $walker, Node $source, Node $copy, ?TypedViewOrigins $origins): void
    {
        if ($source->type() !== $copy->type()) {
            return;
        }
        if ($source instanceof SnippetUse && $copy instanceof SnippetUse && $source->name === $copy->name) {
            $this->sources[$copy] = $source;
            $origins?->copiedUse($copy, $source);

            return;
        }
        $originals = $walker->children($source);
        foreach ($walker->children($copy) as $i => $child) {
            if (isset($originals[$i])) {
                $this->matchUses($walker, $originals[$i], $child, $origins);
            }
        }
    }

    public function source(SnippetUse $use): SnippetUse
    {
        return $this->sources[$use] ?? $use;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\IncludeNode $include
     * @param \Closure(\MarkupCarve\Carve\Ast\Node\Caption): \MarkupCarve\Carve\Ast\Node\Caption $expand
     */
    public function fallback(IncludeNode $include, Closure $expand): IncludeNode
    {
        if ($include->caption === null) {
            return $include;
        }
        if ($include->children === null) {
            return $include->withCaption($expand($include->caption));
        }
        $caption = (new ChildListRewriter($this->replace(...)))->rewrite($include->caption);

        return $caption instanceof Caption ? $include->withCaption($caption) : $include;
    }

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function replace(array $nodes): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if ($node instanceof SnippetUse && isset($this->fallbacks[$node])) {
                array_push($out, ...$this->fallbacks[$node]);
                unset($this->fallbacks[$node]);
            } else {
                $out[] = $node;
            }
        }

        return $out;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\SnippetUse $use
     * @param array<int, \MarkupCarve\Carve\Ast\InlineContent|\MarkupCarve\Carve\Ast\Node> $placed
     * @param bool $refused
     * @param \MarkupCarve\Carve\Html\Typed\TypedViewOrigins|null $origins
     * @param \MarkupCarve\Carve\Html\Typed\TypedCopyFiles $files
     */
    public function remember(SnippetUse $use, array $placed, bool $refused, ?TypedViewOrigins $origins, TypedCopyFiles $files): void
    {
        $source = $this->sources[$use] ?? null;
        if ($source === null) {
            return;
        }
        unset($this->sources[$use]);
        $fallback = [];
        foreach ($placed as $node) {
            if (!$node instanceof Node) {
                continue;
            }
            $copy = $refused && $node instanceof Text ? $node->withPos($source->pos) : (new DistinctNodes())->copy($node);
            $originals = (new NodeWalker($node))->all();
            foreach ((new NodeWalker($copy))->all() as $i => $item) {
                $origins?->carry($originals[$i], $item);
                $files->carry($originals[$i], $item);
            }
            $fallback[] = $copy;
        }
        $this->fallbacks[$source] = $fallback;
    }
}
