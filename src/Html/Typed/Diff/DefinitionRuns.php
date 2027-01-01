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
     * For each definition and frontmatter block, in order: the run that starts there as the blocks of a document, or an
     * empty list. One object may stand at two places, so none is a key.
     *
     * @var list<list<\MarkupCarve\Carve\Ast\BlockContent>>
     */
    private array $runs = [];

    /**
     * The position in `$runs` of the open run.
     */
    private int $first = 0;

    /**
     * How many of them `at()` gave.
     */
    private int $given = 0;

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
                $this->runs[] = [$block];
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
                    $this->runs[] = [];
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
        if ($this->kind !== $block::class) {
            $this->kind = $block::class;
            $this->first = count($this->runs);
        }
        $this->runs[] = [];
        $this->runs[$this->first][] = $owned;
    }

    /**
     * The run at the next block of the after tree; the caller passes them in order.
     *
     * @return list<\MarkupCarve\Carve\Ast\BlockContent>|null Null for any other block.
     */
    public function at(Node|string|null $node): ?array
    {
        return $node instanceof AbbreviationDef || $node instanceof SnippetDefinition || $node instanceof Frontmatter
            ? $this->runs[$this->given++] ?? null : null;
    }
}
