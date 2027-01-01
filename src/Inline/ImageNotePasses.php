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
     * The bytes the scans of the parts read.
     */
    private int $read = 0;

    public function __construct(
        private readonly Content $content,
        private readonly InlineContext $ctx,
        private readonly int $depth,
        private readonly int $mode,
        private readonly ?InlineCloser $closer = null,
    ) {
    }

    /**
     * The scanner that read the content, with the items of its delimiter pass (C2-I-007).
     *
     * @return array{\MarkupCarve\Carve\Inline\Scanner, array<int, array<mixed>>}
     */
    public function scan(): array
    {
        $altImages = $this->ctx->altImages($this->content->t);
        if ($altImages !== null) {
            // A comment takes the rest of a cell, so there are no parts to read (C2-B-223).
            $altImages->mayGuess = ($this->mode & Scanner::CELL) !== 0 || $this->ctx->inCell;
        }
        [$scanner, $tokens] = $this->scanContent($altImages);
        if ($altImages?->stopped) {
            $last = $this->readInNotes();
            [$scanner, $tokens] = $last === null
                ? $this->startOver() : [$last->scanner, $last->tokens];
        }
        if (!$scanner->delims && !$scanner->images) {
            // The delimiter pass would return the list as it is.
            return [$scanner, $tokens->list];
        }

        // Handed over whole: `Delimiters::run()` frees each token as it reads it only while no list here holds it.
        return [$scanner, Delimiters::run($scanner, array_splice($tokens->list, 0), $this->depth)];
    }

    /**
     * Reads the content in parts that may end in notes which stay open, or null where that would take a guess too.
     */
    private function readInNotes(): ?NoteScan
    {
        $text = $this->content->t;
        $scanners = new NoteScanners(
            $this->content,
            $this->ctx,
            $this->depth,
            $this->mode,
            $this->closer,
            new NoteImages($text, $this->ctx->linkKeys !== []),
            new NoteRecord($text),
        );

        return (new NoteParts($scanners, $text))->read();
    }

    /**
     * Reads the content from its start on, with a guess.
     *
     * @return array{\MarkupCarve\Carve\Inline\Scanner, \MarkupCarve\Carve\Inline\TokenList}
     */
    private function startOver(): array
    {
        $this->ownReads = null;
        $this->read = 0;

        return $this->scanContent($this->ctx->altImages($this->content->t));
    }

    /**
     * Reads the content in parts outside every note, and stops where it would take a guess that it may not take.
     *
     * @return array{\MarkupCarve\Carve\Inline\Scanner, \MarkupCarve\Carve\Inline\TokenList}
     */
    private function scanContent(?AltImages $altImages): array
    {
        $parts = $altImages !== null;
        if ($parts) {
            $this->memo = new ScanMemo();
        }
        for (;;) {
            [$scanner, $tokens] = $this->read($altImages, null, PHP_INT_MAX);
            if ($altImages === null || !$altImages->isUnsettled()) {
                break;
            }
            if ($parts && $this->exceedsReads($scanner, $altImages)) {
                // One last read builds the tokens with every comment of the parts in place.
                $parts = false;
                $this->readParts($altImages);
                if ($altImages->stopped) {
                    break;
                }
                $altImages->startPart();
            } elseif (!$altImages->settle($scanner)) {
                break;
            }
        }

        return [$scanner, $tokens];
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
            $altImages->endPart($next->at);
            $ahead->spend(max(0, $this->read - $before - self::READS_OF_PART * ($next->at - $mark->at)));
            if ($ahead->isSpent()) {
                $goal = $n;
                $altImages->stopped = !$altImages->mayGuess;
            }
            if ($altImages->stopped) {
                return;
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
        $altImages?->startRead();
        $scanner = $this->scanner($altImages, $mark, $goal);
        $tokens = new TokenList($scanner->scan());
        $this->read += $scanner->end - $scanner->from;
        if (!$this->hasOpenNote($scanner)) {
            return [$scanner, $tokens];
        }
        // The later scans read the part that the first one found.
        $end = $scanner->end;
        $altImages?->startRead();
        $this->ownReads ??= new ReadBudget(self::FREE_OWN, self::READS_OWN, $scanner->n);
        $settled = (new NotePasses($this->ownReads))->run(function () use ($altImages, $mark, $end): Scanner {
            $this->read += $end - ($mark->at ?? 0);

            return $this->scanner($altImages, $mark, $end);
        }, $end);
        if ($settled === null) {
            // Most often a note is left open there, and the part takes the rest of the content.
            return $this->read($altImages, $mark, PHP_INT_MAX);
        }

        return $settled;
    }

    private function hasOpenNote(Scanner $scanner): bool
    {
        return $scanner->noteUnclosed || $scanner->caretPairDiffers || ($scanner->capHit && $scanner->caretInNote);
    }

    private function scanner(?AltImages $altImages, ?ScanMark $mark, int $goal): Scanner
    {
        $scanner = (new Scanner($this->content, $this->ctx, $this->depth, $this->mode, $altImages, $this->memo))
            ->withCloser($this->closer);

        return $mark === null ? $scanner : $scanner->withPart($mark, $goal);
    }
}
