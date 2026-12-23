<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

/**
 * C2-I-074 with C2-I-089: a `%%` stays alt source only inside an image that forms, and which notes close depends on
 * how it reads, so the images and the notes narrow in the same passes.
 *
 * @internal
 */
final class ImageNotePasses
{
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
        if (str_contains($this->content->t, '%%')) {
            $settled = [];
            $read = $this->readExactly($settled) ?? $this->narrow(new AltReading(settled: $settled, undecided: true));
        } else {
            $read = $this->narrow(null);
        }
        [$scanner, $tokens] = $read;
        if (!$scanner->delims && !$scanner->images) {
            // The delimiter pass would return the list as it is.
            return [$scanner, $tokens->list];
        }

        // Handed over whole: `Delimiters::run()` frees each token as it reads it only while no list here holds it.
        return [$scanner, Delimiters::run($scanner, array_splice($tokens->list, 0), $this->depth)];
    }

    /**
     * C2-I-074: an image forms when its `%%` is read as text and the notes have settled. Up to the first `%%` kept
     * where no image formed the read is right, so the openers `UnformedOpeners` finds form none, and the notes settle
     * again from the start. Null where that takes too many passes.
     *
     * @param array<int, true> $settled Takes the images that end where the read is right.
     *
     * @return array{\MarkupCarve\Carve\Inline\Scanner, \MarkupCarve\Carve\Inline\TokenList}|null
     */
    private function readExactly(array &$settled): ?array
    {
        $refused = [];
        $comments = [];
        for ($pass = 0; $pass <= NotePasses::MAX_PASSES; $pass++) {
            $alts = new AltReading($refused);
            $scanner = $this->scanner($alts)->withCloser($this->closer);
            $tokens = new TokenList($scanner->scan());
            $notesSettled = true;
            $seen = $scanner->altPercents !== null;
            if ($this->hasOpenNote($scanner)) {
                // The open scan reads the caret pairs of a note otherwise and may close an image of this scan early.
                $alts = $alts->withText($this->withoutComments($scanner, $comments));
                $open = $this->openScan($alts);
                $passes = $this->notePasses($open, $alts);
                $notesSettled = $passes->settled;
                $seen = $seen || $passes->percentSeen;
                $scanner = $this->planned($passes, $scanner, $open);
                $tokens = new TokenList($scanner->scan());
            }
            if (!$seen) {
                return [$scanner, $tokens];
            }
            if (!$notesSettled) {
                return null;
            }
            // A refused opener that closes once a `%%` is a comment has no alt text that keeps one.
            $formed = array_diff_key($scanner->formed, $refused);
            $misread = $scanner->altPercents?->firstMisread($formed);
            if ($misread === null) {
                return [$scanner, $tokens];
            }
            $comments[] = $misread;
            $refused += (new UnformedOpeners($this->content->t, $scanner, $misread))->offsets($formed);
            $settled = array_fill_keys(array_keys(array_filter($formed, static fn (int $close): bool => $close < $misread)), true);
        }

        return null;
    }

    /**
     * Narrows the images and the notes in the same passes; without a `%%` only the notes.
     *
     * @return array{\MarkupCarve\Carve\Inline\Scanner, \MarkupCarve\Carve\Inline\TokenList}
     */
    private function narrow(?AltReading $alts): array
    {
        $scanner = $this->scanner($alts)->withCloser($this->closer);
        $tokens = new TokenList($scanner->scan());
        $openNote = $this->hasOpenNote($scanner);
        if (!$openNote && $scanner->altPercents?->firstMisread($scanner->formed) === null) {
            return [$scanner, $tokens];
        }
        $open = $this->openScan($alts);
        $scanner = $this->planned($this->notePasses($open, $alts, !$openNote), $scanner, $open);

        return [$scanner, new TokenList($scanner->scan())];
    }

    /**
     * The images of a scan, by their `!`, but none that holds a `%%` known to be a comment.
     *
     * @param \MarkupCarve\Carve\Inline\Scanner $scanner
     * @param array<int> $comments
     *
     * @return array<int, int>
     */
    private function withoutComments(Scanner $scanner, array $comments): array
    {
        if ($scanner->altPercents === null) {
            return [];
        }
        $images = $scanner->formed;
        foreach ($comments as $at) {
            $images = array_filter(
                $images,
                static fn (int $close, int $start): bool => $at < $start || $at > $close,
                ARRAY_FILTER_USE_BOTH,
            );
        }

        return $images;
    }

    private function hasOpenNote(Scanner $scanner): bool
    {
        return $scanner->noteUnclosed || ($scanner->capHit && $scanner->caretInNote);
    }

    private function scanner(?AltReading $alts): Scanner
    {
        return new Scanner($this->content, $this->ctx, $this->depth, $this->mode, $alts);
    }

    /**
     * Behind the first `^[` left open the first scan reads every caret pair as ordinary, so it holds the note-reading
     * close of each `^[` there; one scan with every caret pair open adds where each would close.
     */
    private function openScan(?AltReading $alts): Scanner
    {
        $open = $this->scanner($alts)->withCaretsOpen();
        $open->scan();

        return $open;
    }

    private function notePasses(Scanner $open, ?AltReading $alts, bool $percentInImage = false): NotePasses
    {
        return (new NotePasses($this->content, $this->ctx, $this->depth, $this->mode, $open, $alts, $percentInImage))->run();
    }

    /**
     * The scanner that reads by what the passes settled.
     *
     * @param \MarkupCarve\Carve\Inline\NotePasses $passes
     * @param \MarkupCarve\Carve\Inline\Scanner $first The first scan.
     * @param \MarkupCarve\Carve\Inline\Scanner $open The scan with every caret pair open.
     */
    private function planned(NotePasses $passes, Scanner $first, Scanner $open): Scanner
    {
        if (!$passes->settled) {
            // The passes did not settle within their bound: the last one's reading stands.
            return $this->scanner($passes->lastAlts)
                ->withCloser($this->closer)
                ->withCandidates($passes->lastCandidates, $passes->lastTextNotes);
        }
        $alts = $passes->alts();
        if ($passes->images !== null) {
            // The plan reads the closes of the two scans as they read with the narrowed images.
            $first = $this->scanner($alts);
            $first->scan();
            $open = $this->openScan($alts);
        }
        $capped = $first->capHit;

        return $this->scanner($alts)->withCloser($this->closer)->withNotePlan(
            // Past the cap the passes settled which notes close; the capped closes would add others.
            $capped ? [] : $first->caretCloses,
            $open->caretCloses,
            $first->caretRefCloses,
            $capped ? $passes->textNotes : $passes->closedTextNotes(),
            $passes->candidates,
        );
    }
}
