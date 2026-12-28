<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use function count;

/**
 * The brackets that were read from the `[` of a note on, those that found no room (C2-I-118) included.
 *
 * @internal
 */
final class BracketReading
{
    /**
     * @var int
     */
    private const OPENS = 1;

    /**
     * @var int
     */
    private const CLOSES = -1;

    /**
     * The most delimiters that were open at once, which take room from the brackets.
     */
    private int $delimiters = 0;

    /**
     * The delimiters that found no room. A later note may have it.
     */
    private int $refused = 0;

    /**
     * Whether an extension found no room, so that its closer took a link tail. A later note may have the room, and then
     * the closer takes none.
     */
    private bool $refusedExtension = false;

    /**
     * @var array<int> The places of the open extension brackets on the bracket stack.
     */
    private array $extensions = [];

    /**
     * @var array<int, int> The number of each bracket, by its offset.
     */
    private array $numbers = [];

    /**
     * @var array<int> Per bracket OPENS or CLOSES.
     */
    private array $steps = [];

    /**
     * @var array<int> Per bracket, how many others stood above the last open extension bracket when it was read.
     */
    private array $above = [];

    /**
     * Over the brackets from each one on: how far the depth falls below where it starts there, and behind the bracket
     * how far it falls from its highest point.
     *
     * @var array<int>
     */
    private array $below = [];

    /**
     * @var array<int>
     */
    private array $fall = [];

    /**
     * @var array<int> The offset of each bracket.
     */
    private array $offsets = [];

    /**
     * Where lines start outside every atom: the number of the next bracket, by the offset behind the indent, and that
     * offset by the one in front of it.
     *
     * @var array<int, int>
     */
    private array $lines = [];

    /**
     * @var array<int, int>
     */
    private array $lineStarts = [];

    /**
     * @var array<int, bool> The `%%` that were read as text and may yet be comments, by offset.
     */
    private array $percents = [];

    /**
     * The reading holds from this offset on. What stands in front may read in another way now.
     */
    private int $from = 0;

    /**
     * Where the reading ends, and the one that it goes on like from there.
     */
    private int $to = PHP_INT_MAX;

    private ?self $rest = null;

    private ?WorstFall $worst = null;

    /**
     * The number of the first bracket that counts for the depth: not that of the note itself.
     */
    private int $first = 0;

    /**
     * How many brackets `depthAt()` counted, and the depth behind them.
     */
    private int $counted = 0;

    private int $depth;

    /**
     * @param int $start Where the reading starts.
     * @param int|null $noteBracket The `[` of the note there, or null for a reading of all brackets.
     * @param int $firstDepth How many brackets are open at the start.
     * @param int $room How many more entries may be open there.
     */
    public function __construct(
        private readonly int $start,
        ?int $noteBracket = null,
        private readonly int $firstDepth = 0,
        public readonly int $room = 0,
    ) {
        $this->depth = $firstDepth;
        if ($noteBracket !== null) {
            $this->write($noteBracket, self::OPENS, 0);
            $this->first = 1;
            $this->counted = 1;
        }
    }

    /**
     * A line starts in front of an indent and behind it.
     */
    public function startLine(int $at, int $behind): void
    {
        $this->lineStarts[$at] = $behind;
        $this->lines[$behind] = count($this->steps);
    }

    /**
     * The `%%` at an offset was read as text.
     */
    public function keepPercent(int $at): void
    {
        $this->percents[$at] = true;
    }

    /**
     * The reading holds only behind an offset from now on.
     */
    public function holdBehind(int $at): void
    {
        $this->from = max($this->from, $at + 1);
    }

    public function startsLine(int $at): bool
    {
        return $at >= $this->from && isset($this->lines[$at]);
    }

    /**
     * Whether the text reads on alike from an offset: a bracket stands there or a line starts there.
     */
    public function meetsAt(int $at): bool
    {
        return $this->holds($at) || $this->startsLine($at);
    }

    /**
     * Whether each bracket that is open at a line start or behind the opener of a note, but that many last ones, stays open
     * with room for that many more entries, whatever becomes of each `%%` behind.
     */
    public function staysOpen(BracketText $text, int $at, int $room, int $above): bool
    {
        return !$this->refusedExtension
            && $this->worstFall($text)->isWithin($at, $above, $room - $this->delimiters - $this->refused - 1);
    }

    private function worstFall(BracketText $text): WorstFall
    {
        if ($this->worst === null) {
            $this->worst = new WorstFall($text, $this->to, $this->rest?->worstFall($text));
            $this->worst->read($this->start, array_combine($this->offsets, $this->steps), $this->percents, $this->lineStarts);
        }

        return $this->worst;
    }

    /**
     * How many brackets were open at an offset, where an opener without room is text (C2-I-118).
     */
    public function depthAt(int $at): int
    {
        $number = $this->numberAt($at);
        if ($number < $this->counted) {
            $this->counted = $this->first;
            $this->depth = $this->firstDepth;
        }
        for (; $this->counted < $number; $this->counted++) {
            $this->depth = $this->depthBehind($this->depth, $this->steps[$this->counted]);
        }
        if ($this->rest === null || $at <= $this->to) {
            return $this->depth;
        }
        $depth = $this->depth;
        for ($next = $this->rest->numberAt($this->to), $last = $this->rest->numberAt($at); $next < $last; $next++) {
            $depth = $this->depthBehind($depth, $this->rest->steps[$next]);
        }

        return $depth;
    }

    private function depthBehind(int $depth, int $step): int
    {
        return max(0, min($this->firstDepth + $this->room, $depth + $step));
    }

    /**
     * The number of the first bracket that does not stand in front of an offset.
     */
    private function numberAt(int $at): int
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

    /**
     * Whether nothing but brackets took room, and each extension found some.
     */
    public function isPlain(): bool
    {
        return $this->delimiters + $this->refused === 0 && !$this->refusedExtension;
    }

    /**
     * Whether that many last brackets and one more are enough for all that close behind an offset, with room for that many
     * more entries.
     */
    public function fallsWithin(int $at, int $above, int $room): bool
    {
        $number = $this->numbers[$at] ?? $this->lines[$at];

        return !$this->refusedExtension && $this->below[$number] <= $above
            && $this->fall[$number] + $this->delimiters + $this->refused < $room;
    }

    /**
     * The reading that tells what stands at an offset, this one or the one that it goes on like, or null.
     */
    public function tellerAt(int $at): ?self
    {
        if ($at < $this->to) {
            return $this->holds($at) ? $this : null;
        }

        return $this->rest !== null && $this->rest->from <= $this->to && $this->rest->holds($at) ? $this->rest : null;
    }

    private function write(int $at, int $step, int $open): void
    {
        $extension = end($this->extensions);
        $this->numbers[$at] = count($this->steps);
        $this->steps[] = $step;
        $this->offsets[] = $at;
        $this->above[] = $extension === false ? PHP_INT_MAX : $open - $extension - 1;
    }

    /**
     * An opener was read above that many open brackets, with room for it or not.
     */
    public function open(int $at, int $open): void
    {
        $this->write($at, self::OPENS, $open);
    }

    /**
     * The bracket that opened last was one of an extension, at that place on the bracket stack.
     */
    public function openExtension(int $place): void
    {
        $this->extensions[] = $place;
    }

    /**
     * The bracket at that place on the stack closed.
     */
    public function close(int $at, int $place): void
    {
        $this->write($at, self::CLOSES, $place + 1);
        if (end($this->extensions) === $place) {
            array_pop($this->extensions);
        }
    }

    /**
     * A delimiter opened, and that many are open.
     */
    public function delimiter(int $open): void
    {
        $this->delimiters = max($this->delimiters, $open);
    }

    public function refuseDelimiter(): void
    {
        $this->refused++;
    }

    public function refuseExtension(): void
    {
        $this->refusedExtension = true;
    }

    public function isInExtension(): bool
    {
        return $this->extensions !== [];
    }

    /**
     * The reading ends with the content.
     */
    public function finish(): void
    {
        $this->measure(0, 0);
    }

    /**
     * The reading goes on like another one from its bracket at an offset on.
     */
    public function join(self $rest, int $at): void
    {
        $this->delimiters = max($this->delimiters, $rest->delimiters);
        $this->refused += $rest->refused;
        $this->refusedExtension = $this->refusedExtension || $rest->refusedExtension;
        $this->rest = $rest;
        $this->to = $at;
        $number = $rest->numbers[$at];
        $this->measure($rest->below[$number], $rest->fall[$number]);
    }

    private function measure(int $below, int $fall): void
    {
        $count = count($this->steps);
        $this->below = array_fill(0, $count + 1, $below);
        $this->fall = array_fill(0, $count + 1, $fall);
        for ($number = $count - 1; $number >= 0; $number--) {
            $fall = max($fall, $below);
            $below = max(0, $below - $this->steps[$number]);
            $this->fall[$number] = $fall;
            $this->below[$number] = $below;
        }
    }

    public function holds(int $at): bool
    {
        return $at >= $this->from && isset($this->numbers[$at]);
    }

    /**
     * Whether another reading with that many brackets open behind its note, none of an extension, goes on like this one
     * from the bracket at an offset until its note closes. The closer of an extension takes no link tail, so none may
     * close here either.
     */
    public function goesOnFrom(int $at, int $open): bool
    {
        return $this->holds($at) && $this->above[$this->numbers[$at]] >= $open;
    }

    /**
     * Whether the note with its `[` at an offset closes; see `NoteRecord::closes()`.
     */
    public function closes(int $noteBracket, int $room, bool $likely): ?bool
    {
        if ($this->refusedExtension && !$likely) {
            return null;
        }
        $number = $this->numbers[$noteBracket];
        if ($this->below[$number + 1] > 0 || $this->fall[$number] >= $room) {
            return true;
        }

        return $this->fall[$number] + $this->delimiters + ($likely ? 0 : $this->refused) < $room ? false : null;
    }
}
