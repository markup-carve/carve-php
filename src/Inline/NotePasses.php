<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use Closure;

/**
 * C2-I-089: the passes over a content, or a part of it, that settle which inline footnotes close. Inside one that closes,
 * a caret pair is an ordinary bracket. The notes that close while every caret pair opens are tried first; one that
 * closed only because a caret pair in it opened, or never, is text.
 *
 * @internal
 */
final class NotePasses
{
    /**
     * The notes that a pass left open tell of the ones behind them, so few contents need more than two.
     *
     * @var int
     */
    private const MAX_PASSES = 8;

    /**
     * The notes hidden from the scan with open caret pairs that stay open while they are read as it reads.
     *
     * @var array<int, true>
     */
    private array $unclosed = [];

    /**
     * Whether a hidden note is read ahead of the scan to find where it closes.
     */
    private bool $isAhead = false;

    public TextNotes $texts;

    /**
     * How far a note reaches that closes only as the scans read ahead: what is settled up to there may open it again.
     */
    public int $hiddenTo = 0;

    /**
     * @param \MarkupCarve\Carve\Inline\ReadBudget $budget What the notes of the content may read on their own.
     * @param \MarkupCarve\Carve\Inline\NoteRecord $record What earlier reads recorded, if they did.
     * @param array<int, int> $candidates Notes that may close, by caret offset, with their close, or -1 while one has not
     *   closed yet.
     */
    public function __construct(
        private readonly ReadBudget $budget,
        private readonly NoteRecord $record = new NoteRecord(),
        private array $candidates = [],
    ) {
        $this->texts = new TextNotes();
    }

    /**
     * Reads with one scanner after the other until the notes settle. Returns the last scanner and its tokens, or null
     * where a scan ran past the end of the part.
     *
     * @param \Closure(): \MarkupCarve\Carve\Inline\Scanner $scanner
     * @param int $end The end of the part.
     *
     * @return array{\MarkupCarve\Carve\Inline\Scanner, \MarkupCarve\Carve\Inline\TokenList}|null
     */
    public function run(Closure $scanner, int $end): ?array
    {
        $open = $scanner()->withCaretsOpen();
        $open->scan();
        if ($open->end !== $end) {
            return null;
        }
        $this->candidates = $open->noteStates;
        $pass = 0;
        do {
            $last = $scanner()->withNotes($this);
            $tokens = new TokenList($last->scan());
            if ($last->end !== $end) {
                return null;
            }
        } while (++$pass < self::MAX_PASSES && $this->narrow($last));

        return [$last, $tokens];
    }

    public function mayClose(int $start): bool
    {
        return isset($this->candidates[$start]);
    }

    /**
     * A note that an atom or the depth cap hid from the scan with open caret pairs may close too where it closes as
     * that scan reads. Settled at once, it does not cost a pass. Called where no note is open, so at most one read in a
     * pass runs to the end.
     */
    public function findHidden(Scanner $scanner, int $start): void
    {
        if (
            $this->isAhead || isset($this->candidates[$start]) || isset($this->unclosed[$start])
            || $this->texts->has($start) || $this->texts->covers($start)
        ) {
            return;
        }
        $ahead = clone $this;
        $ahead->isAhead = true;
        $ahead->texts = new TextNotes($this->texts);
        $close = $scanner->closeAhead($ahead, $start);
        // The copy shares the lists below, which would be copied as a whole for each note.
        unset($ahead);
        if ($close < 0) {
            $this->unclosed[$start] = true;
        } else {
            $this->candidates[$start] = $close;
            $this->hiddenTo = max($this->hiddenTo, $close + 1);
        }
    }

    /**
     * The carets of the notes that may close.
     *
     * @return array<int>
     */
    public function starts(): array
    {
        return array_keys($this->candidates);
    }

    /**
     * Whether the record may tell of the note at a caret.
     */
    public function canSettle(int $start): bool
    {
        return isset($this->candidates[$start]) && !$this->record->isEmpty()
            && !$this->texts->has($start) && !$this->texts->covers($start);
    }

    /**
     * Whether the note at a caret closes, or null where the reads of notes on their own are used up.
     */
    public function closes(Scanner $scanner, int $start, int $room): ?bool
    {
        $known = $this->record->closes($start, $room);
        if ($known !== null) {
            return $known;
        }
        // Half of the reads are kept for the notes whose answer is open even without the delimiters that found no room.
        $likely = $this->record->closes($start, $room, true);
        if ($likely === null ? $this->budget->isSpent() : $this->budget->isHalfSpent()) {
            return $likely;
        }

        return $this->closesOnItsOwn($scanner, $start, $room, false) ?? $this->closesOnItsOwn($scanner, $start, $room, true);
    }

    private function closesOnItsOwn(Scanner $scanner, int $start, int $room, bool $whole): ?bool
    {
        if ($this->budget->isSpent()) {
            return null;
        }
        [$reading, $end, $rest] = $scanner->readAhead($this->record, $start, $whole);
        $this->budget->spend($end - $start);
        if ($reading === null) {
            return true;
        }
        if ($rest === null) {
            $this->record->finish($reading);

            return false;
        }
        $this->record->join($reading, $rest, $end);

        return $this->record->closes($start, $room);
    }

    public function toText(int $start): void
    {
        $this->texts->add($start, $this->candidates[$start]);
    }

    /**
     * Keeps the notes that closed in the last pass, and returns whether the content needs another one.
     */
    public function narrow(Scanner $last): bool
    {
        $changed = false;
        foreach ($last->noteStates as $start => $close) {
            $before = $this->candidates[$start] ?? null;
            if ($close >= 0) {
                $changed = $changed || $before === null;
                if ($before === null || $before < 0) {
                    $this->candidates[$start] = $close;
                }
            } elseif ($before !== null) {
                $this->toText($start);
                unset($this->candidates[$start]);
                $changed = true;
            }
        }
        if ($last->reading !== null) {
            $this->record->finish($last->reading);
        }
        $this->texts->endPass();

        return $changed;
    }
}
