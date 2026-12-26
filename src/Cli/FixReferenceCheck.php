<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Cli;

use MarkupCarve\Carve\Diagnostics\ByteRange;

/**
 * Compares the references of a source with those of its fixed source.
 *
 * @internal
 */
final class FixReferenceCheck
{
    /**
     * The labels and headings of the source, by their places in the fixed source.
     *
     * @var array<int|string, \MarkupCarve\Carve\Diagnostics\ByteRange>|null
     */
    private ?array $anchors = null;

    /**
     * The references of the fixed source that no reference of the source has claimed, by type and place. A file that is
     * included twice has two at one place, in the same order before and after.
     *
     * @var array<string, list<\MarkupCarve\Carve\Cli\FixUse>>
     */
    private array $byPlace = [];

    /**
     * @param \MarkupCarve\Carve\Cli\FixReferences $before
     * @param \MarkupCarve\Carve\Cli\FixReferences $after
     * @param list<\MarkupCarve\Carve\Cli\FixMap> $passes
     */
    public function __construct(
        private readonly FixReferences $before,
        private readonly FixReferences $after,
        private readonly array $passes,
    ) {
    }

    /**
     * The references that the fixed document no longer resolves to the same target.
     *
     * @param int $end Stands for the place of a reference in an included file.
     *
     * @return list<\MarkupCarve\Carve\Cli\FixLostUse>
     */
    public function lost(int $end): array
    {
        $this->byPlace = [];
        foreach (array_reverse($this->after->uses) as $use) {
            $this->byPlace[$use->kind . ':' . $use->at][] = $use;
        }
        $lost = [];
        $moved = [];
        foreach ($this->before->uses as $use) {
            $places = $this->places($use->at);
            if ($places === null) {
                $moved[] = $use;

                continue;
            }
            $found = $this->claim($use, $places);
            if ($found === null || !$this->sameTarget($use, $found)) {
                $other = $found->target ?? $this->outer($places);
                $taker = $other === null ? null : $this->anchors()[$other] ?? null;
                $lost[] = $this->lostUse($use, is_int($places[0]) ? $places[0] : $end, $taker, $found === null);
            }
        }
        // A rewritten block has no offsets to follow, but the rewrite keeps each label in it.
        $unclaimed = array_merge(...array_values($this->byPlace));
        $left = array_count_values(array_map(static fn (FixUse $use): string => $use->id(), $unclaimed));
        foreach ($moved as $use) {
            $id = $use->id();
            $left[$id] = ($left[$id] ?? 0) - 1;
            if ($left[$id] < 0) {
                $lost[] = $this->lostUse($use, is_int($use->at) ? $use->at : $end, null);
            }
        }

        return $lost;
    }

    private function lostUse(FixUse $use, int $at, ?ByteRange $taker, bool $inLink = false): FixLostUse
    {
        return new FixLostUse($use->group, $at, $taker, $use->label ?? $use->whole, $inLink);
    }

    /**
     * The reference of the fixed source at one of the places.
     *
     * @param \MarkupCarve\Carve\Cli\FixUse $use
     * @param array{string|int, string|int} $places
     */
    private function claim(FixUse $use, array $places): ?FixUse
    {
        foreach ($places as $place) {
            $key = $use->kind . ':' . $place;
            if (($this->byPlace[$key] ?? []) !== []) {
                return array_pop($this->byPlace[$key]);
            }
        }

        return null;
    }

    /**
     * Where a place of the source may stand after the passes: before and after a text inserted at it.
     *
     * @return array{string|int, string|int}|null
     */
    private function places(string|int $place): ?array
    {
        if (is_string($place)) {
            return [$place, $place];
        }
        $before = $after = $place;
        foreach ($this->passes as $pass) {
            if ($pass->replaces($before) || $pass->replaces($after)) {
                return null;
            }
            $before = $pass->before($before);
            $after = $pass->after($after);
        }

        return [$before, $after];
    }

    /**
     * A target that a fix rewrote has no place to compare.
     */
    private function sameTarget(FixUse $use, FixUse $found): bool
    {
        if ($use->target === null || $found->target === null) {
            return $use->target === null;
        }
        $places = $this->places($use->target);

        return $places === null || in_array($found->target, $places, true);
    }

    /**
     * The target of the link that now stands around one of the places.
     *
     * @param array{string|int, string|int} $places
     */
    private function outer(array $places): string|int|null
    {
        foreach ($places as $place) {
            $nested = $this->byPlace['nested link:' . $place] ?? [];
            if ($nested !== []) {
                return $nested[0]->outer;
            }
        }

        return null;
    }

    /**
     * @return array<int|string, \MarkupCarve\Carve\Diagnostics\ByteRange>
     */
    private function anchors(): array
    {
        if ($this->anchors === null) {
            $this->anchors = [];
            foreach ($this->before->anchors() as $anchor) {
                foreach ($this->places($anchor->startOffset) ?? [] as $place) {
                    $this->anchors[$place] = $anchor;
                }
            }
        }

        return $this->anchors;
    }
}
