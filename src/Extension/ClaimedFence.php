<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Node;
use MarkupCarve\Carve\Resolve\PlainText;
use function count;
use function is_array;

/**
 * Internal engine type.
 *
 * @internal
 */
final class ClaimedFence
{
    public static function captioned(Node $node): ?Node
    {
        if ($node->kind !== NodeType::BlockExtension) {
            return null;
        }
        $fallback = PlainText::nodes($node->f['fallback'] ?? []);
        if (
            count($fallback) !== 1 || $fallback[0]->kind !== NodeType::CodeBlock
            || $fallback[0]->caption() === null
        ) {
            return null;
        }
        $source = $node->f['source'] ?? null;
        if (
            is_array($source) ? ($source['form'] ?? null) !== 'fence'
            : ($node->children !== null && $node->children !== []) || isset($node->f['slots'])
        ) {
            return null;
        }

        return $fallback[0];
    }

    public static function caption(Node $node): ?Node
    {
        $own = $node->caption();
        if ($own !== null) {
            return $own;
        }
        $fence = self::captioned($node);

        return $fence?->caption();
    }
}
