<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

/**
 * C2-I-074 with C2-I-089: which images form depends on the notes, and which notes close on the comments. So the notes
 * settle in each read of the content, and the content is read again until every `%%` left as text stands in an image.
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
        $altImages = $this->ctx->altImages($this->content->t);
        do {
            [$scanner, $tokens, $notesSettled] = $this->read($altImages);
        } while ($altImages?->isUnsettled() && $altImages->settle($scanner, $notesSettled));
        if (!$scanner->delims && !$scanner->images) {
            // The delimiter pass would return the list as it is.
            return [$scanner, $tokens->list];
        }

        // Handed over whole: `Delimiters::run()` frees each token as it reads it only while no list here holds it.
        return [$scanner, Delimiters::run($scanner, array_splice($tokens->list, 0), $this->depth)];
    }

    /**
     * Reads the content and settles its notes; the last entry tells whether they settled.
     *
     * @return array{\MarkupCarve\Carve\Inline\Scanner, \MarkupCarve\Carve\Inline\TokenList, bool}
     */
    private function read(?AltImages $altImages): array
    {
        $altImages?->startRead();
        $scanner = $this->scanner($altImages)->withCloser($this->closer);
        $tokens = new TokenList($scanner->scan());
        if (!$this->hasOpenNote($scanner)) {
            return [$scanner, $tokens, true];
        }
        $altImages?->startRead();
        $open = $this->openScan($altImages);
        $passes = (new NotePasses($this->content, $this->ctx, $this->depth, $this->mode, $open, $altImages))->run();
        $scanner = $this->planned($passes, $scanner, $altImages);

        return [$scanner, new TokenList($scanner->scan()), $passes->settled];
    }

    private function hasOpenNote(Scanner $scanner): bool
    {
        return $scanner->noteUnclosed || ($scanner->capHit && $scanner->caretInNote);
    }

    private function scanner(?AltImages $altImages): Scanner
    {
        return new Scanner($this->content, $this->ctx, $this->depth, $this->mode, $altImages);
    }

    /**
     * Behind the first `^[` left open the first scan reads every caret pair as ordinary, so it holds the note-reading
     * close of each `^[` there; one scan with every caret pair open adds where each would close.
     */
    private function openScan(?AltImages $altImages): Scanner
    {
        $open = $this->scanner($altImages)->withCaretsOpen();
        $open->scan();

        return $open;
    }

    /**
     * The scanner that reads by what the passes settled.
     */
    private function planned(NotePasses $passes, Scanner $first, ?AltImages $altImages): Scanner
    {
        $scanner = $this->scanner($altImages)->withCloser($this->closer);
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
