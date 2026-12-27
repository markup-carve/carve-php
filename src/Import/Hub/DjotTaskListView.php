<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Node;

/**
 * Parse the virtual task marker view while preserving source consumption.
 *
 * @internal
 */
trait DjotTaskListView
{
    /**
     * @param \Djot\Node\Node $parent
     * @param array<string> $lines
     * @param int $start
     * @param array<int>|null $lineMap
     * @param array{content: string}|null $marker
     */
    private function parseListTaskView(Node $parent, array $lines, int $start, ?array $lineMap, ?array $marker): ?int
    {
        $split = (new DjotTaskMarkerView($this->djotLists))->split($lines, $lineMap, $start);
        [$view, $map, $original] = $split ?? [$lines, $lineMap, []];
        $consumed = parent::tryParseList($parent, $view, $start, $map);
        $this->restoreNestedItemOwnership($parent, $view, $start, $consumed);
        if ($split !== null) {
            (new DjotTaskQuoteParagraphs())->join($parent, $split[3]);
        }
        $consumed = $this->keepNestedStartListTight($parent, $view, $start, $consumed, $marker, $map);

        return $consumed !== null && $split !== null
            ? ($original[$start + $consumed - 1] ?? $start + $consumed - 1) - $start + 1
            : $consumed;
    }
}
