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
     * blocks once a block of the tree was removed, so a block then takes the span of its own source block. The layout of
     * a group written alone has only the blocks of the group and is never matched. A caller takes no text from a span
     * that does not read back as the block.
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
        $source = isset($spans['/children/' . count($children)]) ? $layout?->bytes() : null;
        if ($source === null) {
            return $spans;
        }
        $prints = $this->compare->prints();
        $blocks = [];
        foreach (array_values($this->nodeRead->childList($this->compare->read($source, $options))) as $place => $block) {
            $blocks[$place] = $prints->printNode($block);
        }
        $wanted = array_map($prints->printNode(...), $children);
        $places = $this->positionedPlaces($children, $wanted, $blocks, $spans);
        $placed = $spans;
        foreach ($places + $this->equalPlaces($wanted, $blocks, $places) as $at => $place) {
            if (isset($spans["/children/{$place}"])) {
                $placed["/children/{$at}"] = $spans["/children/{$place}"];
            }
        }

        return $placed;
    }

    /**
     * The index of the source block at the position of each child that equals it. A child that was edited counts too if
     * another one is equal and all positions fit the source, since the tree then comes from it.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param array<int, string> $wanted The print of each child.
     * @param array<int, string> $blocks The print of each source block.
     * @param array<string, array{int, int}> $spans
     *
     * @return array<int, int>
     */
    private function positionedPlaces(array $children, array $wanted, array $blocks, array $spans): array
    {
        $known = [];
        for ($i = 0; isset($spans["/children/{$i}"]); $i++) {
            $known[implode(':', $spans["/children/{$i}"])] = $i;
        }
        $positions = [];
        $equal = [];
        $related = true;
        foreach ($children as $at => $child) {
            $offsets = $this->nodeRead->offsets($child);
            $place = $offsets === null ? null : $known[implode(':', $offsets)] ?? null;
            if ($place === null) {
                $related = $related && $offsets === null;

                continue;
            }
            $positions[$at] = $place;
            if (($blocks[$place] ?? null) === $wanted[$at]) {
                $equal[$at] = $place;
            }
        }

        return $related && $equal !== [] ? $positions : $equal;
    }

    /**
     * The index of an equal source block for each child without a place: the one at its path, or the next one in order.
     *
     * @param array<int, string> $wanted The print of each child.
     * @param array<int, string> $blocks The print of each source block.
     * @param array<int, int> $places
     *
     * @return array<int, int>
     */
    private function equalPlaces(array $wanted, array $blocks, array $places): array
    {
        $free = array_diff_key($blocks, array_flip($places));
        $equal = [];
        foreach ($free as $place => $print) {
            $equal[$print][] = $place;
        }
        $found = [];
        $cursor = [];
        $from = 0;
        foreach ($wanted as $at => $print) {
            $place = $places[$at] ?? null;
            if ($place === null) {
                $next = $cursor[$print] ?? 0;
                while (($equal[$print][$next] ?? $from) < $from) {
                    $next++;
                }
                $cursor[$print] = $next;
                $place = $at >= $from && ($free[$at] ?? null) === $print ? $at : $equal[$print][$next] ?? null;
            }
            if ($place !== null) {
                $found[$at] = $place;
                $from = $place + 1;
            }
        }

        return $found;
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
