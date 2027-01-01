<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Frontmatter;
use MarkupCarve\Carve\Ast\Node\IncludeNode;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;

/**
 * C2-H-178, C2-H-216, C2-H-226: the definitions and frontmatter among the blocks of the after tree, in the runs of which
 * each writes one template.
 *
 * @internal
 */
final class DefinitionRuns
{
    /**
     * The run as the blocks of a document at its first node, by object id; an empty list at a node that writes no
     * template of its own.
     *
     * @var array<int, list<\MarkupCarve\Carve\Ast\BlockContent>>
     */
    private array $runs = [];

    /**
     * The first definition of the open run, by object id.
     */
    private int $first = 0;

    /**
     * @var class-string<\MarkupCarve\Carve\Ast\BlockContent>|null
     */
    private ?string $kind = null;

    public function __construct(Document $doc)
    {
        foreach ($doc->children as $block) {
            if ($block instanceof IncludeNode) {
                $this->included($block, $block);
            } elseif ($block instanceof Frontmatter) {
                $this->kind = null;
                $this->runs[spl_object_id($block)] = [$block];
            } else {
                $this->add($block, $block);
            }
        }
    }

    /**
     * The blocks of an expanded include in its place. Its abbreviations and frontmatter write no template (C2-N-079,
     * C2-N-021); a snippet definition stays in the include for the scope of the template (C2-H-215).
     */
    private function included(IncludeNode $include, IncludeNode $outer): void
    {
        if ($include->children === null) {
            $this->kind = null;
        }
        foreach ($include->children ?? [] as $block) {
            if ($block instanceof IncludeNode) {
                $this->included($block, $outer);
            } elseif ($block instanceof SnippetDefinition) {
                $this->add($block, $outer->withChildren([$block]));
            } else {
                $this->kind = null;
                if ($block instanceof AbbreviationDef || $block instanceof Frontmatter) {
                    $this->runs[spl_object_id($block)] = [];
                }
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\BlockContent $block
     * @param \MarkupCarve\Carve\Ast\BlockContent $owned The block as a child of the document.
     */
    private function add(BlockContent $block, BlockContent $owned): void
    {
        if (!$block instanceof AbbreviationDef && !$block instanceof SnippetDefinition) {
            $this->kind = null;

            return;
        }
        $id = spl_object_id($block);
        if ($this->kind !== $block::class) {
            $this->kind = $block::class;
            $this->first = $id;
        }
        $this->runs[$id] = [];
        $this->runs[$this->first][] = $owned;
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\BlockContent>|null Null for any other block of the after tree.
     */
    public function at(Node|string|null $node): ?array
    {
        return $node instanceof Node ? $this->runs[spl_object_id($node)] ?? null : null;
    }
}
