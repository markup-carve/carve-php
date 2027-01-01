<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\AttributeMemo;
use MarkupCarve\Carve\AttributeParser;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Generated\Tables;
use function chr;
use function count;
use function ord;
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
     * The first step that does not fit in a byte.
     *
     * @var int
     */
    private const LONG = 127;

    /**
     * @var string
     */
    private const PLACES = "[]`%<{\n";

    /**
     * The offset of each place, in source order: a line start, a backtick or the first of some brackets.
     *
     * @var array<int>
     */
    private array $offsets = [];

    /**
     * How many brackets open at each place, one byte each, as a code span of many brackets has as many places. A zero byte
     * is a backtick.
     */
    private string $steps = '';

    /**
     * @var array<int, int> The steps that do not fit in a byte, by the number of the place.
     */
    private array $longSteps = [];

    /**
     * @var array<int, true> The numbers of the places where a line starts.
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
     * @var array<int, int> How many brackets an atom that starts at a place may hide, by its number.
     */
    public array $hidden = [];

    private int $hiddenTo = -1;

    /**
     * The next opening bracket behind the last atom.
     */
    private int $opener = -1;

    /**
     * The end of the last of them that was counted.
     */
    private int $unsureTo = -1;

    private int $lineEnd = -1;

    private int $lastOpener = -1;

    /**
     * The opener whose label was read last as a footnote reference, and the end of that, or -1: many closers may follow it.
     */
    private int $labelOpener = -1;

    private int $referenceEnd = -1;

    /**
     * Where the last label that was read starts, and its end, or one behind the text: many openers may share one.
     */
    private int $labelFrom = 0;

    private int $labelTo = -1;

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
                $this->add($at, $at < $length ? $this->stepOf($at) : 0, true);
                // The character behind the line end is read with it.
                $at += strspn($text, '[]`', $at, 1);
                $joins = false;
                if ($text[$at - 1] === '[' && ($text[$at] ?? '') === '^') {
                    $this->addReference($at);
                }
                if ($text[$at - 1] === ']') {
                    $this->addTail($at);
                }
            } elseif ($char === '%') {
                $joins = false;
                $at++;
            } elseif ($char === '<' || $char === '{') {
                $joins = !$this->addAtom($at) && $joins;
                $at++;
            } else {
                $joins = $this->addStep($at, $this->stepOf($at), $joins);
                $at++;
                if ($char === ']' && $this->addTail($at)) {
                    $joins = false;
                } elseif ($char === '[' && ($text[$at] ?? '') === '^') {
                    $this->addReference($at);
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
        $last = count($this->offsets) - 1;
        if ($step === 0) {
            return $joins;
        }
        if ($joins && ($this->step($last) < 0) === ($step < 0)) {
            $this->setStep($last, $this->step($last) + $step);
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
        if ($at < $this->unsureTo && ($this->text[$at] ?? '') === '{') {
            // Attributes in such a tail may share its end, so they count without a read.
            return $this->mayStartAttributes($at) && !$this->endsReference($at) && $this->addUnsure($at, self::ANY);
        }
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

    private function mayStartAttributes(int $at): bool
    {
        $at++;
        $at += strspn($this->text, ' ', $at);

        return strspn($this->text, '#.:}' . Tables::ATTR_KEY_FIRST, $at, 1) === 1;
    }

    private function addUnsure(int $at, int $brackets): bool
    {
        $this->unsure[count($this->offsets)] = $brackets;
        $this->lastUnsure = $at;
        $this->add($at, 0, false);

        return true;
    }

    /**
     * C2-I-087: the brackets in the label of a footnote reference, whose caret stands at an offset, are text. Without a label
     * its own opening bracket is.
     */
    private function addReference(int $at): void
    {
        $this->addHidden($at, $this->labelEnd($at + 1), 1);
    }

    /**
     * Adds an autolink, or attributes, where brackets follow on the line, and returns whether it did.
     */
    private function addAtom(int $at): bool
    {
        $this->findLineEnd($at);
        if ($at > $this->opener) {
            $this->opener = $at + strcspn($this->text, '[', $at);
        }
        if ($this->opener >= $this->lineEnd) {
            return false;
        }
        $this->add($at, 0, false);
        $this->addHidden($at, $this->lineEnd, 0);

        return true;
    }

    /**
     * The atom at the last place may hide the openers up to an offset, or at least that many.
     */
    private function addHidden(int $at, int $end, int $least): void
    {
        // Nested ones are not worth counting each.
        $opens = $at < $this->hiddenTo ? self::ANY : substr_count($this->text, '[', $at, max(0, $end - $at));
        $this->hiddenTo = max($this->hiddenTo, $end);
        $number = count($this->offsets) - 1;
        $this->hidden[$number] = ($this->hidden[$number] ?? 0) + max($least, $opens);
    }

    private function findLineEnd(int $at): void
    {
        if ($at > $this->lineEnd) {
            $lineEnd = strpos($this->text, "\n", $at);
            $this->lineEnd = $lineEnd === false ? strlen($this->text) : $lineEnd;
        }
    }

    /**
     * The end of what a link, a reference or a span takes behind its closing bracket, or -1.
     */
    private function tailEnd(int $at): int
    {
        $next = $this->text[$at] ?? '';
        if ($next === '(') {
            return $this->tails->end($at);
        }
        if ($next === '[') {
            return strspn($this->text, '^@', $at + 1, 1) === 1 ? -1 : $this->labelEnd($at + 1);
        }
        if ($next !== '{') {
            return -1;
        }
        $this->findLineEnd($at);

        return AttributeParser::readRun($this->text, $at, $this->lineEnd, new Attrs(), true, $this->attributes);
    }

    /**
     * C2-I-076: the end of the label that starts at an offset, its closing bracket included, or -1.
     */
    private function labelEnd(int $at): int
    {
        if ($at >= $this->labelFrom && $at < $this->labelTo) {
            return $this->labelTo > strlen($this->text) ? -1 : $this->labelTo;
        }
        $length = strlen($this->text);
        $end = $at + strcspn($this->text, ']\\', $at);
        while ($end < $length && $this->text[$end] !== ']') {
            $end += 2;
            $end += $end < $length ? strcspn($this->text, ']\\', $end) : 0;
        }
        $this->labelFrom = $at;
        $this->labelTo = $end < $length ? $end + 1 : $length + 1;

        return $end < $length ? $end + 1 : -1;
    }

    /**
     * Whether the closing bracket in front of an offset ends a `[^label]` of plain characters. That is a footnote reference
     * in each scan that opens every caret pair, and a pair of brackets in each that reads inside a note.
     */
    private function endsReference(int $at): bool
    {
        if ($this->lastOpener !== $this->labelOpener) {
            $label = $this->lastOpener + 2;
            $this->labelOpener = $this->lastOpener;
            $this->referenceEnd = ($this->text[$label - 1] ?? '') === '^'
                && preg_match('/\G[\w-]++\]/', $this->text, $match, offset: $label) === 1 ? $label + strlen($match[0]) : -1;
        }

        return $this->referenceEnd === $at;
    }

    private function add(int $at, int $step, bool $startsLine): void
    {
        if ($startsLine) {
            $this->starts[count($this->offsets)] = true;
        }
        $this->offsets[] = $at;
        $this->steps .= ' ';
        $this->setStep(count($this->offsets) - 1, $step);
    }

    private function setStep(int $number, int $step): void
    {
        if ($step === -self::ANY) {
            $this->steps[$number] = "\0";
        } elseif ($step > -self::LONG && $step < self::LONG) {
            $this->steps[$number] = chr($step + self::LONG);
        } else {
            $this->longSteps[$number] = $step;
        }
    }

    public function offset(int $number): int
    {
        return $this->offsets[$number];
    }

    /**
     * How many brackets open at a place, or close where that is negative.
     */
    public function step(int $number): int
    {
        $byte = ord($this->steps[$number]);

        return $this->longSteps[$number] ?? ($byte === 0 ? -self::ANY : $byte - self::LONG);
    }

    /**
     * The number of the first place from an offset on.
     */
    public function firstFrom(int $at): int
    {
        $low = 0;
        $high = count($this->offsets);
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if ($this->offsets[$middle] < $at) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }

    private function stepOf(int $at): int
    {
        if ($this->text[$at] === '[') {
            $this->lastOpener = $at;
        }

        return match ($this->text[$at]) {
            '`' => -self::ANY,
            ']' => -1,
            '[' => $at > 0 && $this->text[$at - 1] === '\\' ? 0 : 1,
            default => 0,
        };
    }
}
