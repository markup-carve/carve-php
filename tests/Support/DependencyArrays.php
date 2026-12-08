<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Support;

use MarkupCarve\Carve\Include\IncludeDependency;

/**
 * `Carve::includeDependencies()` records as the arrays the engine's array API gives, for comparisons.
 */
final class DependencyArrays
{
    /**
     * @param array<\MarkupCarve\Carve\Include\IncludeDependency> $dependencies
     *
     * @return array<array{path: string, from: string|null, file: string|null, read: bool}>
     */
    public static function of(array $dependencies): array
    {
        return array_map(
            static fn (IncludeDependency $d): array => ['path' => $d->path, 'from' => $d->from, 'file' => $d->file, 'read' => $d->read],
            $dependencies,
        );
    }
}
