<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Writer\Check\WriterState;

/**
 * @internal
 */
trait WriteAuthoredLeafLines
{
    /**
     * C2-W-066, C2-W-088: match each written row that ends in an unprotected CR to an authored quoted row.
     * The caller verifies the candidate against the whole group before accepting it.
     *
     * @return list<string>|null
     */
    private function quotedRowLines(WriterState $w, string $authored): ?array
    {
        $rows = [];
        foreach (explode("\n", $authored) as $line) {
            if (str_ends_with($line, "\r\"") || str_ends_with($line, "\r")) {
                $rows[] = $line;
            }
        }
        $lines = $w->lines;
        $index = 0;
        $changed = false;
        foreach ($lines as $at => $line) {
            // An already quoted field, e.g. one containing a separator, consumes its own record too.
            if (str_ends_with($line, "\r\"")) {
                $index++;
            } elseif (str_ends_with($line, "\r")) {
                $record = $rows[$index++] ?? '';
                if (str_ends_with($record, "\r\"")) {
                    $lines[$at] = $record;
                    $changed = true;
                }
            }
        }

        return $changed ? $lines : null;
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
}
