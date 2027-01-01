<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use function count;

/**
 * C2-I-089 with C2-I-118: the brackets read behind the notes that stay open. Inside a note that closes each caret pair
 * is an ordinary bracket, as it is inside every later note read on its own. So the brackets behind one open note tell of
 * each later note whether it closes, and one more pass settles all of them.
 *
 * @internal
 */
final class NoteRecord
{
    /**
     * Notes may read what follows in more than one way: an atom that starts in one of them may hide a bracket of the next.
     *
     * @var int
     */
    private const MOST_READINGS = 4;

    /**
     * @var array<\MarkupCarve\Carve\Inline\BracketReading> The readings up to the end of the content.
     */
    private array $whole = [];

    /**
     * The last reading that met one of them.
     */
    private ?BracketReading $joined = null;

    /**
     * The last reading up to the end of the content in which every caret pair opened.
     */
    private ?BracketReading $opened = null;

    private ?BracketText $brackets = null;

    public function __construct(private readonly string $text = '')
    {
    }

    /**
     * Forgets what the scans so far recorded.
     */
    public function forget(): void
    {
        $this->whole = [];
        $this->joined = null;
        $this->opened = null;
    }

    private function text(): BracketText
    {
        return $this->brackets ??= new BracketText($this->text);
    }

    /**
     * The text behind an offset reads as it did, so what the earlier scans read holds there.
     */
    public function holdBehind(int $at): void
    {
        foreach ([...$this->whole, $this->joined, $this->opened] as $reading) {
            $reading?->holdBehind($at);
        }
    }

    /**
     * A scan that opened every caret pair came to the end of the content.
     */
    public function finishOpened(BracketReading $reading): void
    {
        $reading->finish();
        $this->opened = $reading;
    }

    /**
     * Whether the notes that are open at a line start stay open where every caret pair opens, with room for that many more
     * entries, that many other brackets open in the last of them, and whatever becomes of each `%%` behind.
     */
    public function staysOpened(int $at, int $room, int $above): bool
    {
        return $this->opened?->startsLine($at) === true && $this->opened->staysOpen($this->text(), $at, $room, $above);
    }

    /**
     * Whether the note at a caret stays open with room for that many more entries, whatever becomes of each `%%` behind it.
     */
    public function staysText(int $start, int $room): bool
    {
        return $this->reading($start)?->staysOpen($this->text(), $start + 2, $room - 1, 0) === true;
    }

    /**
     * Whether the last scan with every caret pair open tells what stands behind an offset.
     */
    public function openedMeets(int $at): bool
    {
        return $this->opened?->meetsAt($at) === true;
    }

    /**
     * Whether that scan had that many brackets open at an offset, and nothing but brackets counts.
     */
    public function openedStandsAt(int $at, int $depth): bool
    {
        return $this->openedTellsFrom($at) && $this->opened?->isPlain() === true && $this->opened->depthAt($at) === $depth;
    }

    /**
     * Whether the notes that this scan left open stay so where that many brackets are open now at an offset, some of them
     * above the last of these notes, with room for that many more entries.
     */
    public function openedStays(int $at, int $depth, int $above, int $room): bool
    {
        if ($this->opened === null || !$this->openedTellsFrom($at)) {
            return false;
        }

        return ($this->opened->isPlain() && $depth >= $this->opened->depthAt($at))
            || $this->opened->fallsWithin($at, $above, $room);
    }

    /**
     * Whether that scan tells the brackets behind an offset, where another entry than in it may close now: a destination
     * there may hide brackets that it read.
     */
    private function openedTellsFrom(int $at): bool
    {
        return $this->openedMeets($at) && $at > $this->text()->lastUnsure;
    }

    public function isEmpty(): bool
    {
        return $this->whole === [];
    }

    /**
     * The note of a reading stayed open to the end of the content.
     */
    public function finish(BracketReading $reading): void
    {
        $reading->finish();
        $this->whole[] = $reading;
        if (count($this->whole) > self::MOST_READINGS) {
            array_shift($this->whole);
        }
    }

    /**
     * The reading that goes on from an offset like the given one with that many open brackets behind its note.
     */
    public function meeting(BracketReading $reading, int $at, int $open): ?BracketReading
    {
        if ($reading->isInExtension()) {
            return null;
        }
        foreach ($this->whole as $whole) {
            if ($whole->goesOnFrom($at, $open)) {
                return $whole;
            }
        }

        return null;
    }

    /**
     * The note of a reading is open where the reading meets another one.
     */
    public function join(BracketReading $reading, BracketReading $rest, int $at): void
    {
        $reading->join($rest, $at);
        $this->joined = $reading;
    }

    /**
     * Whether the note at a caret closes when that many more entries may be open, itself included, or null where only
     * reading it tells. Past the room an opener is text and its closer pops one in front of it, so a fall by the whole
     * room from any later point closes the note too. A likely answer leaves out the delimiters that found no room.
     */
    public function closes(int $start, int $room, bool $likely = false): ?bool
    {
        return $this->reading($start)?->closes($start + 1, $room, $likely);
    }

    /**
     * The reading that holds the note at a caret.
     */
    public function reading(int $start): ?BracketReading
    {
        if ($this->joined?->holds($start + 1)) {
            return $this->joined;
        }
        foreach ($this->whole as $whole) {
            if ($whole->holds($start + 1)) {
                return $whole;
            }
        }

        return null;
    }
}
