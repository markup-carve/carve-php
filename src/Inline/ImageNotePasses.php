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
        $scanner = (new Scanner($this->content, $this->ctx, $this->depth, $this->mode))->withCloser($this->closer);
        $tokens = $scanner->scan();
        if ($scanner->noteUnclosed || ($scanner->capHit && $scanner->caretInNote)) {
            $scanner = $this->readNotes($scanner, false);
            $tokens = $scanner->scan();
        } elseif ($scanner->percentInImage && $scanner->percentOutsideFormed()) {
            $scanner = $this->readNotes($scanner, true);
            $tokens = $scanner->scan();
        }
        if (!$scanner->delims && !$scanner->images) {
            // The delimiter pass would return the list as it is.
            return [$scanner, $tokens];
        }

        // Handed over whole: `Delimiters::run()` frees each token as it reads it only while no list here holds it.
        return [$scanner, Delimiters::run($scanner, array_splice($tokens, 0), $this->depth)];
    }

    /**
     * Settles the notes and the images behind `$first`, the first scan; returns the scanner that reads by them.
     *
     * @param \MarkupCarve\Carve\Inline\Scanner $first
     * @param bool $percentInImage Whether a `%%` the first scan read as alt source stands outside every image it formed.
     *
     * @return \MarkupCarve\Carve\Inline\Scanner
     */
    private function readNotes(Scanner $first, bool $percentInImage): Scanner
    {
        // Behind the first `^[` left open the scan read every caret pair as ordinary, so it holds the note-reading
        // close of each `^[` there; one scan with every caret pair open adds where each would close.
        $open = (new Scanner($this->content, $this->ctx, $this->depth, $this->mode))->withCaretsOpen();
        $open->scan();
        $passes = (new NotePasses($this->content, $this->ctx, $this->depth, $this->mode, $open, $percentInImage))
            ->run();
        if (!$passes->settled) {
            // The passes did not settle within their bound: the last one's reading stands.
            return (new Scanner($this->content, $this->ctx, $this->depth, $this->mode, $passes->lastImages))
                ->withCloser($this->closer)
                ->withCandidates($passes->lastCandidates, $passes->lastTextNotes);
        }
        $images = $passes->images;
        if ($images !== null) {
            // The plan reads the closes of the two scans as they read with the narrowed images.
            $first = new Scanner($this->content, $this->ctx, $this->depth, $this->mode, $images);
            $first->scan();
            $open = (new Scanner($this->content, $this->ctx, $this->depth, $this->mode, $images))->withCaretsOpen();
            $open->scan();
        }
        $capped = $first->capHit;

        return (new Scanner($this->content, $this->ctx, $this->depth, $this->mode, $images))->withCloser($this->closer)->withNotePlan(
            // Past the cap the passes settled which notes close; the capped closes would add others.
            $capped ? [] : $first->caretCloses,
            $open->caretCloses,
            $first->caretRefCloses,
            $capped ? $passes->textNotes : $passes->closedTextNotes(),
            $passes->candidates,
        );
    }
}
