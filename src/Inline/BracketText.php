<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\AttributeMemo;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use function count;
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

    /**
     * @var array<int, int> How many brackets may count or not at a place, by its number: those of a destination,
     *   a label or attributes, which a link takes with its closing bracket and a note does not (C2-I-066, C2-I-072).
     */
    public array $unsure = [];

    /**
     * Where the last of them stand, or -1.
     */
    public int $lastUnsure = -1;

    /**
     * The end of the last of them that was counted.
     */
    private int $unsureTo = -1;

    private int $lineEnd = -1;

    private int $lastOpener = -1;

    private readonly LinkTail $tails;

    private readonly AttributeMemo $attributes;

    public function __construct(private readonly string $text)
    {
        $this->tails = new LinkTail($text, strlen($text));
        $this->attributes = new AttributeMemo();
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
     * Adds the destination, label or attributes behind a closing bracket where the brackets there may count or not, and
     * returns whether it did.
     */
    private function addTail(int $at): bool
    {
        $length = $this->tailEnd($at) - $at;
        if ($length <= 1 || $this->endsReference($at)) {
            return false;
        }
        if ($at < $this->unsureTo) {
            // Nested ones are not worth counting each.
            return $this->addUnsure($at, self::ANY);
        }
        // A `%%` in a label is known to take the rest of its line or not.
        $atoms = $this->text[$at] === '[' ? '`<{' : '`%<{\\';
        $opens = substr_count($this->text, '[', $at + 1, $length - 1);
        $closes = substr_count($this->text, ']', $at + 1, $length - 1) - ($this->text[$at] === '[' ? 1 : 0);
        $hidesMore = strcspn($this->text, $atoms, $at + 1, $length - 1) < $length - 1;
        if ($opens + $closes === 0 && !$hidesMore) {
            return false;
        }
        $this->unsureTo = $at + $length;

        return $this->addUnsure($at, $hidesMore ? self::ANY : $opens + $closes);
    }

    private function addUnsure(int $at, int $brackets): bool
    {
        $this->unsure[count($this->offsets)] = $brackets;
        $this->lastUnsure = $at;
        $this->add($at, 0, false);

        return true;
    }

    /**
     * The end of what a link, a reference or a span takes behind its closing bracket, or -1.
     */
    private function tailEnd(int $at): int
    {
        $next = $this->text[$at] ?? '';
        if ($next === '(') {
            return $this->tails->read($at)[2] ?? -1;
        }
        if ($next === '[') {
            return $this->labelEnd($at);
        }
        if ($next !== '{') {
            return -1;
        }
        if ($at > $this->lineEnd) {
            $lineEnd = strpos($this->text, "\n", $at);
            $this->lineEnd = $lineEnd === false ? strlen($this->text) : $lineEnd;
        }

        return AttributeParser::readRun($this->text, $at, $this->lineEnd, new Attrs(), true, $this->attributes);
    }

    /**
     * C2-I-076, C2-I-078: the end of the label whose opening bracket stands at an offset, or -1.
     */
    private function labelEnd(int $at): int
    {
        if (strspn($this->text, '^@', $at + 1, 1) === 1) {
            return -1;
        }
        $length = strlen($this->text);
        for ($end = $at + 1; ($end += strcspn($this->text, ']\\', $end)) < $length; $end += 2) {
            if ($this->text[$end] === ']') {
                return $end + 1;
            }
        }

        return -1;
    }

    /**
     * Whether the closing bracket in front of an offset ends a `[^label]` of plain characters. That is a footnote reference
     * in each scan that opens every caret pair, and a pair of brackets in each that reads inside a note.
     */
    private function endsReference(int $at): bool
    {
        $label = $this->lastOpener + 2;

        return $this->lastOpener >= 0 && ($this->text[$label - 1] ?? '') === '^' && $label < $at - 1
            && preg_match('/\G[\w-]++\]/', $this->text, $match, offset: $label) === 1 && $label + strlen($match[0]) === $at;
    }

    private function add(int $at, int $step, bool $startsLine): void
    {
        $this->offsets[] = $at;
        $this->steps[] = $step;
        $this->starts[] = $startsLine;
    }

    private function stepOf(string $text, int $at): int
    {
        if ($text[$at] === '[') {
            $this->lastOpener = $at;
        }

        return match ($text[$at]) {
            '`' => -self::ANY,
            ']' => -1,
            '[' => $at > 0 && $text[$at - 1] === '\\' ? 0 : 1,
            default => 0,
        };
    }
}
