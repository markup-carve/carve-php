<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * Semantic keys from inside out (C2-H-075, C2-X-066); `q` wraps the existing elements and a `dfn` value becomes `title`.
 */
final class SemanticSpan
{
    /**
     * @var array<array{0: string, 1: string|null}>
     */
    public const KEYS = [
        ['abbr', 'title'], ['time', 'datetime'], ['samp', null], ['var', null], ['kbd', null],
        ['cite', null], ['dfn', 'title'], ['q', null],
    ];

    public static function bundle(): Bundle
    {
        $keys = [];
        foreach (self::KEYS as [$key, $attribute]) {
            $keys[] = new SemanticKey($key, $attribute);
        }

        return new Bundle([new ExtensionDefinition('carve.semanticSpan', '1', semanticKeys: $keys)]);
    }
}
