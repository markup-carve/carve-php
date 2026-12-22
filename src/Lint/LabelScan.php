<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Text;

/**
 * Tells for the line comments of one inline content, asked in source order, whether each starts inside a label that its
 * text would close (C2-I-077).
 *
 * @internal
 */
final class LabelScan
{
    /**
     * @var string
     */
    private const MARKS = '[]\\`{';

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

        // C2-I-089: a note that this `]` closes only because a caret pair in it opens is text, and the pair is ordinary.
        return ($this->parsed?->lastNoteEnd() === $last && $this->inNote->lastNoteEnd() !== $last)
            || $this->isHeld($last + 1, true, $comment, $end);
    }

    private function inFootnoteLabel(int $last, string $comment, int $end): bool
    {
        foreach ($this->parsed?->takeCarets() ?? [] as $at) {
            if ($at > $last) {
                // A note that holds the first `[^` holds the later ones. One that closes only because this label takes the
                // brackets in it is text, and so is the caret (C2-I-089).
                return !$this->isHeld($at, false, $comment, $end) && !$this->isHeld($at, true, $comment, $end);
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
     * @param int $at
     * @param bool $label Whether a reference label starts at the byte; the first `]` of the comment closes it.
     * @param string $comment
     * @param int $end
     */
    private function isHeld(int $at, bool $label, string $comment, int $end): bool
    {
        $needed = $this->inNote?->closersOfNote($at, $label);
        if ($needed === null) {
            return false;
        }
        [$closed, $opened] = $this->brackets($comment, $label ? (LabelEnds::nextClose($comment, 0) ?? 0) + 1 : 0);

        return $needed <= $closed + max(0, $this->closersFrom($end) - $opened);
    }

    /**
     * The unmatched `]` and `[` of a text from a byte on, without those in a code span or a braced comment.
     *
     * @return array{int, int}
     */
    private function brackets(string $text, int $from): array
    {
        $closed = $opened = 0;
        $length = strlen($text);
        $lone = [];
        $at = $from + strcspn($text, self::MARKS, $from);
        while ($at < $length) {
            $next = $at + 1;
            if ($text[$at] === '\\') {
                $next++;
            } elseif ($text[$at] === '[') {
                $opened++;
            } elseif ($text[$at] !== ']') {
                $next = $this->atomEnd($text, $at, $lone);
            } elseif ($opened > 0) {
                $opened--;
            } else {
                $closed++;
            }
            $at = min($next, $length);
            $at += strcspn($text, self::MARKS, $at);
        }

        return [$closed, $opened];
    }

    /**
     * Where to read on behind the backticks or the brace at a byte.
     *
     * @param string $text
     * @param int $at
     * @param array<int, true> $lone The lengths of backtick runs that no later run closes, 0 for a braced comment.
     */
    private function atomEnd(string $text, int $at, array &$lone): int
    {
        if ($text[$at] === '{') {
            if (($text[$at + 1] ?? '') !== '%' || isset($lone[0])) {
                return $at + 1;
            }
            $end = strpos($text, '%}', $at + 2);
            if ($end === false) {
                $lone[0] = true;

                return $at + 1;
            }

            return $end + 2;
        }
        $run = strspn($text, '`', $at);
        $close = isset($lone[$run]) ? false : strpos($text, '`', $at + $run);
        while ($close !== false) {
            $length = strspn($text, '`', $close);
            if ($length === $run) {
                return $close + $run;
            }
            $close = strpos($text, '`', $close + $length);
        }
        $lone[$run] = true;

        return $at + $run;
    }

    private function closersFrom(int $at): int
    {
        while (isset($this->closers[$this->closer]) && $this->closers[$this->closer][0] < $at) {
            $this->closer++;
        }

        return $this->closers[$this->closer][1] ?? 0;
    }
}
