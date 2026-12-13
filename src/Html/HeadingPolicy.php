<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

/**
 * Element and carrier order for a rendered heading.
 *
 * @internal
 */
final class HeadingPolicy
{
    public static function tag(int $level): string
    {
        return $level > 6 ? 'div' : 'h' . $level;
    }

    public static function sourceLevel(int $level, int $shift, bool $roundtrip): ?int
    {
        return $roundtrip && $shift !== 0 ? $level - $shift : null;
    }

    /**
     * The id carrier follows the role unless a source-level carrier separates them.
     *
     * @param array<array{0: string, 1: string|null}> $carriers
     * @param bool $roundtrip
     * @param int $shift
     * @param int $level
     *
     * @return array<array{0: string, 1: string|null}>
     */
    public static function structural(array $carriers, int $level, int $shift, bool $roundtrip): array
    {
        $element = $level > 6 ? [['role', 'heading'], ['aria-level', (string)$level]] : [];
        $source = self::sourceLevel($level, $shift, $roundtrip);
        if ($source === null) {
            return [...$element, ...$carriers];
        }

        return [...$carriers, ['data-carve-source-level', (string)$source], ...$element];
    }
}
