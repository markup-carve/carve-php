<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use Generator;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\BlockExtension;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\Paragraph;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Snippet\IncludedDefinitions;

/**
 * The snippet definitions that an include brought into a container, which holds no definition of its own (C2-A-052).
 *
 * @internal
 */
final readonly class IncludedSnippets
{
    private NodeWalker $walker;

    public function __construct(Document $doc, private TypedHtmlRenderer $r)
    {
        $this->walker = new NodeWalker($doc);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\BlockContent> $blocks
     *
     * @return \Generator<\MarkupCarve\Carve\Ast\BlockContent> Each block with the definitions below it behind it.
     */
    public function behind(array $blocks): Generator
    {
        foreach ($blocks as $block) {
            yield $block;

            if ($block instanceof Node && !$block instanceof SnippetDefinition) {
                yield from $this->below($block);
            }
        }
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\Node\SnippetDefinition> In the order of the expanded tree.
     */
    public function below(Node $node): array
    {
        $found = [];
        $pending = [$node];
        while (($next = array_pop($pending)) !== null) {
            if ($next instanceof SnippetDefinition) {
                $found[] = $next;
            } elseif ($next instanceof BlockExtension) {
                array_push($found, ...$this->ofExtension($next));
            } elseif ($this->entered($next)) {
                foreach (array_reverse($this->walker->children($next)) as $child) {
                    $pending[] = $child;
                }
            }
        }

        return $found;
    }

    /**
     * C2-N-077: the blocks of an include outside the profile are not written.
     */
    private function entered(Node $node): bool
    {
        return $node instanceof IncludeNode ? $this->r->flattens($node) : !$node instanceof InlineContent && !$node instanceof Paragraph;
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\Node\SnippetDefinition>
     */
    private function ofExtension(BlockExtension $node): array
    {
        // One object may stand in a slot and in the fallback.
        $found = $this->belowEach($this->walker->children($node->withFallback([])));
        $repeated = $this->belowEach($node->fallback);
        $name = static fn (SnippetDefinition $definition): string => $definition->name;

        return [...$found, ...(new IncludedDefinitions())->surplus($found, $repeated, $name)];
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent> $nodes
     *
     * @return list<\MarkupCarve\Carve\Ast\Node\SnippetDefinition>
     */
    private function belowEach(array $nodes): array
    {
        $found = [];
        foreach ($nodes as $node) {
            if ($node instanceof Node) {
                array_push($found, ...$this->below($node));
            }
        }

        return $found;
    }
}
