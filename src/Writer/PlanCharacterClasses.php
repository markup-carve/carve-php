<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * Tests generated ASCII character sets against the planner's UTF-16 code units.
 *
 * @internal
 */
final class PlanCharacterClasses
{
    public static function contains(int $code, string $characters): bool
    {
        return $code >= 0 && $code < 128 && str_contains($characters, chr($code));
    }
}
