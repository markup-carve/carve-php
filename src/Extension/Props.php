<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Value\JsonValue;

/**
 * Reads the string members of an extension node's `props`.
 *
 * @internal
 */
final class Props
{
    public static function string(?JsonValue $props, string $key): ?string
    {
        if ($props === null) {
            return null;
        }
        $decoded = json_decode($props->json, true, 512, JSON_THROW_ON_ERROR);
        $value = is_array($decoded) ? $decoded[$key] ?? null : null;

        return is_string($value) ? $value : null;
    }
}
