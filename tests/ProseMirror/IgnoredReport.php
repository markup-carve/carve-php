<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\ProseMirror\ProseMirrorToCarve;

/**
 * Reads the typed report as the former wire-shaped rows for legacy assertions.
 */
final class IgnoredReport
{
    /**
     * @return list<array{
     *     path: string, type: string, attribute: string,
     *     value: string|int|float|bool|null|array<array-key, string|int|float|bool|null>
     * }>
     */
    public static function rows(ProseMirrorToCarve $bridge): array
    {
        return array_map(static fn ($entry): array => [
            'path' => $entry->path,
            'type' => $entry->nodeType,
            'attribute' => $entry->attribute,
            'value' => json_decode($entry->value->json, true, 512, JSON_THROW_ON_ERROR),
        ], $bridge->ignoredAttributes());
    }
}
