<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Carve;

/**
 * C2-I-077: whether a line comment starts inside a label, found by a second parse of its content in which the comment is
 * text.
 *
 * @internal
 */
final class CommentAsText
{
    /**
     * The longest content that is parsed again; it bounds the memory.
     *
     * @var int
     */
    private const LONGEST = 32768;

    /**
     * A content is parsed again for so many of its comments, and for more while the parses stay within so many bytes in
     * all. This keeps lint linear.
     *
     * @var int
     */
    private const COMMENTS = 4;

    /**
     * @var int
     */
    private const BYTES = 4096;

    private int $parses = 0;

    private readonly string $source;

    /**
     * Where the content starts in the source that is parsed.
     */
    private readonly int $contentStart;

    private readonly int $firstNote;

    private readonly bool $allowed;

    private readonly int $shift;

    private readonly LabelEnds $ends;

    /**
     * @param string $document
     * @param int $from Where the content starts.
     * @param int $to
     * @param \MarkupCarve\Carve\Ast\Node $content
     */
    public function __construct(string $document, int $from, int $to, Node $content)
    {
        // The letter keeps a cell from starting a block. Other content is parsed with the marks before its first line, as
        // the later lines have theirs.
        $inCell = $content instanceof TableCell || $content instanceof CellParagraph;
        $before = $inCell ? 'x ' : '';
        $feed = $inCell || $from === 0 ? false : strrpos($document, "\n", $from - 1 - strlen($document));
        $start = $inCell ? $from : ($feed === false ? 0 : $feed + 1);
        $this->source = $to - $start > self::LONGEST ? '' : $before . rtrim(substr($document, $start, $to - $start), ' ');
        $this->contentStart = $inCell ? 0 : $from - $start;
        $this->shift = $start - strlen($before);
        $this->ends = new LabelEnds($this->source);
        $this->firstNote = strpos($this->source, '^[') ?: 0;
        $this->allowed = $this->source !== '' && !$this->hasImageBeforePercents() && $this->fits($this->comments($content));
    }

    /**
     * Whether a label holds the start of a comment, or null where the parse cannot tell.
     *
     * @param int $start The offset of the comment in the document.
     * @param int $end
     */
    public function isInLabel(int $start, int $end): ?bool
    {
        $start -= $this->shift;
        if (!$this->allowed || $start < $this->firstNote || !$this->fits($this->parses + 1) || $this->fillsLine($start)) {
            return null;
        }
        $this->parses++;
        $end = min($end - $this->shift, strlen($this->source));
        // With the first percent sign changed no line comment starts in the text; the second may close a braced one.
        $text = preg_replace('/(?:^|(?<=[ \t]|\xC2\xA0))%%/', 'x%', substr($this->source, $start, $end - $start)) ?? '';
        $content = $this->content(Carve::parse(substr_replace($this->source, $text, $start, $end - $start)));

        return $content === null ? null : $this->holdsLabel($content, $start);
    }

    /**
     * C2-B-138: a comment that fills its line ends the atoms before it, which its text would not.
     */
    private function fillsLine(int $start): bool
    {
        $feed = strrpos(substr($this->source, 0, $start), "\n");
        $line = $feed === false ? 0 : $feed + 1;

        return $line + strspn($this->source, " \t>", $line) >= $start;
    }

    private function fits(int $parses): bool
    {
        return $parses <= self::COMMENTS || $parses * strlen($this->source) <= self::BYTES;
    }

    /**
     * The line comments of the content, without those in the slots of an extension.
     */
    private function comments(Node $content): int
    {
        if (substr_count($this->source, '%%') <= self::COMMENTS) {
            return 0;
        }
        $comments = 0;
        foreach ((new BracketNode($content))->below() as $node) {
            $comments += (int)($node instanceof Comment && $node->form === CommentForm::Line);
        }

        return $comments;
    }

    /**
     * No comment starts in the source of an image (C2-I-074), and whether a shortcut is an image depends on a definition
     * outside the content.
     */
    private function hasImageBeforePercents(): bool
    {
        $image = strpos($this->source, '![');

        return $image !== false && str_contains(substr($this->source, $image), '%%');
    }

    /**
     * The node that spans the content; without one the lines read as another block than in the document.
     */
    private function content(Node $node): ?Node
    {
        foreach (Support::kids($node) as $child) {
            [$start, $end] = Support::bounds($child) ?? [PHP_INT_MAX, 0];
            if ($start > $this->contentStart || $end < strlen($this->source)) {
                continue;
            }

            return $start === $this->contentStart && in_array($child->type()->value, LabelComments::CONTENT, true)
                ? $child : $this->content($child);
        }

        return null;
    }

    private function holdsLabel(Node $node, int $at): bool
    {
        foreach (Support::kids($node) as $child) {
            [$start, $end] = Support::bounds($child) ?? [0, 0];
            if ($start <= $at && $at < $end) {
                return $this->holdsLabel($child, $at);
            }
        }
        $start = Support::bounds($node)[0] ?? $at;
        $close = $this->ends->lastClose(substr($this->source, $start, $at - $start));

        // C2-I-076: a label holds no `]`, so it starts behind the last one before the comment.
        return $node instanceof FootnoteRef
            ? $close < 0
            : $node instanceof Link && $node->refForm === RefForm::Full && $close >= 0 && $this->source[$start + $close + 1] === '[';
    }
}
