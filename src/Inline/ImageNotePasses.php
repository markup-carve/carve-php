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
            $alts = new AltReading($refused, comments: $comments);
            $scanner = $this->scanner($alts)->withCloser($this->closer);
            $tokens = new TokenList($scanner->scan());
            $notesSettled = true;
            $kept = [];
            $seen = $scanner->altPercents !== null;
            if ($this->hasOpenNote($scanner)) {
                $passes = $this->settleNotes($alts);
                $notesSettled = $passes->settled;
                $kept = $passes->kept;
                $seen = $seen || $passes->percentSeen;
                $scanner = $this->planned($passes, $scanner, $alts);
                $tokens = new TokenList($scanner->scan());
            }
            if (!$seen) {
                return [$scanner, $tokens];
            }
            $formed = $scanner->altPercents?->images($scanner->formed) ?? $scanner->formed;
            $misread = (new TextNoteSpans($formed))->firstOutside(array_keys($kept + ($scanner->altPercents->kept ?? [])));
            if ($misread === null) {
                return [$scanner, $tokens];
            }
            $comments[$misread] = true;
            $refused += (new UnformedOpeners($this->content->t, $scanner, $misread))->offsets($formed);
            $settled = array_fill_keys(array_keys(array_filter($formed, static fn (int $close): bool => $close < $misread)), true);
            if (!$notesSettled) {
                return null;
            }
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
        if (!$openNote && $this->isRight($scanner)) {
            return [$scanner, $tokens];
        }
        $passes = new NotePasses($this->content, $this->ctx, $this->depth, $this->mode, $this->openScan($alts), $alts, !$openNote);
        $scanner = $this->planned($passes->run(false), $scanner, $alts);

        return [$scanner, new TokenList($scanner->scan())];
    }

    /**
     * Whether each `%%` a scan kept stands in an image that formed.
     */
    private function isRight(Scanner $scanner): bool
    {
        $kept = $scanner->altPercents->kept ?? [];

        return $kept === [] || (new TextNoteSpans($scanner->formed))->firstOutside(array_keys($kept)) === null;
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

    /**
     * C2-I-074 with C2-I-089: a `%%` in an image is text in every scan that settles the notes. One restart bounds the
     * scans where each shows another such `%%`.
     */
    private function settleNotes(AltReading $alts): NotePasses
    {
        $passes = $this->notePasses($alts)->run(true);
        if (!$passes->restarts) {
            return $passes;
        }
        $restarted = $this->notePasses($passes->alts() ?? $alts)->run(false);
        $restarted->kept += $passes->kept;

        return $restarted;
    }

    private function notePasses(AltReading $alts): NotePasses
    {
        $open = $this->openScan($alts);

        return new NotePasses($this->content, $this->ctx, $this->depth, $this->mode, $open, $alts->withTextOf($open));
    }

    /**
     * The scanner that reads by what the passes settled.
     *
     * @param \MarkupCarve\Carve\Inline\NotePasses $passes
     * @param \MarkupCarve\Carve\Inline\Scanner $first The first scan.
     * @param \MarkupCarve\Carve\Inline\AltReading|null $firstAlts How the first scan read a `%%`.
     */
    private function planned(NotePasses $passes, Scanner $first, ?AltReading $firstAlts): Scanner
    {
        if (!$passes->settled) {
            // The passes did not settle within their bound: the last one's reading stands.
            return $this->scanner($passes->lastAlts)
                ->withCloser($this->closer)
                ->withCandidates($passes->lastCandidates, $passes->lastTextNotes);
        }
        $alts = $passes->alts();
        if ($alts !== $firstAlts) {
            // The first two scans read some `%%` as a comment, so their closes are no plan; the notes the passes settled are.
            return $this->scanner($alts)
                ->withCloser($this->closer)
                ->withCandidates($passes->candidates, $passes->textNotes);
        }
        $capped = $first->capHit;

        return $this->scanner($alts)->withCloser($this->closer)->withNotePlan(
            // Past the cap the passes settled which notes close; the capped closes would add others.
            $capped ? [] : $first->caretCloses,
            $passes->open->caretCloses,
            $first->caretRefCloses,
            $capped ? $passes->textNotes : $passes->closedTextNotes(),
            $passes->candidates,
        );
    }
}
