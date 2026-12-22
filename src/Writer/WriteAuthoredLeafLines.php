<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Writer\Check\AuthoredSlots;
use MarkupCarve\Carve\Writer\Check\Compare;
use MarkupCarve\Carve\Writer\Check\WriterState;

/**
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteAuthoredLeafLines
{
    /**
     * A caption can extend beyond an intervening comment that is last in tree order.
     *
     * @param array<string, array{int, int}> $spans
     * @param int $first
     * @param int $last
     *
     * @return array{int|null, int|null}
     */
    private function authoredExtent(array $spans, int $first, int $last): array
    {
        $end = $spans["/children/{$last}"][1] ?? null;
        for ($i = $first; $i < $last; $i++) {
            $end = max($end, $spans["/children/{$i}"][1] ?? null);
        }

        return [$spans["/children/{$first}"][0] ?? null, $end];
    }

    /**
     * The lines of a written group with each of its leaf blocks in its authored spelling, which the authored group
     * fallback compares its lines with (carve-js `authoredGroupReadsBack` after `authoredReadsBack`); null where a
     * read gives no block spans.
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w The group state, with its written lines.
     * @param string $authored The authored source of the group.
     *
     * @return array<int, string>|null
     */
    private function authoredLeafLines(WriterState $w, string $authored): ?array
    {
        $options = $w->options;
        $written = implode("\n", $w->lines) . "\n";
        $authoredLayout = $this->compare->readWithLayout($authored, $options);
        $parsed = $this->compare->readWithLayout($written, $options);
        $from = $this->blockSpans($authoredLayout->layout);
        $to = $this->blockSpans($parsed->layout);
        if ($from === [] || $to === []) {
            return null;
        }
        $read = $this->compare->withForms($parsed->tree);
        $authoredRead = null;
        $taken = [];
        foreach ($this->leafPaths($authoredLayout->tree, '') as $path => $leaf) {
            if (isset($from[$path], $to[$path])) {
                $taken[$path] = $this->authoredBlock($authored, $from[$path], $authoredRead, $options, $written, $to[$path], $read, $path);
            }
        }

        return explode("\n", substr($this->withBlocks($written, $to, $taken), 0, -1));
    }

    /**
     * The lines a fallback took for a group, with the leading pipes of their authored text escaped where the group still
     * reads back (C2-W-146).
     *
     * @param \MarkupCarve\Carve\Writer\Check\WriterState $w
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param list<string> $lines
     * @param bool $first
     * @param \MarkupCarve\Carve\Writer\Check\AuthoredSlots|null $slots The slots taken as authored, null for all.
     *
     * @return list<string>
     */
    private function escapedGroupPipes(WriterState $w, array $group, array $lines, bool $first, ?AuthoredSlots $slots): array
    {
        $lead = $first ? '' : "\n";
        $source = $lead . implode("\n", $lines) . "\n";
        $read = str_contains($source, '|') ? Compare::parseChunk($w, $source)->readonly() : null;
        if (!$read instanceof Document) {
            return $lines;
        }
        $leaves = $this->leafPaths($read, '');
        if ($slots !== null) {
            $taken = static fn (string $path): bool => isset($slots->content[$path . '/children']);
            $leaves = array_filter($leaves, $taken, ARRAY_FILTER_USE_KEY);
        }
        $escaped = (new AuthoredPipes($this->nodeRead))->escaped($source, $read, $leaves);
        if ($escaped === null || !$w->roundState()->groupEqual($group, Compare::parseChunk($w, $escaped)->children())) {
            return $lines;
        }

        return explode("\n", substr($escaped, strlen($lead), -1));
    }

    /**
     * `$source` with the leading pipes of the blocks at `$paths` escaped where it still reads back as `$print`.
     *
     * @param string $source
     * @param array<string> $paths
     * @param string $print
     * @param array<string, DecodedValue> $options
     */
    private function escapedBlockPipes(string $source, array $paths, string $print, array $options): string
    {
        if (!str_contains($source, '|')) {
            return $source;
        }
        $read = $this->compare->read($source, $options);
        $leaves = array_filter(array_map(fn (string $path): ?Node => $this->nodeAt($read, $path), $paths));
        $escaped = (new AuthoredPipes($this->nodeRead))->escaped($source, $read, $leaves);

        return $escaped !== null && $this->readsBack($escaped, $print, $options) ? $escaped : $source;
    }
}
