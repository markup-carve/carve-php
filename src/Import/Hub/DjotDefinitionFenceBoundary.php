<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Block\ListItem;
use Djot\Node\Node;

/**
 * Source boundary of a fence that belongs to the enclosing item rather than its definition description.
 *
 * @internal
 */
final class DjotDefinitionFenceBoundary
{
    /**
     * @param array<string> $sourceLines
     */
    public function __construct(private readonly array $sourceLines)
    {
    }

    /**
     * Find the first fence that starts outside the definition description.
     *
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     * @param int $end
     * @param array<int>|null $lineMap
     */
    public function at(Node $parent, array $lines, int $start, int $end, ?array $lineMap): ?int
    {
        if (!$parent instanceof ListItem) {
            return null;
        }
        $opener = $this->sourceLines[$lineMap[$start] ?? $start] ?? $lines[$start];
        if (preg_match('/^[ \t]*(?:[-+*]|[0-9]+[.)])[ \t]+/', $opener, $match) !== 1) {
            return null;
        }
        $column = strlen($match[0]);
        for ($at = $start + 1; $at < $end; $at++) {
            $source = $this->sourceLines[$lineMap[$at] ?? $at] ?? $lines[$at];
            if (strspn($source, " \t") <= $column && preg_match('/^[ \t]*(`{3,}|~{3,})(?:\s|$)/', $source) === 1) {
                return $at;
            }
        }

        return null;
    }
}
