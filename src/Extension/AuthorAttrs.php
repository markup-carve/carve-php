<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Value\Attributes;
use function in_array;

/**
 * Internal: reads and edits of the authored attributes a standard extension writes on its own element; the host writes
 * and filters them (`RenderHost::attributes()`).
 *
 * @internal
 */
final class AuthorAttrs
{
    /**
     * @var int
     */
    private const MAX_HEADER_COUNT = 10000;

    /**
     * The attributes without the keys `$keys` names, compared without ASCII case.
     *
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attrs
     * @param array<string> $keys
     *
     * @return \MarkupCarve\Carve\Ast\Value\Attributes|null
     */
    public static function without(?Attributes $attrs, array $keys): ?Attributes
    {
        if ($attrs === null || $attrs->keyValues === null) {
            return $attrs;
        }
        $kept = array_values(array_filter($attrs->keyValues, static fn (array $p): bool => !in_array(strtolower($p[0]), $keys, true)));

        return self::withPairs($attrs, $kept);
    }

    /**
     * The value of an authored key, compared without ASCII case.
     */
    public static function value(?Attributes $attrs, string $name): ?string
    {
        foreach ($attrs->keyValues ?? [] as [$key, $value]) {
            if (strtolower($key) === $name) {
                return $value;
            }
        }

        return null;
    }

    /**
     * The number of rows or columns an authored key of a list table counts; 0 for a count above the bound.
     */
    public static function headerCount(?Attributes $attrs, string $name): int
    {
        $value = self::value($attrs, $name);

        return $value !== null && preg_match('/^\d+$/D', $value) === 1 && (int)$value <= self::MAX_HEADER_COUNT ? (int)$value : 0;
    }

    public static function withClass(?Attributes $attrs, string $base): Attributes
    {
        return new Attributes($attrs?->id, [$base, ...$attrs->classes ?? []], $attrs?->keyValues);
    }

    /**
     * The attributes with a key added unless one of that name is authored.
     */
    public static function withDefault(?Attributes $attrs, string $name, string $value): Attributes
    {
        if ($attrs !== null && self::value($attrs, $name) !== null) {
            return $attrs;
        }

        return new Attributes($attrs?->id, $attrs?->classes, [...$attrs->keyValues ?? [], [$name, $value]]);
    }

    /**
     * The attributes with their key-value pairs replaced.
     *
     * @param \MarkupCarve\Carve\Ast\Value\Attributes|null $attrs
     * @param array<array{string, string}> $pairs
     *
     * @return \MarkupCarve\Carve\Ast\Value\Attributes|null
     */
    public static function withPairs(?Attributes $attrs, array $pairs): ?Attributes
    {
        $pairs = array_values($pairs);
        if ($attrs?->id === null && $attrs?->classes === null && $pairs === []) {
            return null;
        }

        return new Attributes($attrs?->id, $attrs?->classes, $pairs === [] ? null : $pairs);
    }
}
