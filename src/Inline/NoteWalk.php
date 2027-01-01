<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use Closure;
use function count;

/**
 * C2-I-074 with C2-I-089: settles the `%%` inside a note that closes for now. One that becomes a comment may take the closing
 * bracket of the note away, and then the note closes further out. Reading the whole part again for each of them costs the
 * square of its length, so they are settled from inside the note, in the order in which the reads of the part would do it.
 *
 * It stops where it cannot tell how the text around the note reads, and then the parts go on as before.
 *
 * @internal
 */
final class NoteWalk
{
    /**
     * The walk may read each byte that it passes this often, and so many bytes besides.
     *
     * @var int
     */
    private const READS = 48;

    /**
     * @var int
     */
    private const FREE = 1 << 12;

    /**
     * A note is followed so far behind its last closing bracket, and so many times its length up to there. One that stays
     * open would be read to the end of the content for nothing.
     *
     * @var int
     */
    private const FREE_BEHIND = 1 << 9;

    /**
     * @var int
     */
    private const LENGTHS_BEHIND = 4;

    private readonly NoteImages $images;

    private readonly NoteRecord $record;

    private FrontNotes $front;

    /**
     * Where the next pass inside the note starts, with no `%%` in front that is not settled, and the next such place.
     */
    private ScanMark $mark;

    private ?ScanMark $next = null;

    /**
     * The same for the pass in which every caret pair opens.
     */
    private Trail $first;

    /**
     * Where that pass does not open the note: the one that reads it with its caret pairs open. The note closes only if it
     * does so there.
     */
    private ?Trail $hidden = null;

    /**
     * @var array<int> The notes that this pass opened in the note.
     */
    private array $inHidden = [];

    private bool $isInImage = false;

    /**
     * Where images are open around the note, the line start behind it that the passes read on to.
     */
    private ?int $behind = null;

    /**
     * @var array<int, true> The notes that the pass with every caret pair open opened behind the start of the note, in
     *   source order.
     */
    private array $opened = [];

    /**
     * What the scanners had read when the walk started.
     */
    private readonly int $readBefore;

    /**
     * @param \MarkupCarve\Carve\Inline\NoteScanners $scanners
     * @param \MarkupCarve\Carve\Inline\NotePasses $notes What the last read of the part settled about the notes.
     * @param int $note
     * @param int $closer Where the note closed last.
     * @param int $length
     * @param int $walked What the walks of the content read so far.
     */
    public function __construct(
        private readonly NoteScanners $scanners,
        private readonly NotePasses $notes,
        private readonly int $note,
        private int $closer,
        private readonly int $length,
        private readonly int $walked,
    ) {
        $this->images = $scanners->images;
        $this->record = $scanners->record;
        $this->readBefore = $scanners->read;
    }

    /**
     * Settles `%%` inside the note as long as it closes and nothing in front of it depends on them.
     */
    public function walk(PartMark $start): void
    {
        if (!$this->mayGoOn() || !$this->enter($start)) {
            return;
        }
        while ($this->mayGoOn()) {
            $at = $this->firstOutside();
            if ($at === null || !$this->goOn($at)) {
                return;
            }
            $this->images->settleInNote($at);
        }
    }

    /**
     * Whether the walk may read on, alone and with those before it.
     */
    private function mayGoOn(): bool
    {
        $read = $this->scanners->read - $this->readBefore;

        return $read <= self::FREE + self::READS * ($this->closer - $this->note)
            && $this->walked + $read <= self::FREE + self::READS * $this->length;
    }

    /**
     * Reads up to the note, in the first pass and in the last one, and returns whether the walk may start there.
     */
    private function enter(PartMark $start): bool
    {
        $from = $start->first->scan ?? $start->scan;
        $front = new FrontNotes($this->notes->texts, $this->record, $start->scan->at, $this->note);
        if (!$front->areKnown || $from->at > $this->note) {
            return false;
        }
        $this->front = $front;
        $first = $this->scanners->make($from, null);
        $at = $this->readTo($first, $first->start(), $this->note);
        $isHidden = $at !== $this->note || $first->roomLeft() <= 0;
        if ($this->hidesInFront($first, $start->scan->at)) {
            return false;
        }
        $this->first = new Trail($first->markHere($at));
        $last = $this->scanners->make($start->scan, $this->notes);
        $at = $this->readTo($last, $last->start(), $this->note);
        if ($at !== $this->note || $last->openNotes() > 0) {
            return false;
        }
        $this->mark = $last->markHere($last->next($at));
        $this->isInImage = $this->mark->openImages > 0;
        if ($isHidden) {
            $this->hidden = new Trail($this->mark);
        }

        return $last->openNotes() === 1;
    }

    /**
     * Whether a note in front of the walk closes that the first pass did not open. What is settled behind it may open it
     * again.
     */
    private function hidesInFront(Scanner $first, int $from): bool
    {
        foreach ($this->notes->starts() as $start) {
            if (
                $start >= $from && $start < $this->note && !isset($first->noteStates[$start]) && !$this->notes->texts->has($start)
            ) {
                return true;
            }
        }

        return false;
    }

    private function readTo(Scanner $scanner, int $from, int $to): int
    {
        for ($at = $from; $at < $to;) {
            $at = $scanner->next($at);
        }
        $this->scanners->read += $at - $from;

        return $at;
    }

    /**
     * The first `%%` in the note that is to be settled, or null where there is none or the reading of the part may change.
     */
    private function firstOutside(): ?int
    {
        if ($this->hidden !== null && !$this->readHidden($this->hidden)) {
            return null;
        }
        $close = $this->readNote();
        if ($close === null) {
            return null;
        }
        $formed = $this->images->formedImages();
        if (!$this->readFirst($close)) {
            return null;
        }
        foreach ($this->inHidden as $start) {
            if (isset($this->opened[$start])) {
                return null;
            }
        }

        return $this->images->firstOutside($formed, $close);
    }

    /**
     * Reads the note from the mark on, and returns the offset of its closing bracket, or null where it stays open, where that
     * stands far behind, or where what stands around the note may read in another way.
     */
    private function readNote(): ?int
    {
        $this->images->startRead();
        $this->images->doubtNotes($this->note);
        $scanner = $this->scanners->make($this->mark, $this->notes);
        $at = $scanner->start();
        $scanner->resumeNote($this->note);
        $this->next = null;
        $end = min(
            $this->length,
            $this->closer + self::FREE_BEHIND + self::LENGTHS_BEHIND * ($this->closer - $this->note),
        );
        while ($at < $end && $scanner->openNotes() > 0) {
            $breaks = $scanner->t[$at] === "\n";
            $at = $scanner->next($at);
            if ($breaks && !$this->images->hasLoose()) {
                $this->next = $scanner->markHere($at);
            }
        }
        $this->scanners->read += $at - $this->mark->at;
        $close = $scanner->noteStates[$this->note] ?? -1;
        if ($close < 0) {
            return null;
        }
        $this->closer = $close;
        $this->behind = null;
        $isAsBefore = $this->front->stayOpen($close) && (!$this->isInImage || $this->outerStayOpen($scanner, $close));

        return $isAsBefore ? $close : null;
    }

    /**
     * Whether no image that is open around the note forms behind it.
     */
    private function outerStayOpen(Scanner $scanner, int $close): bool
    {
        $lineEnd = strpos($scanner->t, "\n", $close);
        if ($lineEnd === false) {
            return !str_contains(substr($scanner->t, $close + 1), ']');
        }
        if (str_contains(substr($scanner->t, $close, $lineEnd - $close), '^')) {
            return false;
        }
        $this->behind = $this->readTo($scanner, $close + 1, $lineEnd + 1);

        return $this->images->outerStayOpen($this->note);
    }

    /**
     * Reads on in the pass in which every caret pair opens, until it is behind the closing bracket. Returns whether the notes
     * in front stay open there.
     */
    private function readFirst(int $close): bool
    {
        $scanner = $this->scanners->make($this->first->mark, null);
        $from = $this->first->mark->at;
        $at = $this->readOn(
            $scanner,
            $this->first,
            $this->next ?? $this->mark,
            fn (int $at): bool => $this->mayStop($at, $close),
        );
        $this->scanners->finishOpened($scanner, $at);
        while ((array_key_last($this->opened) ?? -1) >= $from) {
            array_pop($this->opened);
        }
        foreach ($scanner->noteStates as $start => $_) {
            if ($start >= $from) {
                $this->opened[$start] = true;
            }
        }

        return ($this->behind === null || $this->meetsBehind($scanner, $at)) && $this->openedStay($scanner, $at);
    }

    /**
     * Reads the note with its caret pairs open, as a scan does ahead for a note that the first pass does not open. Returns
     * whether it closes. A note inside it that the first pass opens would read in another way, so the walk ends where there is
     * one.
     */
    private function readHidden(Trail $hidden): bool
    {
        $scanner = $this->scanners->make($hidden->mark, new NotePasses(new ReadBudget(0, 0, 0), new NoteRecord()));
        $this->images->isBeside = true;
        $this->readOn(
            $scanner,
            $hidden,
            $this->mark,
            fn (int $_): bool => ($scanner->noteStates[$this->note] ?? -1) >= 0,
        );
        $this->images->isBeside = false;
        if (($scanner->noteStates[$this->note] ?? -1) < 0) {
            return false;
        }
        $this->inHidden = array_values(array_diff(array_keys($scanner->noteStates), [$this->note]));

        return true;
    }

    /**
     * Reads on along a trail until a test holds, and returns the offset there.
     *
     * @param \MarkupCarve\Carve\Inline\Scanner $scanner
     * @param \MarkupCarve\Carve\Inline\Trail $trail
     * @param \MarkupCarve\Carve\Inline\ScanMark $base Where the pass in the note starts next.
     * @param \Closure(int): bool $stops
     */
    private function readOn(Scanner $scanner, Trail $trail, ScanMark $base, Closure $stops): int
    {
        $from = $scanner->start();
        $goal = $trail->goal;
        $trail->next = null;
        for ($at = $from; $at < $this->length && !$stops($at);) {
            if ($at === $goal && $at > $from) {
                $trail->next = $scanner->markHere($at);
            }
            if ($at <= $base->at && $this->mayStart($scanner->t, $at)) {
                $trail->goal = $at;
            }
            $at = $scanner->next($at);
        }
        $this->scanners->read += $at - $from;

        return $at;
    }

    /**
     * Whether a pass may start at an offset: nothing that it reads looks back at a token in front.
     */
    private function mayStart(string $text, int $at): bool
    {
        return $at === 0 || !str_contains('}:', $text[$at - 1]);
    }

    /**
     * Whether the first pass stands at the line start behind the note, as the last one did there. Else the notes behind may
     * read in another way, and then so may the images around the note.
     */
    private function meetsBehind(Scanner $scanner, int $at): bool
    {
        return $at >= $this->length
            || ($at === $this->behind && $this->record->openedStandsAt($at, $scanner->openBrackets()));
    }

    /**
     * Whether that pass may end at an offset, where the record of the last one tells the rest.
     */
    private function mayStop(int $at, int $close): bool
    {
        if ($this->behind !== null) {
            return $at >= $this->behind;
        }

        return $at > $close && ($this->front->unclosed === [] || $this->record->openedMeets($at));
    }

    private function openedStay(Scanner $scanner, int $at): bool
    {
        $open = $this->front->unclosed;
        if ($open === []) {
            return true;
        }
        foreach ($open as $start) {
            if (($scanner->noteStates[$start] ?? -1) >= 0) {
                return false;
            }
        }
        if ($at >= $this->length) {
            return true;
        }
        $above = $scanner->bracketsAbove($open[count($open) - 1]);

        return $this->record->openedStays($at, $scanner->openBrackets(), $above, $scanner->roomLeft());
    }

    /**
     * The `%%` at an offset is settled next: the passes start behind what stands in front of it. Returns whether they can.
     */
    private function goOn(int $at): bool
    {
        if ($at < $this->mark->at) {
            return false;
        }
        if ($this->next !== null) {
            if ($this->next->at > $at) {
                return false;
            }
            $this->mark = $this->next;
            $this->next = null;
        }
        $this->first->advance($at);
        $this->hidden?->advance($at);

        return $this->first->mark->at <= $at;
    }
}
