<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Writer\Check\WriterState;
use WeakMap;

/**
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
trait WriteAuthoredLeafLines
{
    /**
     * The leaves of each authored read; every group written alone asks for those of the same document.
     *
     * @var \WeakMap<\MarkupCarve\Carve\Ast\Node\Document, \MarkupCarve\Carve\Writer\AuthoredLeaves>|null
     */
    private ?WeakMap $authoredLeaves = null;

    /**
     * The byte span of each top-level block in the authored source, by path. C2-L-004: the paths of a sidecar name other
     * blocks once a block of the tree was removed, so the position of a node goes first (carve-js
     * `authoredGroupSource`) where the layout has a block there. Without positions, a tree with fewer blocks than the
     * source takes the span of the next equal block. A caller takes no text from a span that does not read back.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     *
     * @return array<string, array{int, int}>
     */
    private function authoredSpans(array $children, ?Layout $layout, array $options): array
    {
        $spans = $this->blockSpans($layout);
        $known = [];
        foreach ($spans as [$start, $end]) {
            $known["{$start}:{$end}"] = true;
        }
        $removed = isset($spans['/children/' . count($children)]);
        $unplaced = [];
        foreach ($children as $at => $child) {
            $offsets = $this->nodeRead->offsets($child);
            if ($offsets === null) {
                $unplaced[$at] = $child;
            } elseif (isset($known["{$offsets[0]}:{$offsets[1]}"])) {
                $spans["/children/{$at}"] = $offsets;
            }
        }
        $source = $removed && $unplaced !== [] ? $layout?->bytes() : null;

        return $source === null ? $spans : $this->matchedSpans($unplaced, $source, $options) + $spans;
    }

    /**
     * The spans of the blocks that equal a block of the source, matched in order.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param string $source
     * @param array<string, DecodedValue> $options
     *
     * @return array<string, array{int, int}>
     */
    private function matchedSpans(array $children, string $source, array $options): array
    {
        $prints = $this->compare->prints();
        $places = [];
        $blocks = array_values($this->nodeRead->childList($this->compare->read($source, $options)));
        foreach ($blocks as $place => $block) {
            $places[$prints->printNode($block)][] = $place;
        }
        $spans = [];
        $cursor = [];
        $from = 0;
        foreach ($children as $at => $child) {
            $print = $prints->printNode($child);
            $next = $cursor[$print] ?? 0;
            while (($places[$print][$next] ?? $from) < $from) {
                $next++;
            }
            $cursor[$print] = $next;
            $place = $places[$print][$next] ?? null;
            $offsets = $place === null ? null : $this->nodeRead->offsets($blocks[$place]);
            if ($place !== null && $offsets !== null) {
                $spans["/children/{$at}"] = $offsets;
                $from = $place + 1;
            }
        }

        return $spans;
    }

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
        $authoredLeaves = null;
        $taken = [];
        foreach ($this->leafPaths($authoredLayout->tree, '') as $path => $leaf) {
            if (isset($from[$path], $to[$path])) {
                $taken[$path] = $this->authoredBlock(
                    $authored,
                    $from[$path],
                    $authoredLeaves,
                    $options,
                    $written,
                    $to[$path],
                    $read,
                    $path,
                );
            }
        }

        return explode("\n", substr($this->withBlocks($written, $to, $taken), 0, -1));
    }

    private function authoredLeaves(Document $read): AuthoredLeaves
    {
        $this->authoredLeaves ??= new WeakMap();
        $known = $this->authoredLeaves[$read] ?? null;
        if ($known !== null) {
            return $known;
        }
        $leaves = [];
        foreach ($this->leafPaths($read, '') as $leaf) {
            $range = $this->inlineRange($leaf);
            if ($range !== null) {
                $leaves[$range[0]] = [...$range, $leaf];
            }
        }
        ksort($leaves);

        return $this->authoredLeaves[$read] = new AuthoredLeaves(array_values($leaves));
    }
}
