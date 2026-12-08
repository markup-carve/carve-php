<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Node;

/**
 * Internal: the tree edits the navigation extensions share (the carve-js `navigation/common.ts`).
 *
 * @internal
 */
final class NavTree
{
    public static function text(string $value): Node
    {
        $node = new Node('text');
        $node->f['value'] = $value;

        return $node;
    }
}
