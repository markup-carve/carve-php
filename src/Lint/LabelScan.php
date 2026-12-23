<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Block\ContentSpans;
use MarkupCarve\Carve\Carve;

/**
 * Tells for the line comments of one inline content, asked in source order, whether each starts inside a label that its
 * text would close (C2-I-077).
 *
 * @internal
 */
final class LabelScan
{
    private readonly string $source;

    private readonly LabelEnds $ends;

    private ?BracketText $part = null;

    /**
     * The brackets as the parse reads them.
     */
    private ?OpenBrackets $parsed = null;

    /**
     * The brackets as a note reads them, null where the content holds no `^[`.
     */
    private ?OpenBrackets $inNote = null;

    /**
     * The brackets where each `[^` with a complete label is a footnote reference, null where the content holds no `^[`.
     */
    private ?OpenBrackets $labels = null;

    /**
     * The exact answer, where the text of the comment decides more than its label; the brackets answer where it cannot.
     */
    private ?CommentAsText $text = null;

    private ?CappedPairs $cappedPairs = null;

    private readonly ContentSpans $spans;

    /**
     * @var list<\MarkupCarve\Carve\Ast\Node> The nodes of the content.
     */
    private array $below = [];

    private readonly int $firstNote;

    private readonly int $firstImage;

    /**
     * The end of the first image with percent signs in its alt.
     */
    private int $percentImageEnd = PHP_INT_MAX;

    /**
     * The first byte that may open an atom which ends at a comment-only line.
     */
    private readonly int $firstAtom;

    /**
     * How far the parsed reading is.
     */
    private int $readTo = -1;

    /**
     * The unmatched `]` behind each line comment by its end, for each reading.
     *
     * @var array<int, array<int, int>>
     */
    private array $closers = [];

    /**
     * The end of the comment asked for last.
     */
    private int $floor = 0;

    /**
     * @param string $document
     * @param int $from
     * @param int $to
     * @param \MarkupCarve\Carve\Ast\Node|null $content The node that holds the bytes, null for a part of a line.
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes The nodes of a part of a line, in tree order.
     * @param \MarkupCarve\Carve\Lint\DocumentKeys|null $keys Null for a part of a line.
     * @param \MarkupCarve\Carve\Block\ContentSpans|null $spans The lines of a content of several lines.
     */
    public function __construct(
        private readonly string $document,
        private readonly int $from,
        private readonly int $to,
        private readonly ?Node $content,
        private readonly array $nodes = [],
        private readonly ?DocumentKeys $keys = null,
        ?ContentSpans $spans = null,
    ) {
        $this->spans = $spans ?? new ContentSpans([$from, $to]);
        $this->source = substr($document, $from, $to - $from);
        $this->ends = new LabelEnds($this->source);
        $note = strpos($this->source, '^[');
        $this->firstNote = $note === false ? PHP_INT_MAX : $note;
        $image = strpos($this->source, '![');
        $this->firstImage = $image === false ? PHP_INT_MAX : $image;
        $this->firstAtom = strcspn($this->source, '`{<(');
    }

    /**
     * @param int $start The offset in the document of a comment whose text stays in the content.
     * @param int $end
     */
    public function interrupts(int $start, int $end): bool
    {
        $start -= $this->from;
        $end -= $this->from;
        $last = $this->ends->last($this->floor, $start);
        $this->floor = $end;
        // No `]` stands behind the last end, so a label there follows it directly or is a footnote label.
        $follows = ($this->source[$last + 1] ?? '') === '['
            || str_contains(substr($this->source, $last + 1, $start - $last - 1), '[^');
        $changesAtoms = $follows && $this->changesAtoms($start);
        if ($changesAtoms || $this->isBehindImage($start, $follows)) {
            $closedImage = !$changesAtoms && $this->parsed?->isImageOpen() !== true;
            $inLabel = $this->text()?->isInLabel($start + $this->from, $end + $this->from, $closedImage);
            if ($inLabel !== null) {
                return $inLabel;
            }
        }
        if (!$follows) {
            return false;
        }
        $this->readTo($start);
        $caret = $this->caretBehind($last);
        // Taken in source order: a scan only reads on.
        $marks = [$this->inNote?->mark($last + 1), $this->labels?->mark($last + 1)];
        $caretMarks = $caret === null ? [null, null] : [$this->inNote?->mark($caret), $this->labels?->mark($caret)];
        $this->inNote?->advance($start);
        $this->labels?->advance($start);
        $text = substr($this->source, $start, $end - $start);

        return $this->inReferenceLabel($last, $marks, $text, $end)
            || ($caret !== null && !$this->holdsCaret($caretMarks, $text, $end));
    }

    /**
     * Whether the text of a comment changes how the content around it reads: a note before it may close (C2-I-089), and a
     * comment alone on its line no longer ends the atoms before it (C2-B-138).
     */
    private function changesAtoms(int $start): bool
    {
        return $this->firstNote < $start || ($this->firstAtom < $start && str_contains("\n\t >", $this->source[$start - 1]));
    }

    /**
     * C2-I-074: whether an image is open at a comment. Where it closes, the comments in its alt are source, so a label may
     * also open in one of them. The text of this comment may also move the end of an image with percent signs before it.
     *
     * @param int $start
     * @param bool $follows Whether a label may open behind the last `]`.
     */
    private function isBehindImage(int $start, bool $follows): bool
    {
        if ($this->content === null || $this->firstImage >= $start) {
            return false;
        }
        $this->readTo($start);
        if ($this->parsed === null || $this->parsed->isImageOpen()) {
            return $this->parsed !== null;
        }

        return $follows && ($this->parsed->hasImageHeldComment() || $this->percentImageEnd <= $start);
    }

    private function text(): ?CommentAsText
    {
        if ($this->content === null || $this->keys === null) {
            return null;
        }

        return $this->text ??= new CommentAsText($this->document, $this->spans, $this->content, $this->keys);
    }

    /**
     * Reads the brackets of the parse on to a comment, once for each.
     */
    private function readTo(int $start): void
    {
        if ($this->readTo === $start) {
            return;
        }
        $this->readTo = $start;
        $this->part ??= $this->read();
        $this->parsed?->takeCarets();
        $this->parsed?->advance($start);
    }

    /**
     * The first `[^` behind a byte that opens a footnote label where no note holds it; a note that holds it holds the
     * later ones.
     */
    private function caretBehind(int $last): ?int
    {
        foreach ($this->parsed?->takeCarets() ?? [] as $at) {
            if ($at > $last) {
                return $at;
            }
        }

        return null;
    }

    /**
     * @param int $last
     * @param array{\MarkupCarve\Carve\Lint\BracketMark|null, \MarkupCarve\Carve\Lint\BracketMark|null} $marks
     * @param string $comment
     * @param int $end
     */
    private function inReferenceLabel(int $last, array $marks, string $comment, int $end): bool
    {
        $text = $this->part->text ?? '';
        // C2-I-078: a label that starts with an at-sign or a caret is no reference label.
        if ($text[$last + 1] !== '[' || in_array($text[$last + 2] ?? '', ['@', '^'], true)) {
            return false;
        }
        if (!$this->isPairEnd($last)) {
            return false;
        }
        $pairInNote = $this->inNote?->pairEnd() === $last;
        if ($this->isHeld(CaretReading::InNote, $marks[0], $pairInNote, $comment, $end)) {
            return $pairInNote;
        }
        if ($this->parsed?->pairEnd() === $last) {
            return true;
        }

        // C2-I-089: a note that closes only because a caret pair in it opens is text, and the caret pairs are ordinary.
        return $pairInNote && (($this->parsed?->lastNoteEnd() === $last && $this->inNote->lastNoteEnd() !== $last)
            || $this->isHeld(CaretReading::Labels, $marks[1], false, $comment, $end));
    }

    /**
     * C2-I-118: an opener past the depth cap is text, so the `]` behind it may close no pair.
     */
    private function isPairEnd(int $at): bool
    {
        return $this->cappedPairs()->mayEndAt($at + $this->from);
    }

    private function cappedPairs(): CappedPairs
    {
        return $this->cappedPairs ??= new CappedPairs($this->document, $this->spans->lines, $this->below);
    }

    /**
     * Whether a caret bracket is an ordinary one: a note holds it, or a note closes only because the label behind the
     * caret takes the brackets in it, and then both are text (C2-I-089).
     *
     * @param array{\MarkupCarve\Carve\Lint\BracketMark|null, \MarkupCarve\Carve\Lint\BracketMark|null} $marks
     * @param string $comment
     * @param int $end
     */
    private function holdsCaret(array $marks, string $comment, int $end): bool
    {
        return $this->isHeld(CaretReading::InNote, $marks[0], false, $comment, $end)
            || $this->isHeld(CaretReading::Labels, $marks[1], true, $comment, $end);
    }

    private function read(): BracketText
    {
        $nodes = $this->content === null ? $this->nodes : (new BracketNode($this->content))->below();
        $this->below = $nodes;
        foreach ($nodes as $node) {
            if ($node instanceof Image && str_contains($node->alt ?? '', '%%')) {
                $this->percentImageEnd = (Support::bounds($node)[1] ?? PHP_INT_MAX) - $this->from;

                break;
            }
        }
        $part = new BracketText($this->document, $this->from, $this->to, $nodes);
        $this->parsed = new OpenBrackets($part, CaretReading::Parsed);
        if (str_contains($part->text, '^[')) {
            $this->inNote = new OpenBrackets($part, CaretReading::InNote);
            $this->labels = new OpenBrackets($part, CaretReading::Labels);
        }

        return $part;
    }

    /**
     * C2-I-089: whether a note that is open at a mark closes once the text of the comment is read, also behind it.
     *
     * @param \MarkupCarve\Carve\Lint\CaretReading $reading
     * @param \MarkupCarve\Carve\Lint\BracketMark|null $mark
     * @param bool $label Whether a label starts at the mark; the first `]` of the comment closes it.
     * @param string $comment
     * @param int $end
     */
    private function isHeld(CaretReading $reading, ?BracketMark $mark, bool $label, string $comment, int $end): bool
    {
        if ($mark === null || $mark->note === null) {
            return false;
        }
        $brackets = $reading === CaretReading::InNote ? $this->inNote : $this->labels;
        $depth = $label ? $mark->depth : ($brackets?->depth() ?? 0);
        [$closed, $opened] = $this->brackets($comment, $label, $reading);

        return $depth - $mark->note <= $closed + max(0, $this->closersFrom($end, $reading) - $opened);
    }

    /**
     * The unmatched `]` and `[` of a comment when its text is content.
     *
     * @param string $comment
     * @param bool $label Whether the text up to the first `]` is a label.
     * @param \MarkupCarve\Carve\Lint\CaretReading $reading
     *
     * @return array{int, int}
     */
    private function brackets(string $comment, bool $label, CaretReading $reading): array
    {
        // The letter keeps the text from starting a block; with the percent signs changed no comment starts in it.
        $from = $label ? (LabelEnds::nextClose($comment, 0) ?? 0) + 1 : 0;
        $text = 'x' . str_replace('%%', 'xx', substr($comment, $from));
        $nodes = strpbrk($text, '`{<(:[') === false ? [] : (new BracketNode(Carve::parse($text)))->below();

        return (new OpenBrackets(new BracketText($text, 0, strlen($text), $nodes), $reading))->advance(strlen($text));
    }

    /**
     * The unmatched `]` from the end of a line comment to the end of the content.
     */
    private function closersFrom(int $end, CaretReading $reading): int
    {
        $this->closers[$reading->value] ??= $this->part === null ? [] : $this->closersOf($this->part, $reading);

        return $this->closers[$reading->value][$end] ?? 0;
    }

    /**
     * @return array<int, int>
     */
    private function closersOf(BracketText $part, CaretReading $reading): array
    {
        $brackets = new OpenBrackets($part, $reading);
        $parts = [];
        foreach ([...array_slice($part->commentEnds, 1), strlen($part->text)] as $index => $end) {
            if ($index === 0) {
                $brackets->advance($part->commentEnds[0] ?? 0);
            }
            $parts[] = $brackets->advance($end);
        }
        $closers = [];
        $behind = 0;
        for ($index = count($part->commentEnds) - 1; $index >= 0; $index--) {
            [$closed, $opened] = $parts[$index];
            $behind = $closed + max(0, $behind - $opened);
            $closers[$part->commentEnds[$index]] = $behind;
        }

        return $closers;
    }
}
