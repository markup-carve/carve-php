<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * The letters that two texts in UTF-32 share in one order. The cost is linear: each step passes what it looked at.
 *
 * @internal
 */
final class LiveSharedLetters
{
    /**
     * The lengths of the groups that the texts are matched by: the shorter ones fill the gaps of the longer ones.
     *
     * @var array<int>
     */
    private const GROUPS = [32, 16, 8, 4, 2];

    /**
     * @var array<array{int, int, int}> Where shared letters start in the left and in the right text, and how many.
     */
    private array $ranges = [];

    /**
     * @var array<int> How many shared letters stand before each range.
     */
    private array $before = [];

    public function __construct(private readonly string $one, private readonly string $other)
    {
        $all = $this->shareStart(new LiveGap(0, intdiv(strlen($one), 4), 0, intdiv(strlen($other), 4)));
        $gaps = [$this->shareEnd($all, self::GROUPS[0])];
        foreach (self::GROUPS as $size) {
            $rest = [];
            foreach ($gaps as $gap) {
                array_push($rest, ...$this->match($gap, $size));
            }
            $gaps = $rest;
        }
        // Single letters come last: at the end of a gap, they often belong to a lost node.
        foreach ($gaps as $gap) {
            $this->shareEnd($this->shareStart($gap), 1);
        }
        sort($this->ranges);
        $count = 0;
        foreach ($this->ranges as [, , $length]) {
            $this->before[] = $count;
            $count += $length;
        }
    }

    /**
     * How many shared letters stand before the letter `$at` of a text: 0 is the left one, 1 the right one.
     */
    private function count(int $at, int $text): int
    {
        $from = 0;
        $to = count($this->ranges);
        while ($from < $to) {
            $middle = intdiv($from + $to, 2);
            if ($this->ranges[$middle][$text] < $at) {
                $from = $middle + 1;
            } else {
                $to = $middle;
            }
        }
        if ($from === 0) {
            return 0;
        }
        $range = $this->ranges[$from - 1];

        return $this->before[$from - 1] + min($range[2], $at - $range[$text]);
    }

    /**
     * @param array<\MarkupCarve\Carve\Writer\LiveMark> $marks Marks of the left text.
     *
     * @return array<int, array<\MarkupCarve\Carve\Writer\LiveMark>> The marks by the number of shared letters before them.
     */
    public function placesOfLeft(array $marks): array
    {
        return $this->places($marks, 0);
    }

    /**
     * @param array<\MarkupCarve\Carve\Writer\LiveMark> $marks Marks of the right text.
     *
     * @return array<int, array<\MarkupCarve\Carve\Writer\LiveMark>> The marks by the number of shared letters before them.
     */
    public function placesOfRight(array $marks): array
    {
        return $this->places($marks, 1);
    }

    /**
     * @param array<\MarkupCarve\Carve\Writer\LiveMark> $marks
     * @param int $text
     *
     * @return array<int, array<\MarkupCarve\Carve\Writer\LiveMark>>
     */
    private function places(array $marks, int $text): array
    {
        $places = [];
        foreach ($marks as $mark) {
            $places[$this->count($mark->at, $text)][] = $mark;
        }

        return $places;
    }

    private function isShared(int $at, int $place): bool
    {
        return substr_compare($this->one, substr($this->other, 4 * $place, 4), 4 * $at, 4) === 0;
    }

    /**
     * Shares the letters that both texts of `$gap` start with, and gives what is left.
     */
    private function shareStart(LiveGap $gap): LiveGap
    {
        $length = 0;
        $most = min($gap->to - $gap->from, $gap->end - $gap->start);
        while ($length < $most && $this->isShared($gap->from + $length, $gap->start + $length)) {
            $length++;
        }
        if ($length > 0) {
            $this->ranges[] = [$gap->from, $gap->start, $length];
        }

        return $gap->behind($gap->from + $length, $gap->start + $length);
    }

    /**
     * Shares the letters that both texts of `$gap` end with if there are `$least` of them, and gives what is left.
     */
    private function shareEnd(LiveGap $gap, int $least): LiveGap
    {
        $length = 0;
        $most = min($gap->to - $gap->from, $gap->end - $gap->start);
        while ($length < $most && $this->isShared($gap->to - $length - 1, $gap->end - $length - 1)) {
            $length++;
        }
        if ($length < $least) {
            return $gap;
        }
        $rest = new LiveGap($gap->from, $gap->to - $length, $gap->start, $gap->end - $length);
        $this->ranges[] = [$rest->to, $rest->end, $length];

        return $rest;
    }

    /**
     * Matches `$gap` by groups of `$size` letters.
     *
     * @return array<\MarkupCarve\Carve\Writer\LiveGap> The gaps that stay.
     */
    private function match(LiveGap $gap, int $size): array
    {
        $rest = [];
        $left = $this->shareStart($gap);
        $groups = new LiveGroups($this->one, $left, $size);
        while ($left->isOpen()) {
            $next = $groups->nearest($this->other, $left);
            $before = $left->before($next);
            if ($before->isOpen()) {
                $rest[] = $before;
            }
            $left = $this->shareStart($next);
        }

        return $rest;
    }
}
