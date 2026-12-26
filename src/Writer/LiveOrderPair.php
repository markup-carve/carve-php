<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * The orders of a tree and of its source side by side, which tell what became of each construct.
 *
 * @internal
 */
final class LiveOrderPair
{
    private ?LiveSharedLetters $shared = null;

    /**
     * @var array<string, array<string, true>>
     */
    private array $known = [];

    private readonly LiveOrder $tree;

    public function __construct(LiveOrder $tree, private readonly LiveOrder $source)
    {
        $this->tree = $tree->keptIn($source);
    }

    /**
     * Whether `$construct` of the source stands in the place of a text of the tree.
     */
    public function isAtText(LiveConstruct $construct): bool
    {
        $key = $construct->spelledKey();
        $this->known[$key] ??= $this->tree->isSpelled($key) ? $this->compare($key, $construct->part === LivePart::Raw) : [];

        return isset($this->known[$key][$construct->id()]);
    }

    /**
     * @return array<string, true> The ids of the constructs of `$key` that stand in the place of a text.
     */
    private function compare(string $key, bool $isRaw): array
    {
        $this->shared ??= new LiveSharedLetters($this->tree->letters(), $this->source->letters());
        $wanted = $this->shared->placesOfLeft($this->tree->of($key));
        $ids = [];
        foreach ($this->shared->placesOfRight($this->source->of($key)) as $place => $marks) {
            $ids += $this->atTexts($wanted[$place] ?? [], $marks, $isRaw);
        }

        return $ids;
    }

    /**
     * The owners in `$found` that stand where `$wanted` has a text. Only a lost raw node leaves its format in a text.
     *
     * @param array<\MarkupCarve\Carve\Writer\LiveMark> $wanted
     * @param array<\MarkupCarve\Carve\Writer\LiveMark> $found
     * @param bool $isRaw
     *
     * @return array<string, true>
     */
    private function atTexts(array $wanted, array $found, bool $isRaw): array
    {
        if (!$isRaw && $this->textCount($found) >= $this->textCount($wanted)) {
            return [];
        }
        $extra = count($found) - count($wanted);
        $texts = $this->withoutNodes($wanted, -$extra);
        $ids = [];
        foreach (array_reverse($this->withoutNodes(array_reverse($found), $extra)) as $at => $mark) {
            if ($mark->owner !== null && isset($texts[$at]) && $texts[$at]->owner === null) {
                $ids[$mark->owner->id()] = true;
            }
        }

        return $ids;
    }

    /**
     * `$marks` without the first `$count` of nodes: a node can be lost, a text stays.
     *
     * @param array<\MarkupCarve\Carve\Writer\LiveMark> $marks
     * @param int $count
     *
     * @return array<\MarkupCarve\Carve\Writer\LiveMark>
     */
    private function withoutNodes(array $marks, int $count): array
    {
        $kept = [];
        foreach ($marks as $mark) {
            if ($mark->owner === null || $count-- <= 0) {
                $kept[] = $mark;
            }
        }

        return $kept;
    }

    /**
     * @param array<\MarkupCarve\Carve\Writer\LiveMark> $marks
     */
    private function textCount(array $marks): int
    {
        return count(array_filter($marks, static fn (LiveMark $mark): bool => $mark->owner === null));
    }
}
