<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use function strlen;

/**
 * The places of a text where brackets would count if no atom hid them, and its line starts, in source order.
 *
 * @internal
 */
final class BracketText
{
    /**
     * More brackets than may be open: a code span may hide any number of them.
     *
     * @var int
     */
    private const ANY = 1 << 29;

    /**
     * @var string
     */
    private const PLACES = "[]`%\n";

    /**
     * @var array<int> The offset of each place, in source order: a line start, a backtick or the first of some brackets.
     */
    public array $offsets = [];

    /**
     * @var array<int> How many brackets open at each place, or close where that is negative.
     */
    public array $steps = [];

    /**
     * @var array<bool> Whether a line starts there.
     */
    public array $starts = [];

    public function __construct(string $text)
    {
        $length = strlen($text);
        $joins = false;
        for ($at = strcspn($text, self::PLACES); $at < $length; $at += strcspn($text, self::PLACES, $at)) {
            $char = $text[$at];
            if ($char === "\n") {
                $at++;
                $this->add($at, $at < $length ? $this->stepOf($text, $at) : 0, true);
                // The character behind the line end is read with it.
                $at += strspn($text, '[]`', $at, 1);
                $joins = false;
            } elseif ($char === '%') {
                $joins = false;
                $at++;
            } else {
                $joins = $this->addStep($at, $this->stepOf($text, $at), $joins);
                $at++;
            }
        }
    }

    /**
     * Brackets of one kind count as one where nothing between them may hide the rest of the line. Returns whether the next
     * one may join them.
     */
    private function addStep(int $at, int $step, bool $joins): bool
    {
        $last = count($this->steps) - 1;
        if ($step === 0) {
            return $joins;
        }
        if ($joins && ($this->steps[$last] < 0) === ($step < 0)) {
            $this->steps[$last] += $step;
        } else {
            $this->add($at, $step, false);
        }

        return $step !== -self::ANY;
    }

    private function add(int $at, int $step, bool $startsLine): void
    {
        $this->offsets[] = $at;
        $this->steps[] = $step;
        $this->starts[] = $startsLine;
    }

    private function stepOf(string $text, int $at): int
    {
        return match ($text[$at]) {
            '`' => -self::ANY,
            ']' => -1,
            '[' => $at > 0 && $text[$at - 1] === '\\' ? 0 : 1,
            default => 0,
        };
    }
}
