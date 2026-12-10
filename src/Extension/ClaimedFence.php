<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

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
        if ($node->type !== 'block_extension') {
            return null;
        }
        $fallback = PlainText::nodes($node->f['fallback'] ?? []);
        if (
            count($fallback) !== 1 || $fallback[0]->type !== 'code_block'
            || !($fallback[0]->f['caption'] ?? null) instanceof Node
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
        $own = $node->f['caption'] ?? null;
        if ($own instanceof Node) {
            return $own;
        }
        $fence = self::captioned($node);
        $caption = $fence?->f['caption'] ?? null;

        return $caption instanceof Node ? $caption : null;
    }
}
