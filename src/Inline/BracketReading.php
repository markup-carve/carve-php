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
     * @var array<int, int> The number of the next bracket at each line start.
     */
    private array $lines = [];

    /**
     * The reading holds from this offset on. What stands in front may read in another way now.
     */
    private int $from = 0;

    /**
     * @param int|null $noteBracket The `[` of the note, or null for a reading of all brackets.
     */
    public function __construct(?int $noteBracket = null)
    {
        if ($noteBracket !== null) {
            $this->write($noteBracket, self::OPENS, 0);
        }
    }

    public function startLine(int $at): void
    {
        $this->lines[$at] = count($this->steps);
    }

    public function holdBehind(int $at): void
    {
        $this->from = max($this->from, $at + 1);
    }

    /**
     * Whether each bracket that is open at a line start stays open behind it, with room for that many more entries.
     */
    public function staysOpen(int $at, int $room): bool
    {
        $number = $this->lines[$at] ?? null;

        return $number !== null && $at >= $this->from && !$this->refusedExtension && $this->below[$number] === 0
            && $this->fall[$number] + $this->delimiters + $this->refused < $room;
    }

    private function write(int $at, int $step, int $open): void
    {
        $extension = end($this->extensions);
        $this->numbers[$at] = count($this->steps);
        $this->steps[] = $step;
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
