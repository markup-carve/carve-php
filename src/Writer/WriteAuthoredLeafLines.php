<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * @internal
 */
trait WriteAuthoredLeafLines
{
    /**
     * The lines of a written group with each of its leaf blocks in its authored spelling, which the authored group
     * fallback compares its lines with (carve-js `authoredGroupReadsBack` after `authoredReadsBack`); null where a
     * read gives no block spans.
     *
     * @param array<int, string> $lines The written group.
     * @param string $authored The authored source of the group.
     * @param array<string, mixed> $options
     *
     * @return array<int, string>|null
     */
    private function authoredLeafLines(array $lines, string $authored, array $options): ?array
    {
        $written = implode("\n", $lines) . "\n";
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
}
