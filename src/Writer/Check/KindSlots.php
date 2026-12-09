<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * The inline lists of a block that are leaf blocks of their own for C2-W-088, and the caption it holds (carve-js
 * `kindBlocks` with `inlineTitleOf` and `writtenCaption`).
 *
 * @internal
 */
final class KindSlots
{
    /**
     * The node's inline title, then its inline children where it is an inline parent.
     *
     * @return list<list<\MarkupCarve\Carve\Writer\Check\Node>>
     */
    public function inlineLists(Node $node): array
    {
        $lists = [];
        $title = $node->kind === NodeType::CodeBlock ? null : $node->slot('title');
        if ($title !== null) {
            $lists[] = $title;
        }
        if (Compare::isInlineParent($node)) {
            $lists[] = $node->children();
        }

        return $lists;
    }

    /**
     * The caption of a node, or of the captioned code block an extension node claimed (C2-X-082).
     */
    public function caption(Node $node): ?Node
    {
        $fallback = $node->kind === NodeType::BlockExtension ? $node->slot('fallback') ?? [] : [];
        $fence = count($fallback) === 1 && $fallback[0]->kind === NodeType::CodeBlock ? $fallback[0] : null;

        return ($node->slot('caption') ?? $fence?->slot('caption') ?? [])[0] ?? null;
    }
}
