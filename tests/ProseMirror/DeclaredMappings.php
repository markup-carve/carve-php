<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\ProseMirror;

use MarkupCarve\Carve\ProseMirror\MappingEntry;
use MarkupCarve\Carve\ProseMirror\Placement;

/**
 * Reads the declared mapping rows in the frozen kit-wire fixture for typed bridge tests.
 */
final class DeclaredMappings
{
    /**
     * @param array<string, array<string, array<string, string|bool|array<string>>>> $fixture
     *
     * @return array<string, array<string, \MarkupCarve\Carve\ProseMirror\MappingEntry>>
     */
    public static function fromFixture(array $fixture): array
    {
        $mapping = [];
        foreach ($fixture as $kind => $entries) {
            foreach ($entries as $name => $entry) {
                $mapping[$kind][$name] = MappingEntry::declared(
                    as: Placement::from((string)$entry['as']),
                    class: (string)$entry['class'],
                    attributes: $entry['attributes'] ?? [],
                    content: $entry['content'] ?? false,
                    carve: $entry['carve'] ?? false,
                    marks: $entry['marks'] ?? false,
                );
            }
        }

        return $mapping;
    }
}
