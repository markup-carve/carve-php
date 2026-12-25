<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\AbbreviationDef;
use MarkupCarve\Carve\Ast\Node\Code;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Frontmatter;
use MarkupCarve\Carve\Ast\Node\LiteralInline;
use MarkupCarve\Carve\Ast\Node\Math;
use MarkupCarve\Carve\Ast\Node\RawBlock;
use MarkupCarve\Carve\Ast\Node\RawInline;
use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Block\Markers;
use MarkupCarve\Carve\Diagnostics\ByteRange;
use MarkupCarve\Carve\Generated\WriterBlocks as Shape;
use MarkupCarve\Carve\Generated\WriterDelimiters as Marks;
use MarkupCarve\Carve\Generated\WriterInline as Atom;

/**
 * C2-W-138: locate the authored field inside its positioned owner, before canonicalization changes its bytes.
 *
 * @internal
 */
final readonly class FormatLossFields
{
    public function __construct(private string $source)
    {
    }

    /**
     * Follow the label and the raw token as LineShapes::linkDef() does. Escapes can shorten the decoded
     * destination, and a label can itself contain a closing bracket.
     */
    public function destination(ByteRange $range): ?ByteRange
    {
        $at = $range->startOffset;
        $end = $range->endOffset;
        while ($at < $end && $this->source[$at] !== Atom::OPEN) {
            $at += strcspn($this->source, "\n", $at, $end - $at) + 1;
        }
        $close = LineShapes::labelEnd($this->source, $at + 1, $end);
        if ($close < 0 || $close + 2 >= $end) {
            return null;
        }
        $start = $close + 2;
        $start += strspn($this->source, ' ', $start, $end - $start);

        $stop = $start + strcspn($this->source, " \t\n", $start, $end - $start);
        if ($stop < $end && $this->source[$stop] === "\n" && $stop > $start && $this->source[$stop - 1] === "\r") {
            $stop--;
        }

        return new ByteRange($start, $stop);
    }

    public function task(ByteRange $range): ?ByteRange
    {
        $start = $range->startOffset;
        $end = $start + strcspn($this->source, "\n", $start, $range->endOffset - $start);
        $marker = $start < $end ? Markers::read($this->source, $start, $end) : null;

        if ($marker === null) {
            return null;
        }
        if ($marker->task !== null) {
            return new ByteRange($marker->box, $marker->box + 3);
        }
        // C2-B-245: a task on a merged marker line is authored on the next physical line.
        $tail = substr($this->source, $marker->content, $end - $marker->content);
        if ($marker->taskAt !== $marker->content || rtrim($tail, " \t") !== '+') {
            return null;
        }
        $box = $end + 1;

        return Markers::taskAt($this->source, $box, $range->endOffset) === null ? null : new ByteRange($box, $box + 3);
    }

    public function content(Node $node, ByteRange $range): ?ByteRange
    {
        $base = $range->startOffset;
        $raw = substr($this->source, $base, $range->endOffset - $base);
        if ($node instanceof AbbreviationDef) {
            if (!preg_match('/(?:^|\n)[ \t>]*\*\[[a-zA-Z0-9]+\]: /', $raw, $match, PREG_OFFSET_CAPTURE)) {
                return null;
            }
            $start = $match[0][1] + strlen($match[0][0]);

            return new ByteRange($base + $start, $base + LineShapes::trimEnd($raw, $start, strlen($raw)));
        }
        if ($node instanceof CodeBlock || $node instanceof RawBlock || $node instanceof Frontmatter) {
            $value = str_ends_with($node->value, "\n") ? substr($node->value, 0, -1) : $node->value;

            return $this->body($raw, $base, $value);
        }
        if ($node instanceof Comment) {
            return match ($node->form) {
                CommentForm::Block => $this->body($raw, $base, $node->value),
                CommentForm::Line => $this->lineComment($raw, $base, $node->value),
                CommentForm::Braced => $this->inline($raw, $base, $node->value),
            };
        }
        if ($node instanceof Code || $node instanceof LiteralInline || $node instanceof Math || $node instanceof RawInline) {
            return $this->inline($raw, $base, $node->value);
        }

        return null;
    }

    private function lineComment(string $raw, int $base, string $value): ?ByteRange
    {
        $end = LineShapes::trimEnd($raw, 0, strlen($raw));
        $start = $this->suffixStart(substr($raw, 0, $end), $value);

        return $start === null ? null : new ByteRange($base + $start, $base + $end);
    }

    /**
     * Locate the first content line by its suffix after container prefixes.
     * Each parsed LF advances one physical line, even when the last line is empty.
     */
    private function body(string $raw, int $base, string $value): ?ByteRange
    {
        $opener = '/(?:^|\n)[ ' . Shape::QUOTE . '\t]*(' . Shape::TICK . '{' . Shape::CODE_MIN . ',}|'
            . Shape::PERCENT . '{' . Shape::COMMENT_MIN . ',}|' . Shape::FRONT . ')[ \t]*/';
        if ($value === '' || !preg_match($opener, $raw, $match, PREG_OFFSET_CAPTURE)) {
            return null;
        }
        $from = $match[0][1] + strlen($match[0][0]);
        if ($match[1][0][0] !== Shape::PERCENT || $from >= $this->lineEnd($raw, $from)) {
            $lf = strpos($raw, "\n", $from);
            if ($lf === false) {
                return null;
            }
            $from = $lf + 1;
        }
        $end = $this->lineEnd($raw, $from);
        $first = substr($value, 0, strcspn($value, "\n"));
        $offset = $this->suffixStart(substr($raw, $from, $end - $from), $first);
        if ($offset === null) {
            return null;
        }
        $start = $base + $from + $offset;
        for ($lines = substr_count($value, "\n"); $lines > 0; $lines--) {
            $lf = strpos($raw, "\n", $end);
            if ($lf === false) {
                return null;
            }
            $end = $this->lineEnd($raw, $lf + 1);
        }

        return new ByteRange($start, $base + $end);
    }

    private function lineEnd(string $raw, int $start): int
    {
        $lf = strpos($raw, "\n", $start);
        if ($lf === false) {
            return strlen($raw);
        }

        return $lf > $start && $raw[$lf - 1] === "\r" ? $lf - 1 : $lf;
    }

    /**
     * NUL occupies one source byte and three bytes in the decoded value.
     */
    private function suffixStart(string $line, string $value): ?int
    {
        $decoded = str_replace("\0", "\u{FFFD}", $line);

        return str_ends_with($decoded, $value) ? strlen($decoded) - strlen($value) : null;
    }

    private function inline(string $raw, int $base, string $value): ?ByteRange
    {
        if (str_starts_with($raw, Marks::COMMENT_OPEN)) {
            $end = strpos($raw, Marks::COMMENT_CLOSE, strlen(Marks::COMMENT_OPEN));
            if ($end === false) {
                return null;
            }
            // The block parser trims trailing blanks before the inline parser removes padding.
            $firstEnd = LineShapes::trimEnd($raw, 2, $this->lineEnd($raw, 2));
            $start = $firstEnd > 2 && $raw[2] === ' ' ? 3 : 2;
            $end -= (int)($raw[$end - 1] === ' ');
        } else {
            $prefix = strspn($raw, '!$');
            $width = strspn($raw, Atom::TICK, $prefix);
            $start = $prefix + $width;
            $end = $this->closingTicks($raw, $start, $width);
            if ($end === null) {
                return null;
            }
            if (str_starts_with($value, Atom::TICK) && ($raw[$start] ?? '') === ' ') {
                $start++;
            }
            if (str_ends_with($value, Atom::TICK) && $raw[$end - 1] === ' ') {
                $end--;
            }
        }

        return $end < $start ? null : new ByteRange($base + $start, $base + $end);
    }

    private function closingTicks(string $raw, int $from, int $width): ?int
    {
        while (($at = strpos($raw, Atom::TICK, $from)) !== false) {
            $length = strspn($raw, Atom::TICK, $at);
            if ($length === $width) {
                return $at;
            }
            $from = $at + $length;
        }

        return null;
    }
}
