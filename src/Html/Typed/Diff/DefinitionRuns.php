<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\SnippetDefinition;

/**
 * C2-H-178, C2-H-216: the runs of definitions among the blocks of the after tree, each of which writes one template.
 *
 * @internal
 */
final class DefinitionRuns
{
    /**
     * The run at its first definition, by object id; an empty list at each later one.
     *
     * @var array<int, list<\MarkupCarve\Carve\Ast\BlockContent>>
     */
    private array $runs = [];

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $blocks
     */
    public function __construct(array $blocks)
    {
        $first = 0;
        $kind = null;
        foreach ($blocks as $block) {
            if (!$block instanceof AbbreviationDef && !$block instanceof SnippetDefinition) {
                $kind = null;

                continue;
            }
            if ($kind !== $block::class) {
                $kind = $block::class;
                $first = spl_object_id($block);
            } else {
                $this->runs[spl_object_id($block)] = [];
            }
            $this->runs[$first][] = $block;
        }
    }

    /**
     * @return list<\MarkupCarve\Carve\Ast\BlockContent>|null Null for a block that is no definition of the after tree.
     */
    public function at(Node|string|null $node): ?array
    {
        return $node instanceof Node ? $this->runs[spl_object_id($node)] ?? null : null;
    }
}
