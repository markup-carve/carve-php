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
     * blocks once a block of the tree was removed, so a block then takes the span of a source block that equals it. A
     * caller takes no text from a span that does not read back as the block.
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
        for ($i = 0; isset($spans["/children/{$i}"]); $i++) {
            $known[implode(':', $spans["/children/{$i}"])] = $i;
        }
        $positions = [];
        $moved = $i > count($children);
        $related = true;
        foreach ($children as $at => $child) {
            $offsets = $this->nodeRead->offsets($child);
            if ($offsets !== null) {
                $positions[$at] = $known[implode(':', $offsets)] ?? null;
                $related = $related && $positions[$at] !== null;
                $moved = $moved || $positions[$at] !== $at;
            }
        }
        $source = $moved ? $layout?->bytes() : null;
        if ($source === null) {
            return $spans;
        }
        $placed = $spans;
        // A child that equals no source block was edited; it keeps its position if all positions of the tree fit the source.
        $places = $this->sourcePlaces($children, $positions, $source, $options) + ($related ? $positions : []);
        foreach ($places as $at => $place) {
            if (isset($spans["/children/{$place}"])) {
                $placed["/children/{$at}"] = $spans["/children/{$place}"];
            }
        }

        return $placed;
    }

    /**
     * The index of the source block that equals each child: the one at its position, at its path, or next in order.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param array<int, int|null> $positions
     * @param string $source
     * @param array<string, DecodedValue> $options
     *
     * @return array<int, int>
     */
    private function sourcePlaces(array $children, array $positions, string $source, array $options): array
    {
        $prints = $this->compare->prints();
        $blocks = [];
        $equal = [];
        foreach (array_values($this->nodeRead->childList($this->compare->read($source, $options))) as $place => $block) {
            $blocks[$place] = $prints->printNode($block);
            $equal[$blocks[$place]][] = $place;
        }
        $places = [];
        $cursor = [];
        $from = 0;
        foreach ($children as $at => $child) {
            $print = $prints->printNode($child);
            $position = $positions[$at] ?? null;
            $next = $cursor[$print] ?? 0;
            while (($equal[$print][$next] ?? $from) < $from) {
                $next++;
            }
            $cursor[$print] = $next;
            $place = match (true) {
                $position !== null && ($blocks[$position] ?? null) === $print => $position,
                $at >= $from && ($blocks[$at] ?? null) === $print => $at,
                default => $equal[$print][$next] ?? null,
            };
            if ($place !== null) {
                $from = $place + 1;
                $places[$at] = $place;
            }
        }

        return $places;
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
