<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Test\Support;

/**
 * C2-W-117: the entry that a write adds for an extension list that nothing in its tree uses (carve#8935). Tests that declare
 * the same list for every tree take their expected losses with it.
 */
final class UnusedExtensionList
{
    /**
     * @param string $children The JSON of the content of the tree.
     * @param string $entry What the test compares of the entry.
     * @param string $name The one name that the list declares.
     *
     * @return list<string>
     */
    public static function losses(string $children, string $entry = '/extensions', string $name = 'x.y'): array
    {
        return str_contains($children, '"name":"' . $name . '"') ? [] : [$entry];
    }
}
