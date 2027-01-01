<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\Generated\Tables;
use function count;
use function strlen;

/**
 * Internal scanner stage: the scans of a content that is read in parts which may end in notes (`NoteParts`).
 *
 * @internal
 */
trait ScannerParts
{
    /**
     * The images of such a scan, which is not one that reads ahead, or null.
     */
    private ?NoteImages $noteImages = null;

    private ?NoteRecord $noteRecord = null;

    private ?EntryList $entries = null;

    /**
     * The scan that opens every caret pair may stop at the goal once no more notes are open than this.
     */
    private int $mostNotes = -1;

    /**
     * How many more entries could be open where the scan ended.
     */
    public int $roomAtEnd = 0;

    /**
     * The last line start.
     */
    private int $lineAt = -1;

    /**
     * Whether the scan read a note as text that a `%%` behind it may still close.
     */
    private bool $mayCloseText = false;

    /**
     * A scanner of a part that may end in notes.
     *
     * @return $this
     */
    public function withNoteImages(NoteImages $images, NoteRecord $record, EntryList $entries, int $mostNotes = -1)
    {
        $this->noteImages = $images;
        $this->noteRecord = $record;
        $this->entries = $entries;
        $this->mostNotes = $mostNotes;

        return $this;
    }

    private function startReading(): void
    {
        if ($this->noteImages !== null && $this->notes === null) {
            $this->reading = new BracketReading($this->from, null, count($this->frames), $this->roomLeft());
        }
    }

    /**
     * How many more entries may be open (C2-I-118).
     */
    public function roomLeft(): int
    {
        return Tables::INLINE_DEPTH - $this->openEntries();
    }

    /**
     * Whether the scan may stop at an offset, which is its goal or stands behind it.
     */
    private function endsPass(NoteImages $images, int $i): bool
    {
        if ($this->notesOpen <= $this->mostNotes) {
            return true;
        }
        if ($i < ($this->notes->hiddenTo ?? 0)) {
            return false;
        }
        $isOutside = $this->isOutsideNotes($i);
        if ($isOutside) {
            return $images->isUndecidedAt($i) ? $i === $this->lineAt && $images->staysLoose($i) : $this->holdsRead($images, $i);
        }

        return $i === $this->lineAt && $this->notes === null && $this->notesOpen > 0 && ($this->caretInNote || $this->endsInNotes($i));
    }

    /**
     * Whether the part holds something that took or may take another read.
     */
    private function holdsRead(NoteImages $images, int $i): bool
    {
        return $images->isUnsettled() || $images->settledBefore($i) || $this->caretInNote || $this->notes !== null;
    }

    /**
     * Whether no note that may close is open at an offset, and no note that is text spans it or may still close behind it.
     */
    private function isOutsideNotes(int $i): bool
    {
        if ($this->notesOpen > 0 || $this->notes === null || $this->notes->texts->isEmpty()) {
            return $this->notesOpen === 0;
        }

        return !$this->mayCloseText && !$this->notes->texts->covers($i);
    }

    /**
     * Whether an earlier scan tells that the notes which are open at a line start stay open. The later scans find which of
     * them are text.
     */
    private function endsInNotes(int $i): bool
    {
        if ($this->noteRecord?->staysOpened($i, $this->roomLeft(), 0) !== true) {
            return false;
        }
        $this->caretInNote = true;

        return true;
    }

    /**
     * An opener found no room. Where the note around it turns out to be text, it may find some, and then an image may be
     * open over a `%%` that stands in none now. So that is text in each scan of the read (C2-I-074, C2-I-118).
     */
    private function refuseInNote(int $at): void
    {
        if ($this->notesOpen > 0) {
            $this->noteImages?->doubtNotes($at);
        }
    }

    /**
     * The scan reads the note at a caret as text.
     */
    private function readTextNote(int $start): void
    {
        if ($this->noteImages !== null && $this->noteRecord !== null && !$this->mayCloseText) {
            $this->mayCloseText = !$this->noteRecord->staysText($start, $this->roomLeft());
        }
    }

    /**
     * A line starts in front of an indent and behind it.
     */
    private function startLine(NoteImages $images, int $at, int $behind): void
    {
        $this->lineAt = $behind;
        $this->reading?->startLine($at, $behind);
        if ($this->notesOpen > 0 || $this->notes?->texts->covers($behind) || $this->entries === null) {
            return;
        }
        $images->startOpenLine(new LineStart(
            $behind,
            count($this->frames),
            $this->roomLeft(),
            $this->entries->read($this->frames, $this->capDelims, $this->capPoison, $this->textNoteFloors),
        ));
    }

    /**
     * Starts a scan that is read step by step.
     */
    public function start(): int
    {
        $this->begin();

        return $this->from;
    }

    /**
     * Reads the token at an offset, or the text up to the next one, and returns the offset behind it.
     *
     * @phpstan-impure
     */
    public function next(int $i): int
    {
        $text = strcspn($this->t, self::SPECIALS, $i);

        return $text > 0 ? $i + $text : $this->step($i);
    }

    /**
     * The state of the scan, for another one to go on from.
     */
    public function markHere(int $i): ScanMark
    {
        return $this->markAt($i);
    }

    /**
     * Goes on in a note that is open where the scan starts and that may close.
     */
    public function resumeNote(int $note): void
    {
        $this->noteStates[$note] = -1;
        $this->reading = new BracketReading($this->from, null, 0, 0);
    }

    public function openNotes(): int
    {
        return $this->notesOpen;
    }

    public function openBrackets(): int
    {
        return count($this->frames);
    }

    /**
     * How many brackets are open above the note at a caret.
     */
    public function bracketsAbove(int $note): int
    {
        $above = 0;
        for ($at = count($this->frames) - 1; $at >= 0; $at--) {
            if ($this->frames[$at][0] === self::F_FOOTNOTE && $this->frames[$at][2] === $note) {
                break;
            }
            $above++;
        }

        return $above;
    }

    /**
     * Whether the scan stands at the end of the content.
     */
    public function isAtEnd(int $i): bool
    {
        return $i >= strlen($this->t);
    }
}
