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
     * @var array<int>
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
        for ($at = strcspn($text, "[]`\n"); $at < $length; $at += strcspn($text, "[]`\n", $at)) {
            $char = $text[$at];
            if ($char !== "\n") {
                $this->add($at, $this->stepOf($text, $at), false);
                $at++;

                continue;
            }
            $at++;
            $this->add($at, $at < $length ? $this->stepOf($text, $at) : 0, true);
            // The character behind the line end is read with it.
            $at += strspn($text, '[]`', $at, 1);
        }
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
