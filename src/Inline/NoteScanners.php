<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

/**
 * Makes the scanners of a content that is read in parts which may end in notes, and counts what they read.
 *
 * @internal
 */
final class NoteScanners
{
    public int $read = 0;

    private readonly ScanMemo $memo;

    private readonly EntryList $entries;

    public function __construct(
        private readonly Content $content,
        private readonly InlineContext $ctx,
        private readonly int $depth,
        private readonly int $mode,
        private readonly ?InlineCloser $closer,
        public readonly NoteImages $images,
        public readonly NoteRecord $record,
    ) {
        $this->memo = new ScanMemo();
        $this->entries = new EntryList(Scanner::F_IMAGE);
    }

    /**
     * A scanner that goes on from a mark, at least to the goal. It reads by the notes, or without them it opens every caret
     * pair.
     */
    public function make(ScanMark $mark, ?NotePasses $notes, int $goal = PHP_INT_MAX, int $mostNotes = -1): Scanner
    {
        $scanner = (new Scanner($this->content, $this->ctx, $this->depth, $this->mode, $this->images, $this->memo))
            ->withCloser($this->closer)
            ->withPart($mark, $goal)
            ->withNoteImages($this->images, $this->record, $this->entries, $mostNotes);

        return $notes === null ? $scanner->withCaretsOpen() : $scanner->withNotes($notes);
    }

    /**
     * Others for a scan that leaves these as they are.
     */
    public function aside(): self
    {
        $images = clone $this->images;
        $images->keepAll();

        return new self($this->content, $this->ctx, $this->depth, $this->mode, $this->closer, $images, new NoteRecord());
    }

    public function scan(ScanMark $mark, ?NotePasses $notes, int $goal, int $mostNotes = -1): NoteScan
    {
        $scanner = $this->make($mark, $notes, $goal, $mostNotes);
        $tokens = new TokenList($scanner->scan());
        $this->read += $scanner->end - $scanner->from;
        if ($notes === null) {
            $this->finishOpened($scanner, $scanner->end);
        }

        return new NoteScan($scanner, $tokens, $notes);
    }

    /**
     * A scan with every caret pair open ended. At the end of the content it tells the later ones of all brackets there.
     */
    public function finishOpened(Scanner $scanner, int $end): void
    {
        if ($scanner->isAtEnd($end) && $scanner->reading !== null) {
            $this->record->finishOpened($scanner->reading);
        }
    }
}
