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
    ) {
    }

    /**
     * @return array{\MarkupCarve\Carve\Inline\Scanner, array<int, array<mixed>>}
     */
    public function scan(): array
    {
        $first = new Scanner($this->content, $this->ctx, $this->depth, $this->mode);
        $tokens = $first->scan();
        if ($first->noteUnclosed || ($first->capHit && $first->caretInNote)) {
            return $this->readNotes($first, false);
        }
        if (!$first->percentInImage || !$first->percentOutsideFormed()) {
            return [$first, $tokens];
        }

        return $this->readNotes($first, true);
    }

    /**
     * Settles the notes and the images behind `$first`, the first scan.
     *
     * @param \MarkupCarve\Carve\Inline\Scanner $first
     * @param bool $percentInImage Whether a `%%` the first scan read as alt source stands outside every image it formed.
     *
     * @return array{\MarkupCarve\Carve\Inline\Scanner, array<int, array<mixed>>}
     */
    private function readNotes(Scanner $first, bool $percentInImage): array
    {
        // Behind the first `^[` left open the scan read every caret pair as ordinary, so it holds the note-reading
        // close of each `^[` there; one scan with every caret pair open adds where each would close.
        $open = (new Scanner($this->content, $this->ctx, $this->depth, $this->mode))->withCaretsOpen();
        $open->scan();
        $passes = (new NotePasses($this->content, $this->ctx, $this->depth, $this->mode, $open, $percentInImage))
            ->run();
        if (!$passes->settled) {
            // The passes did not settle within their bound: the last one's reading stands.
            $scanner = (new Scanner($this->content, $this->ctx, $this->depth, $this->mode, $passes->lastImages))
                ->withCandidates($passes->lastCandidates, $passes->lastTextNotes);

            return [$scanner, $scanner->scan()];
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
        $scanner = (new Scanner($this->content, $this->ctx, $this->depth, $this->mode, $images))->withNotePlan(
            // Past the cap the passes settled which notes close; the capped closes would add others.
            $capped ? [] : $first->caretCloses,
            $open->caretCloses,
            $first->caretRefCloses,
            $capped ? $passes->textNotes : $passes->closedTextNotes(),
            $passes->candidates,
        );

        return [$scanner, $scanner->scan()];
    }
}
