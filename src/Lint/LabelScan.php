<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Node;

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
     * The text of the comments, by the value of the reading.
     *
     * @var array<int, \MarkupCarve\Carve\Lint\HiddenText>
     */
    private array $hidden = [];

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
     */
    public function __construct(
        private readonly string $document,
        private readonly int $from,
        private readonly int $to,
        private readonly ?Node $content,
        private readonly array $nodes = [],
    ) {
        $this->source = substr($document, $from, $to - $from);
        $this->ends = new LabelEnds($this->source);
    }

    /**
     * @param int $start The offset of the comment in the document.
     * @param int $end
     */
    public function interrupts(int $start, int $end): bool
    {
        $start -= $this->from;
        $end -= $this->from;
        $last = $this->ends->last($this->floor, $start);
        $this->floor = $end;
        // No `]` stands behind the last end, so a label there follows it directly or is a footnote label.
        if (($this->source[$last + 1] ?? '') !== '[' && !str_contains(substr($this->source, $last + 1, $start - $last - 1), '[^')) {
            return false;
        }
        $this->part ??= $this->read();
        $this->parsed?->takeCarets();
        $this->parsed?->advance($start);
        $caret = $this->caretBehind($last);
        // Taken in source order: a scan only reads on.
        $marks = [$this->inNote?->mark($last + 1), $this->labels?->mark($last + 1)];
        $caretMarks = $caret === null ? [null, null] : [$this->inNote?->mark($caret), $this->labels?->mark($caret)];
        $this->inNote?->advance($start);
        $this->labels?->advance($start);

        return $this->inReferenceLabel($last, $marks, $start, $end)
            || ($caret !== null && !$this->holdsCaret($caretMarks, $start, $end));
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
     * @param int $start
     * @param int $end
     */
    private function inReferenceLabel(int $last, array $marks, int $start, int $end): bool
    {
        $text = $this->part->text ?? '';
        // C2-I-078: a label that starts with an at-sign or a caret is no reference label.
        if ($text[$last + 1] !== '[' || in_array($text[$last + 2] ?? '', ['@', '^'], true)) {
            return false;
        }
        $pairInNote = $this->inNote?->pairEnd() === $last;
        if ($this->isHeld(CaretReading::InNote, $marks[0], $pairInNote, $start, $end)) {
            return $pairInNote;
        }
        // C2-I-089: a note that closes only because a caret pair in it opens is text, and the caret pairs are ordinary.
        if ($marks[0]?->note !== null && $marks[1]?->note === null) {
            return $pairInNote;
        }
        if ($this->inNote?->lastNoteEnd() === $last) {
            return false;
        }
        if ($this->isHeld(CaretReading::Labels, $marks[1], $this->labels?->pairEnd() === $last, $start, $end)) {
            return $pairInNote;
        }

        return $this->parsed?->pairEnd() === $last || ($pairInNote && $this->parsed?->lastNoteEnd() === $last);
    }

    /**
     * Whether a caret bracket is an ordinary one: a note holds it, or a note closes only because the label behind the
     * caret takes the brackets in it, and then both are text (C2-I-089).
     *
     * @param array{\MarkupCarve\Carve\Lint\BracketMark|null, \MarkupCarve\Carve\Lint\BracketMark|null} $marks
     * @param int $start
     * @param int $end
     */
    private function holdsCaret(array $marks, int $start, int $end): bool
    {
        return $this->isHeld(CaretReading::InNote, $marks[0], false, $start, $end)
            || $this->isHeld(CaretReading::Labels, $marks[1], true, $start, $end);
    }

    private function read(): BracketText
    {
        $nodes = $this->content === null ? $this->nodes : (new BracketNode($this->content))->below();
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
     * @param int $start
     * @param int $end
     */
    private function isHeld(CaretReading $reading, ?BracketMark $mark, bool $label, int $start, int $end): bool
    {
        $brackets = $reading === CaretReading::InNote ? $this->inNote : $this->labels;
        if ($mark === null || $mark->note === null || $brackets === null || $this->part === null) {
            return false;
        }
        $depth = $label ? $mark->depth : $brackets->depth();
        $from = $label ? (LabelEnds::nextClose($this->source, $start) ?? $start) + 1 : $start;
        $this->hidden[$reading->value] ??= new HiddenText($this->part, $reading);

        return $this->hidden[$reading->value]->closes($brackets, new BracketMark($depth, $mark->note), $from, $end);
    }
}
