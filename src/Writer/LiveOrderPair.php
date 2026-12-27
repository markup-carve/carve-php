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
        $this->known[$key] ??= $this->tree->isSpelled($key) ? $this->compare($key, $construct->part) : [];

        return isset($this->known[$key][$construct->id()]);
    }

    /**
     * @return array<string, true> The ids of the constructs of `$key` that stand in the place of a text.
     */
    private function compare(string $key, LivePart $part): array
    {
        $this->shared ??= new LiveSharedLetters($this->tree->letters(), $this->source->letters());
        $wanted = $this->shared->placesOfLeft($this->tree->of($key));
        $ids = [];
        foreach ($this->shared->placesOfRight($this->source->of($key)) as $place => $marks) {
            $ids += $this->atTexts($wanted[$place] ?? [], $marks, $part);
        }

        return $ids;
    }

    /**
     * The owners in `$found` that stand where `$wanted` has a text. Only a lost raw node leaves its format in a text.
     *
     * @param array<\MarkupCarve\Carve\Writer\LiveMark> $wanted
     * @param array<\MarkupCarve\Carve\Writer\LiveMark> $found
     * @param \MarkupCarve\Carve\Writer\LivePart $part
     *
     * @return array<string, true>
     */
    private function atTexts(array $wanted, array $found, LivePart $part): array
    {
        if ($part !== LivePart::Raw && $this->textCount($found) >= $this->textCount($wanted)) {
            return [];
        }
        $extra = count($found) - count($wanted);
        $texts = $this->withoutLost($wanted, $found, $part);
        $ids = [];
        foreach (array_reverse($this->withoutNodes(array_reverse($found), $extra)) as $at => $mark) {
            if ($mark->owner !== null && isset($texts[$at]) && $texts[$at]->owner === null) {
                $ids[$mark->owner->id()] = true;
            }
        }

        return $ids;
    }

    /**
     * `$wanted` without the marks that `$found` lacks.
     *
     * @param array<\MarkupCarve\Carve\Writer\LiveMark> $wanted
     * @param array<\MarkupCarve\Carve\Writer\LiveMark> $found
     * @param \MarkupCarve\Carve\Writer\LivePart $part
     *
     * @return array<\MarkupCarve\Carve\Writer\LiveMark>
     */
    private function withoutLost(array $wanted, array $found, LivePart $part): array
    {
        $surplus = count($wanted) - count($found);
        $types = [];
        foreach ($found as $mark) {
            $types[$mark->owner?->type->value ?? ''] = true;
        }
        $hosted = [];
        foreach ($wanted as $mark) {
            if ($surplus > 0 && $mark->owner !== null && !isset($types[$mark->owner->type->value])) {
                $surplus--;
            } else {
                $hosted[] = $mark;
            }
        }
        $apart = [];
        $hostedAt = null;
        foreach ($hosted as $mark) {
            $hostedAt = $mark->owner === null ? $hostedAt : $mark->at;
            // The parse joins an attribute with the same ones behind it.
            $isJoined = $part === LivePart::Attribute && $mark->owner === null && $hostedAt === $mark->at;
            if ($surplus > 0 && $isJoined) {
                $surplus--;
            } else {
                $apart[] = $mark;
            }
        }

        return $this->withoutNodes($apart, $surplus);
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
