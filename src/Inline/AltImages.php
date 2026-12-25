<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

use MarkupCarve\Carve\Generated\Tables;
use function strlen;

/**
 * C2-I-074 with C2-I-024: which `%%` behind an image opener are alt text. The leftmost one that stands in no image once
 * it is read as text is a comment, and the content is read again, since a comment takes the brackets behind it.
 *
 * One read of a content is one or more scans, each settling the notes for the next (C2-I-089). A read keeps every `%%`
 * that may stand in an image; one that a scan of it kept and that stands in no image of the last scan was misread.
 *
 * @internal
 */
final class AltImages
{
    /**
     * A part of a content may be read this often, or as often as this many bytes allow, one leftmost `%%` at a time.
     * The cost stays linear in a document of many contents.
     *
     * @var int
     */
    private const EXACT_READS = 8;

    /**
     * @var int
     */
    private const FREE_BYTES = 1 << 14;

    /**
     * The reads past those: each settles every `%%` it shows outside an image, and behind the last every one that is
     * left is a comment.
     *
     * @var int
     */
    private const HASTY_READS = 8;

    /**
     * @var array<int, true> The `%%` settled as comments, by offset.
     */
    private array $comments = [];

    /**
     * Behind the last read: the `%%` that are text, by offset. All others are comments.
     *
     * @var array<int, true>|null
     */
    private ?array $texts = null;

    private bool $textsNarrowed = false;

    /**
     * The reads of the part so far, the bytes they count, and those of them past the bound.
     */
    private int $reads = 0;

    private int $spent = 0;

    private int $hasty = 0;

    /**
     * The last comment settled in the part, or -1, and whether the scan read a settled comment of any part.
     */
    private int $settledTo = -1;

    private bool $passedComment = false;

    /**
     * The first caret pair in an open note whose brackets pair in another way where the notes make its caret text: an
     * opener in its label is open then.
     */
    private int $caretFrom = PHP_INT_MAX;

    /**
     * The first `![` and the last `]` of the content.
     *
     * @var array{int, int}|null
     */
    private ?array $bounds = null;

    private ?int $lastImageClose = null;

    /**
     * @var array<int, true> The `%%` that the scans of this read kept, by offset.
     */
    private array $kept = [];

    /**
     * Those of them that some scan kept in a label. In parts they stay: a later read may save the scan that shows it.
     *
     * @var array<int, true>
     */
    private array $inLabels = [];

    /**
     * The `%%` the current scan kept, in source order: the number of each by its offset.
     *
     * @var array<int, int>
     */
    private array $numbers = [];

    /**
     * @var array<int, true> The `%%` the current scan cut a label at.
     */
    private array $cut = [];

    /**
     * The image openers whose bracket is open in the current scan.
     */
    private int $open = 0;

    /**
     * Whether an image opener with a kept `%%` behind it closes now, so that its image rests on its label.
     */
    private bool $closing = false;

    /**
     * The first `%%` the current scan kept that no image covers so far, or -1, and the last one kept in front of it, or -1.
     */
    private int $loose = -1;

    private int $keptInFront = -1;

    /**
     * How many of the open images opened in front of the loose one, and the first that opened behind it.
     */
    private int $covering = 0;

    private int $behind = PHP_INT_MAX;

    /**
     * From where on a kept `%%` may still stand in an image that the scan did not read to its end.
     */
    private int $openFrom = PHP_INT_MAX;

    /**
     * For a note that is read ahead of a scan: the `%%` that scan cut a label at, and whether it kept or cut any.
     *
     * @var array<int, true>
     */
    private array $cutBefore = [];

    private bool $settledBehind = true;

    private bool $isAhead = false;

    private ClosedLines $lines;

    /**
     * Once the content is read in parts: what the scans tell of the line starts outside every note.
     */
    private ?LineRecords $starts = null;

    /**
     * The last `%%` settled since the brackets of the notes were last read, or -1.
     */
    public int $settledNow = -1;

    /**
     * The last `%%` that the read took as a comment though it is not settled, or -1: another front may keep it.
     */
    public int $unsureTo = -1;

    public bool $inParts = false;

    /**
     * Whether a part may end inside a note that stays open.
     */
    public bool $partsInNotes = true;

    /**
     * The last `%%` that `hidesBrackets()` looked behind, and what it found: many labels may be cut at the same one.
     *
     * @var array{int, bool}
     */
    private array $hidden = [-1, false];

    /**
     * @param string $text
     * @param bool $shortcuts Whether a pair with no tail and no label may form an image (C2-I-072).
     */
    public function __construct(private readonly string $text, private readonly bool $shortcuts)
    {
        $this->lines = new ClosedLines();
    }

    public function startRead(): void
    {
        $this->caretFrom = PHP_INT_MAX;
        $this->kept = [];
        if (!$this->inParts) {
            $this->inLabels = [];
        }
        $this->unsureTo = -1;
    }

    /**
     * @param \MarkupCarve\Carve\Inline\ScanMark|null $mark Where the scan goes on from.
     */
    public function startScan(?ScanMark $mark): void
    {
        $this->passedComment = false;
        $this->open = $mark->openImages ?? 0;
        $this->keptInFront = $mark->lastKept ?? -1;
        $this->loose = -1;
        $this->openFrom = PHP_INT_MAX;
        $this->closing = false;
        $this->numbers = [];
        $this->cut = [];
        $this->lines = new ClosedLines();
        $this->starts?->startScan();
    }

    /**
     * What reads a note ahead of the scan: it takes each `%%` as the scan does, which learns nothing from it.
     */
    public function ahead(): self
    {
        $ahead = clone $this;
        $ahead->settledBehind = $this->settlesNext();
        $ahead->cutBefore = $this->cut;
        $ahead->kept = [];
        $ahead->inLabels = [];
        $ahead->numbers = [];
        $ahead->cut = [];
        $ahead->keptInFront = $this->lastKept();
        $ahead->lines = new ClosedLines();
        $ahead->starts = null;
        $ahead->isAhead = true;

        return $ahead;
    }

    /**
     * The image openers that are open in the scan.
     */
    public function openImages(): int
    {
        return $this->open;
    }

    /**
     * The last `%%` that the scan or one of a part in front kept, or -1.
     */
    public function lastKept(): int
    {
        return array_key_last($this->numbers) ?? $this->keptInFront;
    }

    /**
     * Whether an open image may still cover a `%%` that no image covers so far.
     */
    public function isUndecided(): bool
    {
        return $this->loose >= 0 && $this->covering > 0;
    }

    /**
     * Whether the first `%%` that no image covers is a comment whatever follows, since no image opener in front of it is
     * open. The images that opened behind it do not count.
     */
    public function settlesLoose(): bool
    {
        return $this->loose >= 0 && $this->covering === 0 && $this->texts === null;
    }

    /**
     * A line starts outside every note.
     */
    public function startLine(LineStart $line): void
    {
        $this->starts?->startLine($line);
    }

    /**
     * The last scan ended at an offset, and its notes are settled.
     *
     * @param int $end
     * @param int $peak
     * @param array<int, int> $formed
     */
    public function finishScan(int $end, int $peak, array $formed): void
    {
        if ($this->texts === null) {
            $this->starts?->finishScan($end, $end === strlen($this->text), $peak, $formed);
        }
    }

    /**
     * Whether an earlier scan tells that no image which is open at a line start forms over the first `%%` that no image
     * covers so far.
     */
    public function staysLoose(int $at): bool
    {
        $from = $this->texts === null ? $this->starts?->formsFrom($at) : null;
        if ($from === null || $from < $this->loose) {
            return false;
        }
        $this->openFrom = $from;

        return true;
    }

    /**
     * An image formed from its `!` to its closing bracket.
     */
    public function formImage(int $start, int $close): void
    {
        if ($this->loose < $start) {
            return;
        }
        // One in the label behind the alt text is not covered.
        $last = array_key_last($this->numbers) ?? -1;
        if ($last > $close) {
            $this->loosen($last);
        } else {
            $this->loose = -1;
        }
    }

    private function loosen(int $at): void
    {
        $this->loose = $at;
        $this->covering = $this->open;
        $this->behind = PHP_INT_MAX;
    }

    public function readInParts(): void
    {
        $this->inParts = true;
        $this->starts = new LineRecords();
        $this->startPart();
    }

    /**
     * Starts a part of the content with a bound of its own.
     */
    public function startPart(): void
    {
        $this->reads = 0;
        $this->spent = 0;
        $this->hasty = 0;
        $this->settledTo = -1;
        $this->texts = null;
        $this->textsNarrowed = false;
    }

    /**
     * The part ends at an offset. A `%%` behind it that cut a label in front of it is a comment there too.
     */
    public function endPart(int $end): void
    {
        foreach ($this->cut as $at => $_) {
            if ($at >= $end) {
                $this->comment($at);
            }
        }
        $this->startPart();
    }

    /**
     * Each `%%` of the settled part that no scan kept is a comment, also where a read of the whole content cannot tell.
     */
    public function settleRest(int $from, int $to): void
    {
        for ($at = strpos($this->text, '%%', $from); $at !== false && $at < $to; $at = strpos($this->text, '%%', $at + 2)) {
            if (!isset($this->kept[$at])) {
                $this->comment($at);
            }
        }
    }

    /**
     * Whether a settled comment stands in the part in front of an offset.
     */
    public function settledBefore(int $at): bool
    {
        return $this->passedComment || ($this->settledTo >= 0 && $this->settledTo < $at);
    }

    /**
     * Whether the part from one offset to another may not be read once more within its bound.
     */
    public function isLastRead(int $from, int $to): bool
    {
        return $this->reads + 1 >= self::EXACT_READS
            && $this->spent + 2 * $this->charge($from, $to) > self::FREE_BYTES;
    }

    /**
     * A caret pair stands in a note that is open. A reference whose brackets pair with each other either way changes nothing.
     */
    public function caretInNote(int $at): void
    {
        if ($at < $this->caretFrom && preg_match('/\G\[\^[\w-]+\](?![(\[{])/', $this->text, offset: $at) !== 1) {
            $this->caretFrom = $at;
        }
    }

    /**
     * The first scan of the read did not come to an offset, so the notes behind it may read a caret pair in another way.
     */
    public function doubtFrom(int $at): void
    {
        $this->caretFrom = min($this->caretFrom, $at);
    }

    /**
     * Every note so far closed in the first scan. Without an open `%%` in front, what they hold is settled.
     */
    public function leaveNotes(): void
    {
        if ($this->kept === [] && $this->cut === []) {
            $this->caretFrom = PHP_INT_MAX;
        }
    }

    public function closeNote(): void
    {
        $this->lines->closeNote();
    }

    public function openImage(int $start): void
    {
        if ($this->open === $this->covering) {
            $this->behind = $start;
        }
        $this->open++;
    }

    /**
     * The bracket of the image opener at an offset closes, whether an image forms or not.
     */
    public function closeImage(int $start): void
    {
        $this->open--;
        if ($this->open <= $this->covering) {
            $this->covering = $this->open;
            $this->behind = PHP_INT_MAX;
        }
        $this->closing = $this->lastKept() > $start;
    }

    /**
     * What is glued to the closed bracket was read.
     */
    public function closed(): void
    {
        $this->closing = false;
    }

    /**
     * A closing bracket leaves that many brackets open, or -1 where none was.
     */
    public function closeBracket(int $depth): void
    {
        $this->lines->close($depth);
        $this->starts?->close($depth);
    }

    public function endLine(int $end, int $brackets, int $delimiters): void
    {
        $this->lines->end($end, $brackets, $delimiters);
    }

    /**
     * Whether the `%%` at an offset, inside that many open brackets and delimiters, is text for now.
     */
    public function keeps(int $at, int $brackets, int $delimiters): bool
    {
        if (!$this->mayKeep($at)) {
            $this->forgetLinesAt($at);
            $this->forgetStartsAt($at);

            return false;
        }
        $this->keep($at, $brackets, $delimiters);

        return true;
    }

    /**
     * Whether the `%%` at an offset is text for now and cuts no label. One that is a comment in a label is one behind it.
     */
    public function keepsInLabel(int $at): bool
    {
        if ($this->mayKeep($at) || ($this->closing && $this->texts === null && !isset($this->comments[$at]))) {
            return true;
        }
        $this->forgetStartsAt($at);
        $this->cut[$at] = true;
        $this->starts?->cut($at);
        if (!isset($this->comments[$at])) {
            // The label may end on a later line.
            $this->lines->forget();
        }

        return false;
    }

    /**
     * Keeps the `%%` at an offset in a label that closes.
     */
    public function keepInLabel(int $at): void
    {
        $this->inLabels[$at] = true;
        $this->keep($at, 0, 0);
    }

    private function keep(int $at, int $brackets, int $delimiters): void
    {
        $number = $this->lines->keep($brackets, $delimiters);
        $this->numbers[$at] ??= $number;
        $this->kept[$at] = true;
        if ($this->loose < 0) {
            $this->loosen($at);
        }
    }

    private function mayKeep(int $at): bool
    {
        if ($this->texts !== null) {
            return isset($this->texts[$at]);
        }
        if (isset($this->comments[$at])) {
            $this->passedComment = true;

            return false;
        }
        if (isset($this->cut[$at]) || isset($this->cutBefore[$at])) {
            return false;
        }
        if ($at > $this->caretFrom) {
            return $this->open > 0 || $this->inBounds($at);
        }
        // What stands in front is settled without a caret pair in an open note and without another `%%`. So this one is
        // a comment for good where no image is open, or none can close behind it.
        if ($this->settlesNext() && ($this->open === 0 || $at > $this->lastImageClose())) {
            if (!$this->isAhead) {
                $this->comment($at);
                $this->passedComment = true;
            }

            return false;
        }

        return $this->open > 0;
    }

    /**
     * Whether no `%%` in front may still change how the next one reads.
     */
    private function settlesNext(): bool
    {
        return $this->kept === [] && $this->cut === [] && $this->settledBehind;
    }

    /**
     * The last `]` that may close an image, or -1.
     */
    private function lastImageClose(): int
    {
        return $this->lastImageClose ??= $this->shortcuts
            ? strrpos($this->text, ']') ?: -1
            : max(strrpos($this->text, '](') ?: -1, strrpos($this->text, '][') ?: -1);
    }

    private function inBounds(int $at): bool
    {
        if ($this->bounds === null) {
            $first = strpos($this->text, '![');
            $this->bounds = [$first === false ? strlen($this->text) : $first, strrpos($this->text, ']') ?: -1];
        }

        return $this->bounds[0] < $at && $at < $this->bounds[1];
    }

    /**
     * The `%%` at an offset is a comment since no image is open. One that is open once a line above is settled may keep
     * it, and then a closing bracket or an atom behind it changes what follows.
     */
    private function forgetLinesAt(int $at): void
    {
        if (!$this->lines->isEmpty() && !isset($this->comments[$at]) && $this->hidesBrackets($at)) {
            $this->lines->forget();
        }
    }

    /**
     * The `%%` at an offset is no text here, but may be behind another front that leaves an image open.
     */
    private function forgetStartsAt(int $at): void
    {
        if (isset($this->comments[$at])) {
            return;
        }
        $this->unsureTo = max($this->unsureTo, $at);
        $this->starts?->forgetScan();
    }

    /**
     * Whether a `]`, or the start of an atom or a label that may cross the line end, stands behind the `%%` on its line.
     */
    private function hidesBrackets(int $at): bool
    {
        if ($this->hidden[0] !== $at) {
            $this->hidden = [$at, preg_match('/\G(?:[^\n\]{`<\[]|\[(?!\^))*+[\]{`<\[]/', $this->text, offset: $at) === 1];
        }

        return $this->hidden[1];
    }

    /**
     * Whether a scan with every `%%` kept so far may have misread one.
     */
    public function isUnsettled(): bool
    {
        return $this->kept !== [];
    }

    /**
     * Settles the leftmost misread `%%` as a comment, along with the next ones where what follows does not depend on
     * it; returns whether the content needs another read.
     *
     * @param \MarkupCarve\Carve\Inline\Scanner $last The last scan of the read.
     */
    public function settle(Scanner $last): bool
    {
        $misread = $this->misread($last);
        if ($misread === []) {
            return false;
        }
        if ($this->texts !== null) {
            return $this->narrowTexts($misread[0]);
        }
        $exact = $this->hasty === 0 && !$this->isLastRead($last->from, $last->end);
        $this->reads++;
        $this->spent += $this->charge($last->from, $last->end);
        if ($exact) {
            $this->settleRun($misread, $last);
        } else {
            $this->hasty++;
            $this->settleAll($misread, $last->refusedFrom);
        }
        if ($this->hasty > self::HASTY_READS) {
            $this->texts = array_diff_key($this->kept, array_flip($misread));
        }

        return true;
    }

    /**
     * Behind the last read, where the `%%` that stood in images still do not all do: only those in front of the first
     * misread one stay text, then none. Returns whether the content needs another read.
     */
    private function narrowTexts(int $misread): bool
    {
        if ($this->texts === []) {
            return false;
        }
        $this->texts = $this->textsNarrowed
            ? [] : array_filter($this->texts ?? [], static fn (int $at): bool => $at < $misread, ARRAY_FILTER_USE_KEY);
        $this->textsNarrowed = true;

        return true;
    }

    /**
     * The space behind a `%%` is not counted: the writer adds one (C2-A-074), and what it wrote has to get as many
     * reads as the source had.
     */
    private function charge(int $from, int $to): int
    {
        $length = $to - $from;

        return $length - substr_count($this->text, '%% ', $from, $length);
    }

    /**
     * The `%%` the read kept outside every image of its last scan, in source order, without those that an image may cover
     * behind the end of the scan.
     *
     * @return list<int>
     */
    private function misread(Scanner $last): array
    {
        krsort($this->kept);
        $formed = $last->formed;
        $isOpen = $last->end < strlen($this->text) && $this->covering === 0;
        $from = $isOpen ? min($this->openFrom, $this->behind) : $this->openFrom;
        $outside = [];
        $outermost = PHP_INT_MAX;
        $close = end($formed);
        foreach ($this->kept as $at => $_) {
            for (; $close !== false && $close > $at; $close = prev($formed)) {
                $outermost = min($outermost, (int)key($formed));
            }
            if ($at < $outermost && $at < $from) {
                $outside[] = $at;
            }
        }

        return array_reverse($outside);
    }

    /**
     * Makes the leading ones comments, up to the first one that what follows depends on.
     *
     * @param list<int> $misread
     * @param \MarkupCarve\Carve\Inline\Scanner $last
     */
    private function settleRun(array $misread, Scanner $last): void
    {
        $room = $last->capTracking ? Tables::INLINE_DEPTH - $last->depthPeak - 1 : PHP_INT_MAX;
        $refuses = $room < 0;
        $lineEnd = -1;
        foreach ($misread as $at) {
            $this->settleAt($at);
            if ($at < $lineEnd) {
                continue;
            }
            if (isset($this->inLabels[$at])) {
                return;
            }
            $lineEnd = $this->textEnd($at);
            if ($lineEnd !== null) {
                continue;
            }
            $lineEnd = strpos($this->text, "\n", $at);
            $line = $lineEnd === false ? null : $this->closedLine($at, $lineEnd);
            // Where openers were text for want of room, one entry less lets another in.
            if ($line === null || ($refuses && $line->opens)) {
                return;
            }
            $room -= $line->reopened;
            if ($line->reopened > 0 && $room <= 0) {
                return;
            }
        }
    }

    /**
     * The line of the `%%` at an offset, where no later bracket reaches back into it and no note depends on it.
     */
    private function closedLine(int $at, int $end): ?ClosedLine
    {
        // One that only an earlier scan kept stands on no line of the last one.
        $number = $this->numbers[$at] ?? null;

        return $number === null || $this->caretFrom !== PHP_INT_MAX ? null : $this->lines->find($number, $end);
    }

    /**
     * The end of the line of the `%%` at an offset, where only percent signs and characters that start no token follow it.
     */
    private function textEnd(int $at): ?int
    {
        do {
            $at += strspn($this->text, '%', $at);
            $at += strcspn($this->text, Scanner::SPECIALS, $at);
            $next = $this->text[$at] ?? "\n";
        } while ($next === '%');

        return $next === "\n" ? $at : null;
    }

    /**
     * Makes each one a comment, but those that a comment in front of them may bring into an image: behind the first
     * bracket that met the depth cap (C2-I-118), or in a label that such a comment takes the opener of.
     *
     * @param list<int> $misread
     * @param int $refusedFrom
     */
    private function settleAll(array $misread, int $refusedFrom): void
    {
        $settled = array_filter($misread, static fn (int $at): bool => $at < $refusedFrom) ?: $misread;
        $free = array_filter($settled, fn (int $at): bool => !isset($this->inLabels[$at])) ?: $settled;
        $this->settleAt($settled[0]);
        foreach ($free as $at) {
            $this->settleAt($at);
        }
    }

    private function settleAt(int $at): void
    {
        $this->comment($at);
        $this->settledTo = max($this->settledTo, $at);
    }

    private function comment(int $at): void
    {
        $this->comments[$at] = true;
        $this->settledNow = max($this->settledNow, $at);
        $this->starts?->settle($at);
    }
}
