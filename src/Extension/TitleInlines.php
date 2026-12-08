<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Generated\SoftBreak;
use MarkupCarve\Carve\Ast\Generated\Text as TextNode;

/**
 * A title slot without the whitespace at its two ends, as the standard renderers write it.
 *
 * @internal
 */
final class TitleInlines
{
    /**
     * @param array<\MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return array<\MarkupCarve\Carve\Ast\Node> Empty when the title holds only whitespace.
     */
    public static function trimmed(array $nodes): array
    {
        $nodes = array_values($nodes);
        while ($nodes !== [] && self::blank($nodes[0])) {
            array_shift($nodes);
        }
        while ($nodes !== [] && self::blank($nodes[count($nodes) - 1])) {
            array_pop($nodes);
        }
        if ($nodes === []) {
            return [];
        }
        $last = count($nodes) - 1;
        if ($nodes[0] instanceof TextNode) {
            $nodes[0] = $nodes[0]->withValue(ltrim($nodes[0]->value, " \t\n\r\f"));
        }
        if ($nodes[$last] instanceof TextNode) {
            $nodes[$last] = $nodes[$last]->withValue(rtrim($nodes[$last]->value, " \t\n\r\f"));
        }

        return $nodes;
    }

    private static function blank(object $node): bool
    {
        return $node instanceof SoftBreak || $node instanceof TextNode && trim($node->value, " \t\n\r\f") === '';
    }
}
