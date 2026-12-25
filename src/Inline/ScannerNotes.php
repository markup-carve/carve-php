<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\Generated\Tables;
use function count;

/**
 * Internal scanner stage: inline footnotes (C2-I-089).
 *
 * @internal
 */
trait ScannerNotes
{
    /**
     * `^`, which with `[` behind it may open a note.
     *
     * @param int $i
     *
     * @return int
     */
    private function caret(int $i): int
    {
        if ($i + 1 >= $this->n || $this->t[$i + 1] !== '[') {
            return -1;
        }
        if ($this->notes !== null && $this->reading === null) {
            $this->settleNote($this->notes, $i);
        }
        if ($this->caretPairOrdinary($i)) {
            return -1;
        }
        if ($this->notes?->texts->has($i)) {
            if ($this->notes->texts->neverClosed($i)) {
                // C2-I-118: an unclosed note read as text still bounds what was read inside it while it was pushed.
                $this->depthTextNotes++;
                $this->textNoteFloors[] = [count($this->frames), count($this->capDelims)];
            }

            return $i + 2;
        }

        return $this->pushFrameOrText(self::F_FOOTNOTE, $i, $i + 2, '');
    }

    /**
     * Makes the note at a caret text when it does not close, where the record of a note in front of it can tell.
     */
    private function settleNote(NotePasses $notes, int $i): void
    {
        $room = Tables::INLINE_DEPTH - $this->openEntries();
        if ($room <= 0) {
            return;
        }
        if ($this->notesOpen === 0) {
            $notes->findHidden($this, $i);
        }
        if ($notes->canSettle($i) && $notes->closes($this, $i, $room) === false) {
            $notes->toText($i);
        }
    }

    private function openEntries(): int
    {
        return $this->depth + count($this->frames) + count($this->capDelims) + $this->depthTextNotes;
    }

    private function openNote(int $start): void
    {
        $this->notesOpen++;
        $this->noteStates[$start] = -1;
        if ($this->notes?->mayClose($start) || ($this->readsNotesFirst() && $this->notesOpen === 1)) {
            $this->reading = new BracketReading($start + 1);
        }
    }

    private function closeNote(int $start, int $close): void
    {
        $this->notesOpen--;
        $this->noteStates[$start] = $close;
        $this->altImages?->closeNote();
        if ($this->notesOpen === 0 && $this->notes === null && !$this->caretsOpen) {
            $this->altImages?->leaveNotes();
        }
        if ($this->notes?->mayClose($start) || ($this->readsNotesFirst() && $this->notesOpen === 0)) {
            $this->reading = null;
        }
    }

    /**
     * Whether this is the first scan of a part: inside its notes each caret pair is an ordinary bracket.
     */
    private function readsNotesFirst(): bool
    {
        return $this->noteRecord !== null && $this->notes === null && !$this->caretsOpen;
    }

    /**
     * Reads the note at a caret ahead of the scan, which has room for it: up to its close, to the end of the content, or
     * unless it has to be read whole, to where the record reads the same. Returns the reading of a note that is still
     * open there, or null, with the offset and the reading of the record that it met.
     *
     * @return array{\MarkupCarve\Carve\Inline\BracketReading|null, int, \MarkupCarve\Carve\Inline\BracketReading|null}
     */
    public function readAhead(NoteRecord $record, int $start, bool $whole): array
    {
        $ahead = clone $this;
        $ahead->forgetOutput($start);
        $i = $ahead->pushFrameOrText(self::F_FOOTNOTE, $start, $start + 2, '');
        $open = count($ahead->frames);
        while ($ahead->reading !== null) {
            $i += strcspn($this->t, self::SPECIALS, $i);
            $rest = $whole || $i >= $this->n ? null : $record->meeting($ahead->reading, $i, count($ahead->frames) - $open);
            if ($i >= $this->n || $rest !== null) {
                $this->learnFrom($ahead);

                return [$ahead->reading, min($i, $this->n), $rest];
            }
            $i = $ahead->step($i);
        }
        $this->learnFrom($ahead);

        return [null, $i, null];
    }

    /**
     * Reads the note at a caret ahead of the scan by other notes. Returns its close, or -1.
     */
    public function closeAhead(NotePasses $notes, int $start): int
    {
        $ahead = clone $this;
        $ahead->notes = $notes;
        $ahead->forgetOutput($start);
        $i = $ahead->pushFrameOrText(self::F_FOOTNOTE, $start, $start + 2, '');
        while ($ahead->noteStates[$start] < 0) {
            $i += strcspn($this->t, self::SPECIALS, $i);
            if ($i >= $this->n) {
                break;
            }
            $i = $ahead->step($i);
        }
        $this->learnFrom($ahead);

        return $ahead->noteStates[$start];
    }

    /**
     * What a copy that read ahead was not sure of, this scan is not sure of either.
     */
    private function learnFrom(self $ahead): void
    {
        if ($this->altImages !== null && $ahead->altImages !== null) {
            $this->altImages->unsureTo = max($this->altImages->unsureTo, $ahead->altImages->unsureTo);
        }
    }

    /**
     * Lets go of what the scan emitted, which a copy that reads ahead does not need and would have to copy to add to.
     */
    private function forgetOutput(int $start): void
    {
        $this->altImages = $this->altImages?->ahead();
        $this->closer = null;
        $this->attributeMemo = null;
        $this->tok = [];
        $this->textStart = $start;
        $this->commentStart = [];
        $this->breakStart = [];
        $this->formed = [];
        $this->noteStates = [];
        $this->pairCloses = [];
    }

    /**
     * A text note inside the closing bracket ends with it.
     */
    private function dropTextNoteFloors(): void
    {
        $frames = count($this->frames);
        $floor = end($this->textNoteFloors);
        while ($floor !== false && $floor[0] > $frames) {
            array_pop($this->textNoteFloors);
            $floor = end($this->textNoteFloors);
        }
    }

    /**
     * Whether a caret pair at an offset opens nothing: in a note, or in the span of one that is text. The first scan reads
     * all in a note so, and the next one none.
     */
    private function caretsOrdinary(int $i): bool
    {
        if ($this->notes !== null) {
            return $this->reading !== null || $this->notes->texts->covers($i);
        }

        return !$this->caretsOpen && $this->notesOpen > 0;
    }

    /**
     * caretsOrdinary() for a caret pair the scan reads, noting one read inside a note.
     */
    private function caretPairOrdinary(int $i): bool
    {
        if ($this->notesOpen > 0 && $this->notes === null) {
            $this->altImages?->caretInNote($i);
        }
        if (!$this->caretsOrdinary($i)) {
            return false;
        }
        $this->caretInNote = $this->caretInNote || $this->notesOpen > 0;

        return true;
    }
}
