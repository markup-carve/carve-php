<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Writer\Check\WriterState;
use WeakMap;

/**
 * @internal
 *
 * @phpstan-import-type DecodedValue from \MarkupCarve\Carve\Writer\WriteSession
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
     * The longest authored source read for its leaves and that read: the whole document, which each fallback asks for.
     *
     * @var array{string, \MarkupCarve\Carve\Ast\Node\Document}|null
     */
    private ?array $authoredRead = null;

    /**
     * The byte span of each top-level block in the authored source, by path. C2-L-004: the paths of a sidecar name other
     * blocks once a block of the tree was removed, so a block then takes the span of its equal source block; without one
     * it keeps the span of its path. The layout of a group written alone has only the blocks of the group and is never
     * matched. A caller takes no text from a span that does not read back as the block.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param array<int, array{int, int, int, int, bool}> $ranges The first and last child of each group, and its bytes.
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param array<string, DecodedValue> $options
     *
     * @return array<string, array{int, int}>
     */
    private function authoredSpans(array $children, array $ranges, ?Layout $layout, array $options): array
    {
        $spans = $this->blockSpans($layout);
        // The blocks of a read-back stand in its source; those of its tree show whether one moved.
        $placed = $this->readTree !== null && count($this->readTree->children) === count($children)
            ? $this->nodeRead->childList($this->readTree) : $children;
        $moved = $this->lastBlock($layout) >= count($children) || $this->standsElsewhere($placed, $spans);
        $source = $moved ? $layout?->bytes() : null;
        if ($source === null) {
            return $spans;
        }
        $prints = $this->compare->prints();
        $blocks = [];
        $top = [];
        $known = [];
        foreach (array_values($this->nodeRead->childList($this->compare->read($source, $options))) as $place => $block) {
            $blocks[$place] = $prints->printNode($block);
            $offsets = $this->nodeRead->offsets($block);
            if ($offsets !== null) {
                $top[$place] = $offsets;
                $known[implode(':', $offsets)] = $place;
            }
        }
        $wanted = array_map($prints->printNode(...), $children);
        $places = $this->positionedPlaces($children, $wanted, $blocks, $known);
        $named = [];
        foreach (array_keys($wanted) as $at) {
            $named[$at] = $known[implode(':', $spans["/children/{$at}"] ?? [])] ?? null;
        }
        $places = $this->equalPlaces($wanted, $blocks, $places, $named);

        return $this->movedSpans($spans, $ranges, $places, $top);
    }

    /**
     * `$spans` with the span of the source block for each child of a group whose blocks all have one.
     *
     * @param array<string, array{int, int}> $spans
     * @param array<int, array{int, int, int, int, bool}> $ranges
     * @param array<int, int|null> $places
     * @param array<int, array{int, int}> $top The span of each source block.
     *
     * @return array<string, array{int, int}>
     */
    private function movedSpans(array $spans, array $ranges, array $places, array $top): array
    {
        foreach ($ranges as [$first, $last]) {
            // The source of a group is one slice, so its blocks must be neighbors there too.
            $group = [];
            $shift = ($places[$first] ?? $first) - $first;
            for ($at = $first; $at <= $last; $at++) {
                $place = $places[$at] ?? null;
                if ($place !== null && $place - $at === $shift && isset($top[$place])) {
                    $group["/children/{$at}"] = $top[$place];
                }
            }
            if (count($group) === $last - $first + 1) {
                foreach ($group as $path => $span) {
                    $spans[$path] = $span;
                }
            }
        }

        return $spans;
    }

    /**
     * Whether a child has another position than the span of its path: a layout can lack the entry of its last block. A
     * group written alone is not asked, so it does not parse the whole source.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param array<string, array{int, int}> $spans
     */
    private function standsElsewhere(array $children, array $spans): bool
    {
        foreach ($this->inGroups || $spans === [] ? [] : $children as $at => $child) {
            $offsets = $this->nodeRead->offsets($child);
            if ($offsets !== null && isset($spans["/children/{$at}"]) && $spans["/children/{$at}"] !== $offsets) {
                return true;
            }
        }

        return false;
    }

    /**
     * The index of the last top-level block a layout names, with or without a span.
     *
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     */
    private function lastBlock(?Layout $layout): int
    {
        $last = -1;
        foreach ($layout === null ? [] : $layout->nodes as $entry) {
            if (strrpos($entry->path, '/') === 9 && str_starts_with($entry->path, '/children/')) {
                $last = max($last, (int)substr($entry->path, 10));
            }
        }

        return $last;
    }

    /**
     * The index of the source block at the position of each child, or null where that block does not equal the child: the
     * child was edited or the tree comes from another source.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param array<int, string> $wanted The print of each child.
     * @param array<int, string> $blocks The print of each source block.
     * @param array<string, int> $known The index of each source block by its span.
     *
     * @return array<int, int|null>
     */
    private function positionedPlaces(array $children, array $wanted, array $blocks, array $known): array
    {
        $places = [];
        $edited = [];
        foreach ($children as $at => $child) {
            $offsets = $this->nodeRead->offsets($child);
            if ($offsets !== null) {
                $place = $known[implode(':', $offsets)] ?? null;
                $places[$at] = $place !== null && ($blocks[$place] ?? null) === $wanted[$at] ? $place : null;
                $edited[$at] = $places[$at] === null ? $place : null;
            }
        }

        return $this->withEditedPlaces($places, $edited);
    }

    /**
     * The places with that of each edited child between two others, one of which equals its source block, so the positions
     * are those of the source.
     *
     * @param array<int, int|null> $places
     * @param array<int, int|null> $edited The source block at the position of each child that does not equal it.
     *
     * @return array<int, int|null>
     */
    private function withEditedPlaces(array $places, array $edited): array
    {
        $behind = [];
        $next = PHP_INT_MAX;
        foreach (array_reverse($places, true) as $at => $place) {
            $behind[$at] = $next;
            $next = $place ?? $next;
        }
        // No child equals its source block.
        if ($next === PHP_INT_MAX) {
            return $places;
        }
        $before = -1;
        foreach ($places as $at => $place) {
            $own = $edited[$at] ?? null;
            if ($place === null && $own !== null && $own > $before && $own < $behind[$at]) {
                $places[$at] = $own;
            }
            $before = $places[$at] ?? $before;
        }

        return $places;
    }

    /**
     * The places with those of the nodes without a position. They are known only where the tree is the source with some
     * blocks removed, so where each child has an equal source block in order; otherwise only the given places are.
     *
     * @param array<int, string> $wanted The print of each child.
     * @param array<int, string> $blocks The print of each source block.
     * @param array<int, int|null> $places
     * @param array<int, int|null> $named The source block the layout names for the path of each child.
     *
     * @return array<int, int|null>
     */
    private function equalPlaces(array $wanted, array $blocks, array $places, array $named): array
    {
        if (count($places) === count($wanted)) {
            return $places;
        }
        $found = [];
        $from = 0;
        foreach ($wanted as $at => $print) {
            if (array_key_exists($at, $places)) {
                $place = $places[$at];
            } else {
                $path = $named[$at] ?? -1;
                $place = $path >= $from && $blocks[$path] === $print ? $path : $from;
                while (isset($blocks[$place]) && $blocks[$place] !== $print) {
                    $place++;
                }
            }
            if ($place === null || $place < $from || !isset($blocks[$place])) {
                return $places;
            }
            $found[$at] = $place;
            $from = $place + 1;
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

    /**
     * @param string $authored
     * @param array<string, DecodedValue> $options
     */
    private function authoredRead(string $authored, array $options): Document
    {
        if (isset($options['extensions']) || isset($options['scope'])) {
            return $this->compare->read($authored, $options);
        }
        if ($this->authoredRead !== null && $this->authoredRead[0] === $authored) {
            return $this->authoredRead[1];
        }
        $read = $this->compare->read($authored, $options);
        if (strlen($authored) > strlen($this->authoredRead[0] ?? '')) {
            $this->authoredRead = [$authored, $read];
        }

        return $read;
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
