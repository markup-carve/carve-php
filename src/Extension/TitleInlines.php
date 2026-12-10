<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Generated\SoftBreak;
use MarkupCarve\Carve\Ast\Generated\Text as TextNode;
use function count;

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
        while ($nodes !== [] && self::blank(end($nodes))) {
            array_pop($nodes);
        }
        if ($nodes === []) {
            return [];
        }
        // An unchanged node stays the parsed one, which the engine render path maps without a conversion.
        $last = count($nodes) - 1;
        $first = $nodes[0];
        $trimmed = $first instanceof TextNode ? ltrim($first->value, " \t\n\r\f") : null;
        if ($first instanceof TextNode && $trimmed !== $first->value) {
            $nodes[0] = $first->withValue((string)$trimmed);
        }
        $end = $nodes[$last];
        $trimmed = $end instanceof TextNode ? rtrim($end->value, " \t\n\r\f") : null;
        if ($end instanceof TextNode && $trimmed !== $end->value) {
            $nodes[$last] = $end->withValue((string)$trimmed);
        }

        return $nodes;
    }

    private static function blank(object $node): bool
    {
        return $node instanceof SoftBreak || $node instanceof TextNode && trim($node->value, " \t\n\r\f") === '';
    }
}
