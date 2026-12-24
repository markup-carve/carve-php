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
     * Shared by the scans of a content that is read more than once.
     */
    private ?ScanMemo $memo = null;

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
        $parts = $altImages !== null;
        if ($parts) {
            $this->memo = new ScanMemo();
        }
        for (;;) {
            [$scanner, $tokens, $notesSettled] = $this->read($altImages);
            if ($altImages === null || !$altImages->isUnsettled()) {
                break;
            }
            if ($parts && $this->exceedsReads($scanner, $altImages)) {
                // One last read builds the tokens with every comment of the parts in place.
                $parts = false;
                $this->readParts($altImages);
                $altImages->startPart();
            } elseif (!$altImages->settle($scanner, $notesSettled)) {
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
        $altImages->startPart();
        $n = strlen($this->content->t);
        $goal = 0;
        $ahead = self::FREE_AHEAD + self::READS_AHEAD * $n;
        for ($from = 0; $from < $n; $from = $to) {
            $before = $this->read;
            $to = $this->settlePart($altImages, $from, $goal);
            $altImages->endPart($to);
            $ahead -= max(0, $this->read - $before - self::READS_OF_PART * ($to - $from));
            if ($ahead < 0) {
                $goal = $n;
            }
        }
    }

    /**
     * Reads the part from an offset on until its `%%` are settled, and returns its end.
     */
    private function settlePart(AltImages $altImages, int $from, int $goal): int
    {
        do {
            [$scanner, , $notesSettled] = $this->readPart($altImages, $from, $goal);
        } while ($altImages->isUnsettled() && $altImages->settle($scanner, $notesSettled));

        return $scanner->end;
    }

    /**
     * Reads the part from an offset on, at least to the goal. Where a later scan ran past the first one, most often a
     * note is left open, and the part takes the rest of the content.
     *
     * @return array{\MarkupCarve\Carve\Inline\Scanner, \MarkupCarve\Carve\Inline\TokenList, bool}
     */
    private function readPart(AltImages $altImages, int $from, int $goal): array
    {
        $read = $this->read($altImages, [$from, $goal]);

        return $read[0]->end === $read[3] ? $read : $this->read($altImages, [$from, PHP_INT_MAX]);
    }

    /**
     * Reads the content, or the part of it given, and settles its notes. Behind the scanner and its tokens: whether
     * the notes settled, and where the first scan ended.
     *
     * @param \MarkupCarve\Carve\Inline\AltImages|null $altImages
     * @param array{int, int} $part
     *
     * @return array{\MarkupCarve\Carve\Inline\Scanner, \MarkupCarve\Carve\Inline\TokenList, bool, int}
     */
    private function read(?AltImages $altImages, array $part = [0, PHP_INT_MAX]): array
    {
        $altImages?->startRead();
        $scanner = $this->scanner($altImages, $part)->withCloser($this->closer);
        $tokens = new TokenList($scanner->scan());
        $end = $scanner->end;
        $this->read += $end - $part[0];
        if (!$this->hasOpenNote($scanner)) {
            return [$scanner, $tokens, true, $end];
        }
        // The later scans read the part that the first one found.
        $part = [$part[0], $end];
        $altImages?->startRead();
        $open = $this->openScan($altImages, $part);
        $passes = (new NotePasses($this->content, $this->ctx, $this->depth, $this->mode, $open, $altImages, $this->memo, $part))
            ->run();
        $scanner = $this->planned($passes, $scanner, $altImages, $part);
        $tokens = new TokenList($scanner->scan());
        $last = max($open->end, $passes->end, $scanner->end);
        $this->read += $open->end + $passes->read + $scanner->end - 2 * $part[0];

        return [$scanner, $tokens, $passes->settled, $last === $end ? $end : -1];
    }

    private function hasOpenNote(Scanner $scanner): bool
    {
        return $scanner->noteUnclosed || ($scanner->capHit && $scanner->caretInNote);
    }

    /**
     * @param \MarkupCarve\Carve\Inline\AltImages|null $altImages
     * @param array{int, int} $part
     */
    private function scanner(?AltImages $altImages, array $part): Scanner
    {
        return (new Scanner($this->content, $this->ctx, $this->depth, $this->mode, $altImages, $this->memo))
            ->withPart(...$part);
    }

    /**
     * Behind the first `^[` left open the first scan reads every caret pair as ordinary, so it holds the note-reading
     * close of each `^[` there; one scan with every caret pair open adds where each would close.
     *
     * @param \MarkupCarve\Carve\Inline\AltImages|null $altImages
     * @param array{int, int} $part
     */
    private function openScan(?AltImages $altImages, array $part): Scanner
    {
        $open = $this->scanner($altImages, $part)->withCaretsOpen();
        $open->scan();

        return $open;
    }

    /**
     * The scanner that reads by what the passes settled.
     *
     * @param \MarkupCarve\Carve\Inline\NotePasses $passes
     * @param \MarkupCarve\Carve\Inline\Scanner $first
     * @param \MarkupCarve\Carve\Inline\AltImages|null $altImages
     * @param array{int, int} $part
     */
    private function planned(NotePasses $passes, Scanner $first, ?AltImages $altImages, array $part): Scanner
    {
        $scanner = $this->scanner($altImages, $part)->withCloser($this->closer);
        if (!$passes->settled) {
            // The passes did not settle within their bound: the last one's reading stands.
            return $scanner->withCandidates($passes->lastCandidates, $passes->lastTextNotes);
        }
        if ($altImages !== null) {
            // A `%%` may read in another way in the first scan, so its closes are no plan.
            return $scanner->withCandidates($passes->candidates, $passes->textNotes);
        }
        $capped = $first->capHit;

        return $scanner->withNotePlan(
            // Past the cap the passes settled which notes close; the capped closes would add others.
            $capped ? [] : $first->caretCloses,
            $passes->open->caretCloses,
            $first->caretRefCloses,
            $capped ? $passes->textNotes : $passes->closedTextNotes(),
            $passes->candidates,
        );
    }
}
