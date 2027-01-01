<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use function count;

/**
 * How far the depth of brackets falls behind an offset at most, whatever becomes of each `%%` there (C2-I-074): a comment
 * takes the rest of its line, and an atom that starts in it then reads as text up to the next line that starts outside
 * every atom.
 *
 * @internal
 */
final class WorstFall
{
    /**
     * How many numbers are kept per place: how far the depth falls below where it starts, and from its highest point, as
     * read, with every atom behind read as text, and so from the last line start on.
     *
     * @var int
     */
    private const WIDTH = 6;

    /**
     * @var array<int> The places of the reading, from the last one to the first.
     */
    private array $places = [PHP_INT_MAX];

    /**
     * @var array<int>
     */
    private array $states;

    private int $below;

    private int $fall;

    private int $textBelow;

    private int $textFall;

    private int $lineBelow;

    private int $lineFall;

    /**
     * @param \MarkupCarve\Carve\Inline\BracketText $text
     * @param int $end Where the reading ends.
     * @param self|null $rest What holds behind it.
     */
    public function __construct(private readonly BracketText $text, private readonly int $end, ?self $rest = null)
    {
        $this->states = $rest === null ? array_fill(0, self::WIDTH, 0)
            : array_slice($rest->states, $rest->numberAt($end) * self::WIDTH, self::WIDTH);
        [$this->below, $this->fall, $this->textBelow, $this->textFall, $this->lineBelow, $this->lineFall] = $this->states;
    }

    /**
     * Goes back over a reading.
     *
     * @param int $from Where the reading starts.
     * @param array<int, int> $steps Per offset, the bracket that was read there, in source order.
     * @param array<int, bool> $percents The `%%` that were read as text, by offset.
     * @param array<int, int> $lines The line starts outside every atom, by offset.
     */
    public function read(int $from, array $steps, array $percents, array $lines): void
    {
        $next = $this->firstFrom($this->text->offsets, $this->end) - 1;
        $places = array_keys($steps + $percents);
        sort($places);
        for ($number = count($places) - 1; $number >= 0; $number--) {
            $at = $places[$number];
            for (; $next >= 0 && $this->text->offsets[$next] > $at; $next--) {
                $this->back($this->text->offsets[$next], 0, $next, false, $lines);
            }
            $isText = $next >= 0 && $this->text->offsets[$next] === $at;
            $this->back($at, $steps[$at] ?? 0, $isText ? $next-- : null, isset($percents[$at]), $lines);
            $this->keepState($at);
        }
        for (; $next >= 0 && $this->text->offsets[$next] >= $from; $next--) {
            $this->back($this->text->offsets[$next], 0, $next, false, $lines);
        }
    }

    /**
     * Whether no more than that many brackets close behind an offset, and that many entries or fewer open there.
     */
    public function isWithin(int $at, int $below, int $fall): bool
    {
        $number = $this->numberAt($at);
        $deepest = $this->states[$number * self::WIDTH];
        // In front of a bracket, the depth there counts too.
        $most = $this->places[$number] === $at ? $below : min($below, $fall);

        return $deepest <= $most && $this->states[$number * self::WIDTH + 1] <= $fall;
    }

    /**
     * @param int $at
     * @param int $step The bracket that was read there.
     * @param int|null $text The number of the place in the text.
     * @param bool $isPercent
     * @param array<int, int> $lines
     */
    private function back(int $at, int $step, ?int $text, bool $isPercent, array $lines): void
    {
        $this->fall = max($this->fall, $this->below);
        $this->below = max(0, $this->below - $step);
        $this->textFall = max($this->textFall, $this->textBelow);
        $this->textBelow = max(0, $this->textBelow - ($text === null ? 0 : $this->text->steps[$text]));
        if ($text !== null && isset($this->text->hidden[$text])) {
            $this->textBelow += $this->text->hidden[$text];
            $this->textFall = max($this->textFall, $this->textBelow);
        }
        if ($isPercent) {
            $this->hideLine();
        }
        if ($text !== null && isset($this->text->unsure[$text])) {
            $this->addUnsure($this->text->unsure[$text]);
        }
        if ($text !== null && $this->text->starts[$text]) {
            if (isset($lines[$at])) {
                $this->textBelow = $this->below;
                $this->textFall = $this->fall;
            }
            $this->lineBelow = $this->textBelow;
            $this->lineFall = $this->textFall;
        }
    }

    /**
     * That many brackets behind count in one reading and not in another.
     */
    private function addUnsure(int $brackets): void
    {
        $this->below += $brackets;
        $this->fall = max($this->fall, $this->below);
        $this->textBelow += $brackets;
        $this->textFall = max($this->textFall, $this->textBelow);
    }

    private function keepState(int $at): void
    {
        $this->places[] = $at;
        array_push(
            $this->states,
            $this->below,
            $this->fall,
            $this->textBelow,
            $this->textFall,
            $this->lineBelow,
            $this->lineFall,
        );
    }

    /**
     * A comment may take the rest of the line.
     */
    private function hideLine(): void
    {
        $this->below = max($this->below, $this->lineBelow);
        $this->fall = max($this->fall, $this->lineFall);
        $this->textBelow = max($this->textBelow, $this->lineBelow);
        $this->textFall = max($this->textFall, $this->lineFall);
    }

    /**
     * The number of the first place from an offset on.
     */
    private function numberAt(int $at): int
    {
        $low = 0;
        $high = count($this->places);
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if ($this->places[$middle] >= $at) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low - 1;
    }

    /**
     * The number of the first of the ascending offsets that is not in front of another one.
     *
     * @param array<int> $offsets
     * @param int $at
     */
    private function firstFrom(array $offsets, int $at): int
    {
        $low = 0;
        $high = count($offsets);
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if ($offsets[$middle] < $at) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }
}
