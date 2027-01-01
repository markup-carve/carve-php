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
     * What may hide the brackets behind it.
     *
     * @var string
     */
    private const ATOMS = '`%<{\\';

    /**
     * @var string
     */
    private const UNSURE = '[]' . self::ATOMS;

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

    /**
     * @var array<int, int> How many brackets may count or not at a place, by its number: those of a destination, which are
     *   text behind the closer of a link and count behind that of a note (C2-I-066).
     */
    public array $unsure = [];

    /**
     * Where the last of these destinations starts, or -1.
     */
    public int $lastUnsure = -1;

    private readonly LinkTail $tails;

    public function __construct(private readonly string $text)
    {
        $this->tails = new LinkTail($text, strlen($text));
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
                if ($text[$at - 1] === ']') {
                    $this->addTail($at);
                }
            } elseif ($char === '%') {
                $joins = false;
                $at++;
            } else {
                $joins = $this->addStep($at, $this->stepOf($text, $at), $joins);
                $at++;
                if ($char === ']' && $this->addTail($at)) {
                    $joins = false;
                }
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

    /**
     * Adds the destination behind a closing bracket where it is not text in every reading, and returns whether it did.
     */
    private function addTail(int $at): bool
    {
        if (($this->text[$at] ?? '') !== '(') {
            return false;
        }
        $tail = $this->tails->read($at);
        if ($tail === null) {
            return false;
        }
        $length = $tail[2] - $at;
        if (strcspn($this->text, self::UNSURE, $at, $length) === $length) {
            return false;
        }
        $isAtom = strcspn($this->text, self::ATOMS, $at, $length) < $length;
        $this->unsure[count($this->offsets)] = $isAtom ? self::ANY
            : substr_count($this->text, '[', $at, $length) + substr_count($this->text, ']', $at, $length);
        $this->lastUnsure = $at;
        $this->add($at, 0, false);

        return true;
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
