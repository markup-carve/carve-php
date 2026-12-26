<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

/**
 * C2-I-074 with C2-I-089: which images form depends on the notes, and which notes close on the comments. So the notes
 * settle in each read of the content, and the content is read again until every `%%` left as text stands in an image.
 *
 * Where the `%%` take more reads than the bound of the content allows, it is read on in parts, so that the bound of one
 * part does not depend on what stands in front of it. What is settled by then stays.
 *
 * @internal
 */
final class ImageNotePasses
{
    /**
     * The scans may read each byte of a part this often. What a part takes beyond that, where an opener looks far ahead
     * for its closer and then ends near, comes out of an allowance of the content: this many bytes and this many times
     * its length. Once it is used up, the rest of the content is one part.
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
     * The notes of the content may be read on their own for this many bytes and this many times its length.
     *
     * @var int
     */
    private const FREE_OWN = 1 << 16;

    /**
     * @var int
     */
    private const READS_OWN = 8;

    /**
     * Shared by the scans of a content that is read more than once.
     */
    private ?ScanMemo $memo = null;

    private ?ReadBudget $ownReads = null;

    /**
     * What the scans of the parts tell of the brackets of the content.
     */
    private NoteRecord $record;

    /**
     * The bytes the scans of the parts read.
     */
    private int $read = 0;

    /**
     * The passes of the last read that needed some.
     */
    private ?NotePasses $passes = null;

    /**
     * The carets of the notes that are text and that a part ended in.
     *
     * @var array<int>
     */
    private array $endedIn = [];

    public function __construct(
        private readonly Content $content,
        private readonly InlineContext $ctx,
        private readonly int $depth,
        private readonly int $mode,
        private readonly ?InlineCloser $closer = null,
    ) {
        $this->record = new NoteRecord();
    }

    /**
     * The scanner that read the content, with the items of its delimiter pass (C2-I-007).
     *
     * @return array{\MarkupCarve\Carve\Inline\Scanner, array<int, array<mixed>>}
     */
    public function scan(): array
    {
        $altImages = $this->ctx->altImages($this->content->t);
        $parts = $altImages !== null;
        if ($parts) {
            $this->memo = new ScanMemo();
        }
        for (;;) {
            [$scanner, $tokens] = $this->read($altImages, null, PHP_INT_MAX);
            if ($this->closesAny($scanner)) {
                // What the parts settled inside the note does not hold, so no part ends in a note from now on.
                $altImages = $this->startOver();
                $parts = true;

                continue;
            }
            if ($altImages === null || !$altImages->isUnsettled()) {
                break;
            }
            if ($parts && $this->exceedsReads($scanner, $altImages)) {
                // One last read builds the tokens with every comment of the parts in place.
                $parts = false;
                $this->readParts($altImages);
                $altImages->startPart();
            } elseif (!$altImages->settle($scanner)) {
                break;
            }
        }
        if (!$scanner->delims && !$scanner->images) {
            // The delimiter pass would return the list as it is.
            return [$scanner, $tokens->list];
        }

        // Handed over whole: `Delimiters::run()` frees each token as it reads it only while no list here holds it.
        return [$scanner, Delimiters::run($scanner, array_splice($tokens->list, 0), $this->depth)];
    }

    /**
     * Whether a note that a part ended in closes after all, since a `%%` behind it was settled.
     */
    private function closesAny(Scanner $scanner): bool
    {
        $notes = $this->endedIn;
        $this->endedIn = [];
        foreach ($notes as $start) {
            $wasClosed = $this->passes?->texts->has($start) && !$this->passes->texts->neverClosed($start);
            if ($wasClosed || ($scanner->noteStates[$start] ?? -1) >= 0) {
                return true;
            }
        }

        return false;
    }

    private function startOver(): ?AltImages
    {
        $this->memo = new ScanMemo();
        $this->ownReads = null;
        $this->record = new NoteRecord();
        $altImages = $this->ctx->altImages($this->content->t);
        if ($altImages !== null) {
            $altImages->partsInNotes = false;
        }

        return $altImages;
    }

    /**
     * Whether the whole read was the last one within the bound and left `%%` to settle. A comment takes the rest of a
     * cell, so nothing behind it is left to settle.
     */
    private function exceedsReads(Scanner $scanner, AltImages $altImages): bool
    {
        return !$scanner->cell && $altImages->isLastRead(0, $scanner->n);
    }

    /**
     * Settles the content part by part.
     */
    private function readParts(AltImages $altImages): void
    {
        $altImages->readInParts();
        $n = strlen($this->content->t);
        $goal = 0;
        $ahead = new ReadBudget(self::FREE_AHEAD, self::READS_AHEAD, $n);
        $mark = new ScanMark();
        while ($mark->at < $n) {
            $before = $this->read;
            $next = $this->settlePart($altImages, $mark, $goal);
            if ($next->textNoteFloors !== [] && $next->at < $n) {
                array_push($this->endedIn, ...$this->passes?->texts->unclosed() ?? []);
            }
            // Behind a note that may close after all, each `%%` has to show that once more.
            if ($this->endedIn === []) {
                $altImages->settleRest($mark->at, $next->at);
            }
            $altImages->endPart($next->at);
            $ahead->spend(max(0, $this->read - $before - self::READS_OF_PART * ($next->at - $mark->at)));
            if ($ahead->isSpent()) {
                $goal = $n;
            }
            $mark = $next;
        }
    }

    /**
     * Reads the part from a mark on until its `%%` are settled, and returns its end.
     */
    private function settlePart(AltImages $altImages, ScanMark $mark, int $goal): ScanMark
    {
        do {
            [$scanner] = $this->read($altImages, $mark, $goal);
        } while ($altImages->isUnsettled() && $altImages->settle($scanner));

        return $scanner->mark ?? new ScanMark($scanner->end);
    }

    /**
     * Reads the content, or the part of it from a mark on and at least to the goal, and settles its notes. Returns the
     * scanner and its tokens.
     *
     * @return array{\MarkupCarve\Carve\Inline\Scanner, \MarkupCarve\Carve\Inline\TokenList}
     */
    private function read(?AltImages $altImages, ?ScanMark $mark, int $goal): array
    {
        $this->startRead($altImages);
        $scanner = $this->scanner($altImages, $mark, $goal);
        $tokens = new TokenList($scanner->scan());
        $this->countRead($scanner);
        if ($mark !== null && $scanner->end === $scanner->n && $scanner->reading !== null) {
            $this->record->finish($scanner->reading);
        }
        if (!$this->hasOpenNote($scanner)) {
            $altImages?->finishScan($scanner->end, $scanner->depthPeak, $scanner->formed);

            return [$scanner, $tokens];
        }
        // The later scans read the part that the first one found.
        $this->startRead($altImages);
        $this->ownReads ??= new ReadBudget(self::FREE_OWN, self::READS_OWN, $scanner->n);
        $this->passes = $passes = new NotePasses($this->ownReads, $this->record);
        $last = null;
        $settled = $passes->run(function (int $end) use ($altImages, $mark, &$last): Scanner {
            $this->countRead($last);

            return $last = $this->scanner($altImages, $mark, $end);
        }, $scanner->end);
        $this->countRead($last);
        if ($settled === null) {
            // Most often a note is left open there, and the part takes the rest of the content.
            return $this->read($altImages, $mark, PHP_INT_MAX);
        }
        if ($passes->isSettled) {
            $altImages?->finishScan($settled[0]->end, $settled[0]->depthPeak, $settled[0]->formed);
        }

        return $settled;
    }

    private function countRead(?Scanner $scanner): void
    {
        $this->read += $scanner === null ? 0 : $scanner->end - $scanner->from;
    }

    /**
     * What stands behind the last `%%` that was settled, or that a scan was not sure of, reads as it did.
     */
    private function startRead(?AltImages $altImages): void
    {
        if ($altImages?->inParts) {
            $this->record->holdBehind(max($altImages->settledNow, $altImages->unsureTo));
            $altImages->settledNow = -1;
        } else {
            $this->record = new NoteRecord();
        }
        $altImages?->startRead();
    }

    private function hasOpenNote(Scanner $scanner): bool
    {
        return $scanner->noteUnclosed || ($scanner->capHit && $scanner->caretInNote);
    }

    private function scanner(?AltImages $altImages, ?ScanMark $mark, int $goal): Scanner
    {
        $scanner = (new Scanner($this->content, $this->ctx, $this->depth, $this->mode, $altImages, $this->memo))
            ->withCloser($this->closer);

        return $mark === null ? $scanner : $scanner->withPart($mark, $goal, $this->record);
    }
}
