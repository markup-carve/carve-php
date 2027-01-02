<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use function count;
use function strlen;

/**
 * What the scans of a content know of its `%%` where its parts may end in notes that stay open (`NoteParts`). Unlike the
 * reading that takes its parts outside every note, it never guesses: a `%%` whose image may form behind the end of a part
 * is left to the next one.
 *
 * @internal
 */
final class NoteImages extends AltImages
{
    /**
     * So many hidden `%%` of a part may be asked about, which bounds the memory.
     *
     * @var int
     */
    private const MAX_HIDDEN = 1 << 14;

    /**
     * So many runs of comments may end early in a part.
     *
     * @var int
     */
    private const SHORT_RUNS = 4;

    /**
     * More of them only while this many more reads are left for the others.
     *
     * @var int
     */
    private const READS_KEPT = 3;

    private int $shortRuns = 0;

    /**
     * How many of the open images opened in front of the first loose `%%`, and the first one that opened behind it.
     */
    private int $covering = 0;

    private int $behind = PHP_INT_MAX;

    /**
     * From where on a kept `%%` may stand in an image that is still open, or null where no earlier read told.
     */
    private ?int $openFrom = null;

    /**
     * The `%%` that the earlier scans of the read kept, in source order, and the number of the next one that this scan comes
     * to.
     *
     * @var array<int>
     */
    private array $before = [];

    private int $nextBefore = 0;

    /**
     * @var array<int> Those of them that this scan read in an atom and that no image covers so far.
     */
    private array $hiddenLoose = [];

    /**
     * The openers and the ends of the images that the scan formed, in the order of the ends.
     *
     * @var array<int, int>
     */
    private array $formed = [];

    /**
     * The openers, by the number of the image.
     *
     * @var array<int>
     */
    private array $openers = [];

    private ?LineRecords $records;

    /**
     * @var array<int, true> What was kept when `startPasses()` was called.
     */
    private array $keptBefore = [];

    /**
     * Where the part starts.
     */
    private int $partStart = 0;

    /**
     * The last `%%` that was looked for: from where on, and where the first one stands.
     */
    private int $percentAfter = 0;

    private int $percentAt = -1;

    /**
     * The last `%%` that the scan met and that is not settled, or -1.
     */
    public int $met = -1;

    /**
     * The last `%%` that the read took as a comment though it is not settled, or -1: another front may keep it.
     */
    public int $unsureTo = -1;

    /**
     * The last `%%` settled so far, or -1.
     */
    public int $settledNow = -1;

    /**
     * Where the last `%%` stands that was settled in the part, or -1.
     */
    public function settledUpTo(): int
    {
        return $this->settledTo;
    }

    public function __construct(string $text, bool $shortcuts)
    {
        parent::__construct($text, $shortcuts);
        $this->mayGuess = false;
        $this->inParts = true;
        $this->records = new LineRecords();
    }

    /**
     * Starts a read, or reads the same part again: what the scans of the first read kept counts too.
     */
    public function startRead(bool $isAgain = false): void
    {
        $this->caretFrom = PHP_INT_MAX;
        $this->unsureTo = -1;
        if (!$isAgain) {
            $this->kept = [];
        }
    }

    public function startScan(?ScanMark $mark): void
    {
        parent::startScan($mark);
        $this->openFrom = null;
        $this->formed = [];
        $this->openers = [];
        ksort($this->kept);
        $this->before = array_keys($this->kept);
        $this->nextBefore = 0;
        $this->hiddenLoose = [];
        $this->met = -1;
        $this->records?->startScan();
    }

    protected function startAhead(): void
    {
        parent::startAhead();
        $this->keptBefore = [];
        $this->records = null;
        $this->before = [];
        $this->nextBefore = 0;
        $this->hiddenLoose = [];
        $this->formed = [];
        $this->openers = [];
    }

    /**
     * Scans that settle the notes start, from those that the first scan has read so far.
     */
    public function startPasses(): void
    {
        $this->keptBefore = $this->kept;
    }

    /**
     * The first scan has to read on, and may find that other notes close. What the later ones kept since `startPasses()` is
     * no part of the read then: a code span may hold it in each scan that goes by the right notes.
     */
    public function dropPasses(): void
    {
        $this->kept = $this->keptBefore;
    }

    public function doubt(int $to): void
    {
        $this->unsureTo = max($this->unsureTo, $to);
    }

    /**
     * What stands behind an offset may read a caret pair in another way than the first scan did.
     */
    public function doubtNotes(int $from): void
    {
        $this->caretFrom = min($this->caretFrom, $from);
    }

    public function startOpenLine(LineStart $line): void
    {
        $this->records?->startLine($line);
    }

    /**
     * The last scan ended at an offset, and its notes are settled.
     */
    public function finishNotes(int $end, int $peak): void
    {
        $this->records?->finishScan($end, $end === strlen($this->text), $peak, $this->formed);
    }

    /**
     * Whether an open image may still cover a `%%` in front of an offset that no image covers so far.
     */
    public function isUndecidedAt(int $at): bool
    {
        if ($this->nextBefore < count($this->before)) {
            $this->passBefore($at);
        }

        return ($this->loose >= 0 && $this->covering > 0) || ($this->hiddenLoose !== [] && $this->open > 0);
    }

    /**
     * The scan went on to an offset. A `%%` that an earlier one kept in front of it may stand in an atom now.
     */
    private function passBefore(int $to): void
    {
        $from = $this->nextBefore;
        for ($count = count($this->before); $this->nextBefore < $count && $this->before[$this->nextBefore] < $to;) {
            $this->nextBefore++;
        }
        // The images are in the order of their ends, so one way back over both tells which of them an image holds.
        $loose = [];
        $outermost = PHP_INT_MAX;
        for ($number = $this->nextBefore - 1, $last = count($this->openers) - 1; $number >= $from; $number--) {
            $at = $this->before[$number];
            for (; $last >= 0 && $this->formed[$this->openers[$last]] > $at; $last--) {
                $outermost = min($outermost, $this->openers[$last]);
            }
            if ($at < $outermost && !isset($this->numbers[$at])) {
                $loose[] = $at;
            }
        }
        if ($loose !== []) {
            array_push($this->hiddenLoose, ...array_reverse($loose));
        }
    }

    /**
     * Whether an earlier scan tells that no image which is open at a line start forms over the first `%%` that no image
     * covers so far.
     */
    public function staysLoose(int $at): bool
    {
        $from = $this->records?->formsFrom($at);
        $loose = min($this->hiddenLoose[0] ?? PHP_INT_MAX, $this->loose < 0 ? PHP_INT_MAX : $this->loose);
        if ($from === null || $from < $loose) {
            return false;
        }
        $this->openFrom = $from;

        return true;
    }

    public function openImage(int $start): void
    {
        if ($this->open === $this->covering) {
            $this->behind = $start;
        }
        parent::openImage($start);
    }

    public function closeImage(int $start): void
    {
        parent::closeImage($start);
        if ($this->open <= $this->covering) {
            $this->covering = $this->open;
            $this->behind = PHP_INT_MAX;
        }
    }

    public function formImage(int $start, int $close): void
    {
        $this->formed[$start] = $close;
        $this->openers[] = $start;
        while ($this->hiddenLoose !== [] && end($this->hiddenLoose) > $start) {
            array_pop($this->hiddenLoose);
        }
        $loose = $this->loose;
        parent::formImage($start, $close);
        if ($this->loose !== $loose) {
            $this->loosen();
        }
    }

    protected function keep(int $at, int $brackets, int $delimiters): void
    {
        $loose = $this->loose;
        parent::keep($at, $brackets, $delimiters);
        if ($this->loose !== $loose) {
            $this->loosen();
        }
    }

    /**
     * There is another first loose `%%`.
     */
    private function loosen(): void
    {
        if ($this->loose >= 0) {
            $this->covering = $this->open;
            $this->behind = PHP_INT_MAX;
        }
    }

    public function closeBracket(int $depth): void
    {
        parent::closeBracket($depth);
        $this->records?->close($depth);
    }

    public function keepsInLabel(int $at): bool
    {
        if (parent::keepsInLabel($at)) {
            return true;
        }
        $this->records?->cut($at);

        return false;
    }

    protected function mayKeep(int $at): bool
    {
        if (isset($this->comments[$at])) {
            $this->passedComment = true;

            return false;
        }
        $this->met = $at;
        if (isset($this->cut[$at]) || isset($this->cutBefore[$at])) {
            return false;
        }

        return $this->open > 0 || ($at > $this->caretFrom && $this->inBounds($at));
    }

    protected function forgetStartsAt(int $at): void
    {
        if (!isset($this->comments[$at])) {
            $this->doubt($at);
            $this->records?->forgetScan();
        }
    }

    public function endPart(int $end): void
    {
        parent::endPart($end);
        $this->partStart = $end;
    }

    /**
     * Starts the last read, of the whole content.
     */
    public function startLastRead(): void
    {
        $this->startPart();
        $this->partStart = 0;
    }

    /**
     * The `%%` in front of the first misread one that no scan of the read kept and no image of the last one holds, where one
     * that reads by other notes may keep it. Only those behind an offset, or null where they are too many.
     *
     * @return list<int>|null
     */
    public function hidden(Scanner $last, int $behind): ?array
    {
        $end = $this->misread($last)[0] ?? $last->end;
        $hidden = $this->hiddenIn(max($this->partStart, min($behind, $end) + 1), $end, self::MAX_HIDDEN + 1);

        return count($hidden) > self::MAX_HIDDEN ? null : $hidden;
    }

    /**
     * The first ones between two offsets that no scan of the read kept and no image of the last one holds.
     *
     * @return list<int>
     */
    private function hiddenIn(int $from, int $end, int $most): array
    {
        $images = $this->outermost();
        $hidden = [];
        for ($at = $this->percentFrom($from); $at < $end; $at = $this->percentFrom($at + 2)) {
            while ($images !== [] && end($images) <= $at) {
                array_pop($images);
            }
            if ($images !== [] && key($images) < $at) {
                $at = end($images) - 2;

                continue;
            }
            if (!isset($this->kept[$at]) && !isset($this->comments[$at]) && $this->inBounds($at)) {
                $hidden[] = $at;
                if (count($hidden) === $most) {
                    break;
                }
            }
        }

        return $hidden;
    }

    /**
     * Ends in front of the first `%%` between them that no scan shows: once one in front is a comment, another note may be
     * the first that stays open, and a scan that keeps it open may show that one.
     *
     * @param list<int> $misread
     * @param \MarkupCarve\Carve\Inline\Scanner $last
     */
    protected function settleRun(array $misread, Scanner $last): void
    {
        $isScarce = $this->shortRuns >= self::SHORT_RUNS && $this->isLastRead($last->from, $last->end, self::READS_KEPT);
        $hidden = $isScarce ? [] : $this->hiddenIn($misread[0] ?? 0, $misread[count($misread) - 1] ?? 0, 1);
        if ($hidden !== []) {
            $this->shortRuns++;
            $misread = array_values(array_filter($misread, static fn (int $at): bool => $at < $hidden[0]));
        }
        parent::settleRun($misread, $last);
    }

    public function startPart(): void
    {
        parent::startPart();
        $this->shortRuns = 0;
    }

    /**
     * The images of the last scan that stand in no other one, from the last to the first: the closing bracket by the `!`.
     *
     * @return array<int, int>
     */
    private function outermost(): array
    {
        $outermost = [];
        $open = PHP_INT_MAX;
        for ($close = end($this->formed); $close !== false; $close = prev($this->formed)) {
            $at = (int)key($this->formed);
            if ($at < $open) {
                $outermost[$at] = $close;
                $open = $at;
            }
        }

        return $outermost;
    }

    /**
     * The first `%%` from an offset on, or the largest number without one. The parts ask for the same one many times.
     */
    private function percentFrom(int $from): int
    {
        if ($from < $this->percentAfter || $from > $this->percentAt) {
            $at = $from > strlen($this->text) ? false : strpos($this->text, '%%', $from);
            $this->percentAfter = $from;
            $this->percentAt = $at === false ? PHP_INT_MAX : $at;
        }

        return $this->percentAt;
    }

    /**
     * For a scan on the side: every `%%` behind an image opener that it reads is kept.
     */
    public function keepAll(): void
    {
        $this->startRead();
        $this->doubtNotes(-1);
    }

    public function isKept(int $at): bool
    {
        return isset($this->kept[$at]);
    }

    /**
     * Whether the read that ended at an offset left no `%%` to settle.
     */
    public function isSettledIn(Scanner $last): bool
    {
        return $this->misread($last) === [];
    }

    /**
     * Without those that a read behind the end of the scan decides. A scan with every caret pair open may read on behind it.
     *
     * @return array<int>
     */
    protected function misread(Scanner $last): array
    {
        $outside = $this->outside($this->formed);
        if ($last->end >= strlen($this->text)) {
            return $outside;
        }
        $from = min($last->end, $this->openFrom ?? ($this->covering === 0 ? $this->behind : PHP_INT_MAX));

        return array_values(array_filter($outside, static fn (int $at): bool => $at < $from));
    }

    protected function comment(int $at): void
    {
        parent::comment($at);
        $this->settledNow = max($this->settledNow, $at);
        $this->records?->settle($at);
    }

    /**
     * Settles the `%%` at an offset, which a walk inside a note found outside every image.
     */
    public function settleInNote(int $at): void
    {
        $this->comment($at);
        $this->settledTo = max($this->settledTo, $at);
    }

    /**
     * Whether the scan kept a `%%` that no image covers so far.
     */
    public function hasLoose(): bool
    {
        return $this->loose >= 0;
    }

    /**
     * The images that the scan formed: the end of each, by its opener, in the order of the ends.
     *
     * @return array<int, int>
     */
    public function formedImages(): array
    {
        return $this->formed;
    }

    /**
     * Whether no image around the note at a caret formed so far, and an earlier scan tells that none forms behind the last
     * line start.
     */
    public function outerStayOpen(int $note): bool
    {
        return ($this->openers === [] || min($this->openers) >= $note) && $this->records?->formsNone() === true;
    }

    /**
     * The first `%%` in front of an offset that a scan of the read kept and that none of the images holds, or null.
     *
     * @param array<int, int> $formed
     * @param int $to
     */
    public function firstOutside(array $formed, int $to): ?int
    {
        $first = $this->outside($formed)[0] ?? $to;

        return $first < $to ? $first : null;
    }
}
