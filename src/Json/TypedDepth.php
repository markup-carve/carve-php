<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use InvalidArgumentException;
use MarkupCarve\Carve\Ast\Generated\Document;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\NodeWalker;
use MarkupCarve\Carve\Generated\Tables;

/**
 * C2-A-171 on the readonly render and export paths: a tree with no parse behind it (a host's tree) nested past the
 * block or inline depth is refused with the error `decodeTree()` and the engine path raise for it.
 *
 * @internal
 */
final class TypedDepth
{
    /**
     * @throws \MarkupCarve\Carve\Json\CarveTreeError ! The reader's check on a tree past the depth.
     */
    public function refuse(Document $doc): void
    {
        if (TypedSources::origin($doc) !== null || !$this->exceeds($doc)) {
            return;
        }
        // The walk counts as the reader does; the reader's own check names the path of the first node past the bound.
        TreeReader::checkTreeOf(TypedTree::toInternal($doc));
    }

    /**
     * Whether the tree is deeper than `TreeReader::checkTree()` takes, counted as it counts.
     */
    private function exceeds(Document $doc): bool
    {
        $walker = new NodeWalker($doc);
        // Each entry: the node, then its block and inline counts.
        $pending = [[$doc, 0, 0]];
        try {
            while ($pending !== []) {
                /** @var array{\MarkupCarve\Carve\Ast\Node, int, int} $entry */
                $entry = array_pop($pending);
                [$node, $blocks, $inlines] = $entry;
                [$blocks, $inlines] = $this->counts($node, $blocks, $inlines);
                if ($blocks > Tables::BLOCK_DEPTH || $inlines > Tables::INLINE_DEPTH) {
                    return true;
                }
                if ($node->type()->value === 'include') {
                    // C2-A-171: the children of an expanded include start again at level 0.
                    $blocks = 0;
                }
                foreach ($walker->children($node) as $child) {
                    $pending[] = [$child, $blocks, $inlines];
                }
            }
        } catch (InvalidArgumentException) {
            // An undeclared extension slot: the render path refuses or routes that tree itself.
            return false;
        }

        return false;
    }

    /**
     * The block and inline counts at a node, from those of its parent.
     *
     * @return array{int, int}
     */
    private function counts(Node $node, int $blocks, int $inlines): array
    {
        $type = $node->type()->value;
        if (isset(TreeReader::INLINE[$type])) {
            return [$blocks, $inlines + (property_exists($node, 'children') ? 1 : 0)];
        }

        return [$blocks + (isset(TreeReader::CONTAINERS[$type]) ? 1 : 0), 0];
    }
}
