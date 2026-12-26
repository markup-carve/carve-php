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
     * @var array<int, int> The shared letters of the left text; then how many of them stand before each letter and the end.
     */
    private array $left = [];

    /**
     * @var array<int, int> The same for the right text.
     */
    private array $right = [];

    public function __construct(private readonly string $one, private readonly string $other)
    {
        $gaps = [new LiveGap(0, intdiv(strlen($one), 4), 0, intdiv(strlen($other), 4))];
        foreach (self::GROUPS as $size) {
            $rest = [];
            foreach ($gaps as $gap) {
                array_push($rest, ...$this->match($gap, $size));
            }
            $gaps = $rest;
        }
        foreach ($gaps as $gap) {
            $this->shareEnds($gap);
        }
        $this->left = $this->counts($this->left, intdiv(strlen($one), 4));
        $this->right = $this->counts($this->right, intdiv(strlen($other), 4));
    }

    /**
     * @param array<int, int> $shared
     * @param int $length
     *
     * @return array<int, int> How many shared letters stand before each letter and before the end.
     */
    private function counts(array $shared, int $length): array
    {
        $counts = [];
        $count = 0;
        for ($at = 0; $at <= $length; $at++) {
            $counts[] = $count;
            $count += $shared[$at] ?? 0;
        }

        return $counts;
    }

    /**
     * @param array<\MarkupCarve\Carve\Writer\LiveMark> $marks Marks of the left text.
     *
     * @return array<int, array<\MarkupCarve\Carve\Writer\LiveMark>> The marks by the number of shared letters before them.
     */
    public function placesOfLeft(array $marks): array
    {
        return $this->places($marks, $this->left);
    }

    /**
     * @param array<\MarkupCarve\Carve\Writer\LiveMark> $marks Marks of the right text.
     *
     * @return array<int, array<\MarkupCarve\Carve\Writer\LiveMark>> The marks by the number of shared letters before them.
     */
    public function placesOfRight(array $marks): array
    {
        return $this->places($marks, $this->right);
    }

    /**
     * @param array<\MarkupCarve\Carve\Writer\LiveMark> $marks
     * @param array<int, int> $shared
     *
     * @return array<int, array<\MarkupCarve\Carve\Writer\LiveMark>>
     */
    private function places(array $marks, array $shared): array
    {
        $places = [];
        foreach ($marks as $mark) {
            $places[$shared[$mark->at] ?? 0][] = $mark;
        }

        return $places;
    }

    private function isShared(int $at, int $place): bool
    {
        return substr_compare($this->one, substr($this->other, 4 * $place, 4), 4 * $at, 4) === 0;
    }

    private function share(int $at, int $place): void
    {
        $this->left[$at] = 1;
        $this->right[$place] = 1;
    }

    /**
     * Shares the letters that both texts of `$gap` start with, and gives what is left.
     */
    private function shareStart(LiveGap $gap): LiveGap
    {
        $from = $gap->from;
        $start = $gap->start;
        while ($from < $gap->to && $start < $gap->end && $this->isShared($from, $start)) {
            $this->share($from++, $start++);
        }

        return $gap->behind($from, $start);
    }

    /**
     * Shares single letters last: at the end of a gap, they often belong to a lost node.
     */
    private function shareEnds(LiveGap $gap): void
    {
        $rest = $this->shareStart($gap);
        $to = $rest->to;
        $end = $rest->end;
        while ($rest->from < $to && $rest->start < $end && $this->isShared($to - 1, $end - 1)) {
            $this->share(--$to, --$end);
        }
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
