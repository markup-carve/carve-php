<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\Generated\Tables;
use function count;

/**
 * Internal scanner stage: where a part of a content may end (C2-I-074).
 *
 * @internal
 */
trait ScannerParts
{
    /**
     * What earlier scans of the content tell of its brackets, for a scan of a part.
     */
    private ?NoteRecord $noteRecord = null;

    private ?EntryList $entries = null;

    /**
     * The last line start.
     */
    private int $lineAt = -1;

    /**
     * Whether a part of the content ends here: nothing behind changes what stands in front, and the part holds something
     * that took or may take another read.
     */
    private function endsPart(int $i): bool
    {
        if ($this->altImages === null) {
            return false;
        }
        $isOutside = $this->isOutsideNotes($i);
        if ($this->altImages->isUndecided() && !($isOutside && $this->altImages->staysLoose($i))) {
            return $this->endsInNotes($i);
        }
        if (!$isOutside) {
            return $this->endsAtLoose($this->altImages) || $this->endsInNotes($i);
        }

        return $this->altImages->isUnsettled() || $this->altImages->settledBefore($i) || $this->caretInNote
            || $this->caretsOpen || $this->notes !== null;
    }

    /**
     * Whether no note that may close is open at an offset, and no note that is text spans it.
     */
    private function isOutsideNotes(int $i): bool
    {
        if ($this->notesOpen > 0 || $this->notes === null) {
            return $this->notesOpen === 0;
        }
        if ($this->altImages?->partsInNotes === false) {
            return $this->notes->texts->isEmpty();
        }

        return !$this->notes->texts->covers($i);
    }

    /**
     * Whether a read may end in a note at a `%%` that is a comment whatever follows. As long as no caret pair stands in the
     * note, it reads the same up to there whether it closes or not.
     */
    private function endsAtLoose(AltImages $altImages): bool
    {
        return $this->notes === null && !$this->caretsOpen && !$this->caretInNote && $altImages->settlesLoose();
    }

    /**
     * Whether a scan before the notes settle may end at a line start since an earlier one tells that the notes which are
     * open there stay open. The later scans find which of them are text.
     */
    private function endsInNotes(int $i): bool
    {
        if ($this->notes !== null || $this->notesOpen === 0 || $i !== $this->lineAt || $this->altImages?->partsInNotes === false) {
            return false;
        }
        $room = Tables::INLINE_DEPTH - $this->openEntries();
        if ($this->noteRecord?->staysOpen($i, $room, $this->caretsOpen) !== true) {
            return false;
        }
        $this->caretInNote = true;

        return true;
    }

    private function lineStart(int $at): LineStart
    {
        $this->entries ??= new EntryList(self::F_IMAGE);

        return new LineStart(
            $at,
            count($this->frames),
            Tables::INLINE_DEPTH - $this->openEntries(),
            $this->entries->read($this->frames, $this->capDelims, $this->capPoison, $this->textNoteFloors),
        );
    }
}
