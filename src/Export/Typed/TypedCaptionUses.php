<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\SnippetUse;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Ast\NodeWalker;
use WeakMap;

/**
 * C2-N-074. The readonly fallback reuses the result of the child walk, including any refusal.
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
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node\SnippetUse, array<int, \MarkupCarve\Carve\Ast\InlineContent>>
     */
    private WeakMap $fallbacks;

    public function __construct()
    {
        $this->sources = new WeakMap();
        $this->fallbacks = new WeakMap();
    }

    public function pair(IncludeNode $include): void
    {
        $child = $include->children[0] ?? null;
        if (($child instanceof CodeBlock || $child instanceof Table) && $child->caption !== null && $include->caption !== null) {
            $this->matchUses(new NodeWalker($child->caption), $include->caption, $child->caption);
        }
    }

    private function matchUses(NodeWalker $walker, Node $source, Node $copy): void
    {
        if ($source->type() !== $copy->type()) {
            return;
        }
        if ($source instanceof SnippetUse && $copy instanceof SnippetUse && $source->name === $copy->name) {
            $this->sources[$copy] = $source;

            return;
        }
        $originals = $walker->children($source);
        foreach ($walker->children($copy) as $i => $child) {
            if (isset($originals[$i])) {
                $this->matchUses($walker, $originals[$i], $child);
            }
        }
    }

    public function source(SnippetUse $use): SnippetUse
    {
        return $this->sources[$use] ?? $use;
    }

    /**
     * @return array<int, \MarkupCarve\Carve\Ast\InlineContent>|null
     */
    public function fallback(SnippetUse $use): ?array
    {
        return $this->fallbacks[$use] ?? null;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\SnippetUse $use
     * @param array<int, \MarkupCarve\Carve\Ast\InlineContent> $placed
     * @param bool $refused
     */
    public function remember(SnippetUse $use, array $placed, bool $refused): void
    {
        $source = $this->sources[$use] ?? null;
        if ($source !== null) {
            if ($refused && $placed[0] instanceof Text) {
                $placed[0] = $placed[0]->withPos($source->pos);
            }
            $this->fallbacks[$source] = $placed;
        }
    }
}
