<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use function strlen;

/**
 * C2-I-074 with C2-I-089: reads a content in parts that may end in notes which never close, for one whose `%%` would take a
 * guess when it is read in parts outside every note (`ImageNotePasses`). It counts only where it takes no guess at all.
 *
 * A note stays open where the brackets behind it, whatever becomes of each `%%` there, do not close it. One last read of the
 * whole content confirms that.
 *
 * @internal
 */
final class NoteParts
{
    /**
     * The scans may read each byte of a part this often, and beyond that this many bytes and this many times the length of
     * the content.
     *
     * @var int
     */
    private const READS_OF_PART = 64;

    /**
     * @var int
     */
    private const FREE_AHEAD = 1 << 14;

    /**
     * @var int
     */
    private const READS_AHEAD = 8;

    /**
     * What the notes of the content may be read on their own.
     *
     * @var int
     */
    private const FREE_OWN = 1 << 16;

    /**
     * @var int
     */
    private const READS_OWN = 8;

    /**
     * What may be read to settle `%%` that the scans of a part hide, one at a time.
     *
     * @var int
     */
    private const FREE_HIDDEN = 1 << 16;

    /**
     * @var int
     */
    private const READS_HIDDEN = 16;

    /**
     * So many parts may be tried once more in vain.
     *
     * @var int
     */
    private const VAIN_RETRIES = 8;

    /**
     * So often the first scan of a part reads on to where a later one ended.
     *
     * @var int
     */
    private const LONGER_READS = 4;

    /**
     * So many scans may settle the notes of a part.
     *
     * @var int
     */
    private const MAX_PASSES = 8;

    private readonly int $length;

    private readonly NoteImages $images;

    private readonly NoteRecord $record;

    private readonly ReadBudget $ownReads;

    private readonly ReadBudget $hiddenReads;

    private int $retriesLeft = self::VAIN_RETRIES;

    /**
     * What the walks inside notes read.
     */
    private int $walked = 0;

    /**
     * The last `%%` that was settled when the reads of the part began.
     */
    private int $settledBefore = -1;

    /**
     * How the scan with every caret pair open stands behind the part, or null where the later ones read what it did.
     */
    private ?FirstMark $first = null;

    /**
     * @var array<int, true> The carets of the notes that are text and that a part ended in.
     */
    private array $endedIn = [];

    public function __construct(private readonly NoteScanners $scanners, string $text)
    {
        $this->length = strlen($text);
        $this->images = $scanners->images;
        $this->record = $scanners->record;
        $this->ownReads = new ReadBudget(self::FREE_OWN, self::READS_OWN, $this->length);
        $this->hiddenReads = new ReadBudget(self::FREE_HIDDEN, self::READS_HIDDEN, $this->length);
    }

    /**
     * The last scan of the content, or null where it would take a guess.
     */
    public function read(): ?NoteScan
    {
        if (!$this->readParts()) {
            return null;
        }
        // One read of the whole content, as if nothing were known of its notes, builds the tokens.
        $this->images->startLastRead();
        $this->record->forget();
        $last = $this->settlePart(new PartMark(), $this->length);

        return $last !== null && $this->areStillText($last) ? $last : null;
    }

    /**
     * Whether each note that a part ended in is text: a `%%` that was settled behind one may close it after all, and then
     * what the parts settled inside it does not hold.
     */
    private function areStillText(NoteScan $last): bool
    {
        foreach ($this->endedIn as $start => $_) {
            if (($last->scanner->noteStates[$start] ?? -1) >= 0) {
                return false;
            }
        }

        return true;
    }

    /**
     * Settles the content part by part, and returns whether that took no guess.
     */
    private function readParts(): bool
    {
        $ahead = new ReadBudget(self::FREE_AHEAD, self::READS_AHEAD, $this->length);
        $mark = new PartMark();
        // A walk may settle `%%` far behind its part. The reads that took count for the text up to there, once.
        $counted = 0;
        while ($mark->scan->at < $this->length) {
            $before = $this->scanners->read - $this->walked;
            $last = $this->settlePart($mark, 0);
            if ($last === null) {
                return false;
            }
            $reached = max($counted, $last->end(), $this->images->settledUpTo());
            $mark = $this->endPart($last);
            $ahead->spend(max(0, $this->scanners->read - $this->walked - $before - self::READS_OF_PART * ($reached - $counted)));
            $counted = $reached;
            if ($ahead->isSpent()) {
                return false;
            }
        }

        return true;
    }

    private function endPart(NoteScan $last): PartMark
    {
        $end = $last->end();
        $this->images->endPart($end);
        if ($end < $this->length) {
            $this->endedIn += array_fill_keys($last->notes?->texts->starts() ?? [], true);
        }

        return new PartMark($last->scanner->mark ?? new ScanMark($end), $this->first);
    }

    /**
     * Reads the part from a mark on until its `%%` are settled. Returns its last scan, or null where that takes a guess.
     */
    private function settlePart(PartMark $mark, int $goal): ?NoteScan
    {
        for (;;) {
            $before = $this->scanners->read;
            $last = $this->readPart($mark, $goal);
            if ($last === null) {
                return null;
            }
            $hasSettled = $this->settleHidden($mark, $last);
            if ($hasSettled) {
                $this->hiddenReads->spend($this->scanners->read - $before);
            }
            if ($hasSettled === null || $this->hiddenReads->isSpent()) {
                return null;
            }
            if ($hasSettled) {
                continue;
            }
            if (!$this->images->isUnsettled() || !$this->images->settle($last->scanner)) {
                return $this->images->stopped ? null : $last;
            }
            $this->walkNote($mark, $last);
        }
    }

    /**
     * A read of the whole content that knows no note keeps the first open one open, and then each caret pair behind it is an
     * ordinary bracket (C2-I-089). So it may read a `%%` that an atom hides from these scans. One that stands in no image
     * then is a comment (C2-I-074). Returns whether there was one, or null where there are too many to ask about.
     */
    private function settleHidden(PartMark $mark, NoteScan $last): ?bool
    {
        $note = min([PHP_INT_MAX, ...array_keys($this->endedIn), ...($last->notes?->texts->starts() ?? [])]);
        $hidden = $this->images->hidden($last->scanner, $note);
        if ($hidden === null || $hidden === []) {
            return $hidden === null ? null : false;
        }
        $images = $this->readInNote($mark, $last, $note, max($hidden));
        foreach ($hidden as $at) {
            if ($images->isKept($at)) {
                $this->images->settleInNote($at);

                return true;
            }
        }

        return false;
    }

    /**
     * Reads the part up to an offset with that note open.
     */
    private function readInNote(PartMark $mark, NoteScan $last, int $note, int $to): NoteImages
    {
        $aside = $this->scanners->aside();
        $open = array_fill_keys([...($last->notes?->starts() ?? []), $note], -1);
        $scanner = $aside->make($mark->scan, new NotePasses(new ReadBudget(0, 0, 0), new NoteRecord(), $open));
        $at = $scanner->start();
        if ($note < $at) {
            $scanner->resumeNote($note);
        }
        $this->scanners->read += max(0, $to - $at);
        while ($at <= $to) {
            $at = $scanner->next($at);
        }

        return $aside->images;
    }

    /**
     * Where the last read settled a `%%` inside a note that closes, settles more of them in there.
     */
    private function walkNote(PartMark $mark, NoteScan $last): void
    {
        if ($last->notes === null) {
            return;
        }
        $at = $this->images->settledNow;
        foreach ($last->scanner->noteStates as $start => $close) {
            if ($start < $at && $at < $close) {
                $before = $this->scanners->read;
                (new NoteWalk($this->scanners, $last->notes, $start, $close, $this->length, $this->walked))->walk($mark);
                $this->walked += $this->scanners->read - $before;

                return;
            }
        }
    }

    /**
     * Reads the part from a mark on, at least to the goal. A read that comes to the end of the content may tell that a note
     * stays open, so that the part ends near its goal after all.
     */
    private function readPart(PartMark $mark, int $goal): ?NoteScan
    {
        $first = $this->readNotes($mark, $goal);
        if ($first !== null && $first->end() < $this->length) {
            return $first;
        }
        $whole = $first ?? $this->readNotes($mark, $this->length, true);
        if ($whole === null || $goal >= $this->length || $this->retriesLeft === 0 || !$this->mayEndEarlier($whole)) {
            return $whole;
        }
        $again = $this->readNotes($mark, $goal, true);
        if ($again !== null && $again->end() < $this->length) {
            return $again;
        }
        $this->retriesLeft--;

        return $again ?? $this->readNotes($mark, $this->length, true);
    }

    private function mayEndEarlier(NoteScan $whole): bool
    {
        return $whole->notes?->texts->isEmpty() === false && !$this->images->isSettledIn($whole->scanner);
    }

    /**
     * Reads the part from a mark on and settles its notes: the scan with every caret pair open goes on from where it stood
     * at the end of the part in front, and then as far as the later ones come, so that each reads what it would in the whole
     * content. Returns the last scan, or null where the notes do not settle.
     */
    private function readNotes(PartMark $mark, int $goal, bool $isAgain = false): ?NoteScan
    {
        // What was recorded since the `%%` was settled holds, but not for a reread of the same part.
        $this->settledBefore = $isAgain ? max($this->settledBefore, $this->images->settledNow) : $this->images->settledNow;
        $this->images->settledNow = -1;
        $this->record->holdBehind(max($this->settledBefore, $this->images->unsureTo));
        $this->images->startRead($isAgain);
        $start = $mark->scan->at;
        $goal = max($goal, $start + 1);
        if ($mark->first === null) {
            $scan = $this->scanners->scan($mark->scan, null, $goal);
        } else {
            // The later scans may stand in an image that this one closed, and the other way round. A `%%` may start the part.
            $this->images->doubtNotes($start - 1);
            $scan = $this->scanners->scan($mark->first->scan, null, $goal, 0);
        }
        if ($mark->first === null && !$scan->scanner->caretInNote) {
            $this->first = null;

            return $this->finish($scan);
        }

        return $this->settleNotes($mark, $scan);
    }

    private function finish(NoteScan $last): NoteScan
    {
        $this->images->finishNotes($last->end(), $last->scanner->depthPeak);

        return $last;
    }

    private function settleNotes(PartMark $mark, NoteScan $scan): ?NoteScan
    {
        $first = $this->firstMark($scan->scanner);
        $notes = $scan->scanner->noteStates + ($mark->first->notes ?? []);
        $end = $scan->end();
        for ($left = self::LONGER_READS; $left > 0; $left--) {
            $this->images->startPasses();
            $last = $this->narrowNotes($mark->scan, $end, $notes);
            if ($last === null) {
                $this->images->dropPasses();

                return null;
            }
            $to = $last->end();
            $at = $first->scan->at;
            if ($to < $at && $first->met >= $to) {
                // The first scan met a `%%` behind that may yet be a comment, so the later ones go on to where it stands.
                $end = $at;
                $this->images->dropPasses();

                continue;
            }
            if ($to <= $at && $this->staysAsRead($first, $last)) {
                $this->first = $first->behind($notes, $to);

                return $this->finish($last);
            }
            $this->images->dropPasses();
            // It goes on to there, or to where a note that it left open and that is text closes or is known to stay open.
            $isAhead = $to > $at;
            $scan = $this->scanners->scan($first->scan, null, $isAhead ? $to : $at + 1, $isAhead ? PHP_INT_MAX : 0);
            $first = $this->firstMark($scan->scanner);
            $notes = $scan->scanner->noteStates + $notes;
            $end = $isAhead ? $to : $scan->end();
        }

        return null;
    }

    private function firstMark(Scanner $scanner): FirstMark
    {
        return new FirstMark($scanner->mark ?? new ScanMark($scanner->end), $scanner->roomAtEnd, $this->images->met);
    }

    /**
     * Runs the later scans from the notes that the first one read, and returns the last, or null where they settle nothing.
     *
     * @param \MarkupCarve\Carve\Inline\ScanMark $mark
     * @param int $goal
     * @param array<int, int> $candidates
     */
    private function narrowNotes(ScanMark $mark, int $goal, array $candidates): ?NoteScan
    {
        $notes = new NotePasses($this->ownReads, $this->record, $candidates);
        for ($pass = 0; $pass < self::MAX_PASSES; $pass++) {
            $last = $this->scanners->scan($mark, $notes, $goal);
            if (!$notes->narrow($last->scanner)) {
                return $last;
            }
            $goal = $last->end();
        }

        return null;
    }

    /**
     * Whether each note that is text and that the first scan still leaves open stays open in it: else it spans what it closes
     * over.
     */
    private function staysAsRead(FirstMark $first, NoteScan $last): bool
    {
        $texts = $last->notes?->texts;
        if ($texts === null || $first->scan->at >= $this->length || !$first->hasOpenNote($texts)) {
            return true;
        }

        return $this->record->staysOpened($first->scan->at, $first->room, $first->above());
    }
}
