<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Text;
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
     * The unmatched `]` from each bracket to the end of the content, by the offset of the bracket.
     *
     * @var list<array{int, int}>
     */
    private array $closers = [];

    private int $closer = 0;

    /**
     * The end of the comment asked for last.
     */
    private int $floor = 0;

    /**
     * @param string $document
     * @param int $from
     * @param int $to
     * @param \MarkupCarve\Carve\Ast\Node|null $content
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function __construct(
        private readonly string $document,
        private readonly int $from,
        private readonly int $to,
        private readonly ?Node $content,
        private readonly array $nodes,
    ) {
        $this->source = substr($document, $from, $to - $from);
    }

    public static function ofContent(string $document, Node $content, int $from, int $to): self
    {
        return new self($document, $from, $to, $content, []);
    }

    /**
     * The scan of the bytes up to the end of one comment.
     *
     * @param string $document
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes The nodes before the comment, in tree order.
     * @param int $from
     * @param int $start
     * @param int $end
     */
    public static function ofPart(string $document, array $nodes, int $from, int $start, int $end): self
    {
        $before = array_values(array_filter(
            $nodes,
            static fn (Node $node): bool => (Support::pos($node)->endOffset ?? $end) <= $start,
        ));

        return new self($document, $from, $end, null, $before);
    }

    /**
     * @param int $start The offset of the comment in the document.
     * @param int $end
     */
    public function interrupts(int $start, int $end): bool
    {
        $start -= $this->from;
        $end -= $this->from;
        $last = LabelEnds::last($this->source, $this->floor, $start);
        $this->floor = $end;
        // No `]` stands behind the last end, so a label there follows it directly or is a footnote label.
        if (($this->source[$last + 1] ?? '') !== '[' && !str_contains(substr($this->source, $last + 1, $start - $last - 1), '[^')) {
            return false;
        }
        $this->part ??= $this->read();
        $this->parsed?->takeCarets();
        $this->parsed?->advance($start);
        $this->inNote?->advance($start);
        $text = substr($this->source, $start, $end - $start);

        return $this->inReferenceLabel($last, $text, $end) || $this->inFootnoteLabel($last, $text, $end);
    }

    private function inReferenceLabel(int $last, string $comment, int $end): bool
    {
        $text = $this->part->text ?? '';
        // C2-I-078: a label that starts with an at-sign or a caret is no reference label.
        if ($text[$last + 1] !== '[' || in_array($text[$last + 2] ?? '', ['@', '^'], true)) {
            return false;
        }

        if ($this->parsed?->pairEnd() === $last) {
            return true;
        }
        if ($this->inNote?->pairEnd() !== $last) {
            return false;
        }

        // C2-I-089: a note that closes only because a caret pair in it opens is text, and the caret pairs are ordinary.
        return ($this->parsed?->lastNoteEnd() === $last && $this->inNote->lastNoteEnd() !== $last)
            || $this->isHeld($this->inNote, $last + 1, true, $this->brackets($comment, true, true), $end)
            || $this->isHeld($this->parsed, $last + 1, false, $this->brackets($comment, false, false), $end);
    }

    private function inFootnoteLabel(int $last, string $comment, int $end): bool
    {
        foreach ($this->parsed?->takeCarets() ?? [] as $at) {
            if ($at > $last) {
                // A note that holds the first `[^` holds the later ones. One that closes only because this label takes the
                // brackets in it is text, and so is the caret (C2-I-089).
                return !$this->isHeld($this->inNote, $at, false, $this->brackets($comment, false, true), $end)
                    && !$this->isHeld($this->inNote, $at, true, $this->brackets($comment, true, false), $end);
            }
        }

        return false;
    }

    private function read(): BracketText
    {
        $nodes = $this->content === null ? $this->nodes : $this->below($this->content);
        $part = new BracketText($this->document, $this->from, $this->to, $nodes);
        $this->parsed = new OpenBrackets($part, false);
        if (str_contains($part->text, '^[')) {
            $this->inNote = new OpenBrackets($part, true);
            $marks = (new OpenBrackets($part, true))->advance(strlen($part->text));
            $open = 0;
            foreach (array_reverse($marks, true) as $at => $step) {
                $open = max(0, $open - $step);
                $this->closers[] = [$at, $open];
            }
            $this->closers = array_reverse($this->closers);
        }

        return $part;
    }

    /**
     * The nodes under a node in tree order.
     *
     * @return list<\MarkupCarve\Carve\Ast\Node>
     */
    private function below(Node $node): array
    {
        $nodes = [];
        $this->collect($node, $nodes);

        return $nodes;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param list<\MarkupCarve\Carve\Ast\Node> $nodes
     */
    private function collect(Node $node, array &$nodes): void
    {
        foreach (Support::kids($node) as $child) {
            if (!$child instanceof Text) {
                $nodes[] = $child;
                $this->collect($child, $nodes);
            }
        }
    }

    /**
     * C2-I-089: whether a note that opens before a byte closes once the text of the comment is read, also behind it.
     *
     * @param \MarkupCarve\Carve\Lint\OpenBrackets|null $brackets
     * @param int $at
     * @param bool $label Whether a label starts at the byte; the first `]` of the comment closes it.
     * @param array{int, int} $comment The unmatched `]` and `[` of the comment.
     * @param int $end
     */
    private function isHeld(?OpenBrackets $brackets, int $at, bool $label, array $comment, int $end): bool
    {
        $needed = $brackets?->closersOfNote($at, $label);

        return $needed !== null && $needed <= $comment[0] + max(0, $this->closersFrom($end) - $comment[1]);
    }

    /**
     * The unmatched `]` and `[` of a comment when its text is content.
     *
     * @param string $comment
     * @param bool $label Whether the text up to the first `]` is a label.
     * @param bool $inNote Whether a note holds the text.
     *
     * @return array{int, int}
     */
    private function brackets(string $comment, bool $label, bool $inNote): array
    {
        if ($this->inNote === null) {
            return [0, 0];
        }
        // The letter keeps the text from starting a block; with the percent signs changed no comment starts in it.
        $from = $label ? (LabelEnds::nextClose($comment, 0) ?? 0) + 1 : 0;
        $text = 'x' . str_replace('%%', 'xx', substr($comment, $from));
        $nodes = strpbrk($text, '`{<(:^') === false ? [] : $this->below(Carve::parse($text));
        $closed = $opened = 0;
        foreach ((new OpenBrackets(new BracketText($text, 0, strlen($text), $nodes), $inNote))->advance(strlen($text)) as $step) {
            if ($step > 0) {
                $opened++;
            } elseif ($opened > 0) {
                $opened--;
            } else {
                $closed++;
            }
        }

        return [$closed, $opened];
    }

    private function closersFrom(int $at): int
    {
        while (isset($this->closers[$this->closer]) && $this->closers[$this->closer][0] < $at) {
            $this->closer++;
        }

        return $this->closers[$this->closer][1] ?? 0;
    }
}
