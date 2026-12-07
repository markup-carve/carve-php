<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Value\Attributes;

/**
 * Internal: the attribute edits the standard extension renderers share.
 *
 * @internal
 */
final class NodeAttributes
{
    /**
     * The attributes with `$classes` before the authored ones and `$pairs` after the authored pairs.
     *
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attrs
     * @param array<string> $classes
     * @param array<array{string, string}> $pairs
     * @param bool $drop Drop authored classes equal to the first of `$classes`.
     *
     * @return \MarkupCarve\Carve\Ast\Value\Attributes
     */
    public static function with(?Attributes $attrs, array $classes, array $pairs = [], bool $drop = false): Attributes
    {
        $own = $attrs->classes ?? [];
        if ($drop && $classes !== []) {
            $own = array_filter($own, static fn (string $c): bool => $c !== $classes[0]);
        }
        $all = array_values([...$classes, ...$own]);
        $keyValues = array_values([...$attrs->keyValues ?? [], ...$pairs]);

        return new Attributes($attrs?->id, $all === [] ? null : $all, $keyValues === [] ? null : $keyValues);
    }
}
