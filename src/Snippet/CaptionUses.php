<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Snippet;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Extension\Extensions;
use MarkupCarve\Carve\Node;

/**
 * C2-N-073 and C2-N-074. Expand the child once. A transform may later expose the directive's fallback.
 *
 * @internal
 */
final class CaptionUses
{
    public function pair(Node $include): void
    {
        $source = $include->caption();
        $copy = ($include->children[0] ?? null)?->caption();
        if ($source !== null && $copy !== null) {
            $this->matchUses($source, $copy);
        }
    }

    private function matchUses(Node $source, Node $copy): void
    {
        foreach ($copy->children ?? [] as $i => $child) {
            $original = $source->children[$i] ?? null;
            if ($original === null || $original->kind !== $child->kind) {
                continue;
            }
            if ($child->kind !== NodeType::SnippetUse) {
                $this->matchUses($original, $child);
            } elseif ($child->f['name'] === $original->f['name']) {
                $child->layout['snippetAuthoredUse'] = $original;
                $child->layout['captionParent'] = $source;
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Node $use
     * @param int $at
     * @param array<\MarkupCarve\Carve\Node> $placed
     */
    public function mirror(Node $use, int $at, array $placed): void
    {
        $parent = $use->layout['captionParent'];
        $original = $use->layout['snippetAuthoredUse'];
        if (
            !$parent instanceof Node || $parent->children === null || !$original instanceof Node
            || ($parent->children[$at] ?? null) !== $original
        ) {
            return;
        }
        $fallback = [];
        foreach ($placed as $node) {
            $copy = Extensions::copy($node);
            if (($copy->layout[Placement::STANDS_FOR] ?? null) === $original && $copy->kind === NodeType::Text) {
                $copy->start = $original->start;
                $copy->end = $original->end;
            }
            $copy->layout[Placement::REPLACES] = $original;
            $fallback[] = $copy;
        }
        array_splice($parent->children, $at, 1, $fallback);
    }
}
