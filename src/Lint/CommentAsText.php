<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Enum\CommentForm;
use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\Link;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\Text;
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

    /**
     * What is parsed behind the content: the definitions that make a shortcut with percent signs an image (C2-I-074).
     */
    private readonly string $behind;

    /**
     * Stands for the first percent sign of a comment. No definition holds it, so it completes no key.
     */
    private readonly string $letter;

    private readonly int $shift;

    private readonly LabelEnds $ends;

    /**
     * @param string $document
     * @param int $from Where the content starts.
     * @param int $to
     * @param \MarkupCarve\Carve\Ast\Node $content
     * @param string|null $definitions The source of the `PercentDefinitions`.
     */
    public function __construct(string $document, int $from, int $to, private readonly Node $content, ?string $definitions)
    {
        // The letter keeps a cell from starting a block. Other content is parsed with the marks before its first line, as
        // the later lines have theirs.
        $inCell = $content instanceof TableCell || $content instanceof CellParagraph;
        $before = $inCell ? 'x ' : '';
        $feed = $inCell || $from === 0 ? false : strrpos($document, "\n", $from - 1 - strlen($document));
        $start = $inCell ? $from : ($feed === false ? 0 : $feed + 1);
        $source = $to - $start > self::LONGEST ? '' : $before . rtrim(substr($document, $start, $to - $start), ' ');
        $contentStart = $inCell ? 0 : $from - $start;
        // A caption needs the block above it, so its caret becomes a letter and it is parsed as a paragraph.
        if ($source !== '' && preg_match('/\^[ \t]+\z/', substr($source, 0, $contentStart), $caret, PREG_OFFSET_CAPTURE) === 1) {
            $contentStart = $caret[0][1];
            $source[$contentStart] = 'x';
        }
        $this->source = $source;
        $this->contentStart = $contentStart;
        $this->shift = $start - strlen($before);
        $this->ends = new LabelEnds($this->source);
        $this->firstNote = strpos($this->source, '^[') ?: 0;
        $needsDefinitions = $definitions !== '' && $this->hasImageBeforePercents();
        $this->behind = $needsDefinitions ? "\n\n" . $definitions : '';
        $this->letter = strtr('xqzjkvwybfghmpucldrnsioate', array_fill_keys(str_split(strtolower($this->behind)), ''))[0] ?? '';
        $this->allowed = $this->source !== '' && $this->letter !== '' && !($needsDefinitions && !$this->readsKeys($inCell, $definitions))
            && $this->fits($this->comments());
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
        $end = min($end - $this->shift, strlen($this->source));
        if ($this->changesKey(substr($this->source, $start, $end - $start))) {
            return null;
        }
        $this->parses++;
        // With the first percent sign changed no line comment starts in the text; the second may close a braced one.
        $text = preg_replace('/(?:^|(?<=[ \t]|\xC2\xA0))%%/', $this->letter . '%', substr($this->source, $start, $end - $start)) ?? '';
        $content = $this->content(Carve::parse(substr_replace($this->source, $text, $start, $end - $start) . $this->behind));

        return $content === null ? null : $this->holdsLabel($content, $start);
    }

    /**
     * Whether the parse may change the key of an image that opens in the comment. That matters only where the key holds more
     * percent signs, which start a comment on the next line unless the image forms.
     */
    private function changesKey(string $comment): bool
    {
        return preg_match('/%%.*%%/', $this->behind) === 1 && str_contains($comment, '![');
    }

    /**
     * Whether the parse reads the keys of the content as the document does. Only a cell takes the backslash off a bar.
     */
    private function readsKeys(bool $inCell, ?string $definitions): bool
    {
        return $definitions !== null && !($inCell && str_contains($this->source, '\\|'));
    }

    /**
     * C2-B-138: a comment that fills its line ends the atoms before it, which its text would not.
     */
    private function fillsLine(int $start): bool
    {
        $feed = strrpos(substr($this->source, 0, $start), "\n");
        $line = $feed === false ? 0 : $feed + 1;

        // A `>` that is no mark of a quote is text of the content.
        return $line + strspn($this->source, " \t>", $line) >= $start
            && !$this->holdsText($this->content, $line + $this->shift, $start + $this->shift);
    }

    /**
     * Whether a text under a node ends between two offsets of the document.
     */
    private function holdsText(Node $node, int $from, int $to): bool
    {
        foreach (Support::kids($node) as $child) {
            [$start, $end] = Support::bounds($child) ?? [PHP_INT_MAX, 0];
            if ($start >= $to || $end <= $from) {
                continue;
            }
            if ($child instanceof Text || $this->holdsText($child, $from, $to)) {
                return true;
            }
        }

        return false;
    }

    private function fits(int $parses): bool
    {
        return $parses <= self::COMMENTS || $parses * strlen($this->source) <= self::BYTES;
    }

    /**
     * The line comments of the content that lint asks about, without those in the slots of an extension.
     */
    private function comments(): int
    {
        if (substr_count($this->source, '%%') <= self::COMMENTS) {
            return 0;
        }
        $comments = 0;
        foreach ((new BracketNode($this->content))->below() as $node) {
            $comments += (int)($node instanceof Comment && $node->form === CommentForm::Line && $this->isAsked($node));
        }

        return $comments;
    }

    private function isAsked(Comment $comment): bool
    {
        [$start, $end] = Support::bounds($comment) ?? [0, 0];
        $start -= $this->shift;

        return $start >= $this->firstNote
            && LabelEnds::nextClose(substr($this->source, $start, $end - $this->shift - $start), 0) !== null;
    }

    /**
     * Only an image with percent signs in it depends on the definitions: no comment starts in its source (C2-I-074).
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
        $before = substr($this->source, $start, $at - $start);
        $close = $this->ends->lastClose($before);
        if ($node instanceof FootnoteRef) {
            // C2-I-076: a label holds no `]`, so it starts behind the last one before the comment.
            return $close < 0;
        }
        $isFull = ($node instanceof Link || $node instanceof Image) && $node->refForm === RefForm::Full;

        return $isFull && $close >= 0 && $this->source[$start + $close + 1] === '['
            && !($node instanceof Image && $this->isInAlt($node, $before));
    }

    /**
     * The alt of an image has no node, and it keeps each `]` of its source, also an escaped one; the next one closes it.
     */
    private function isInAlt(Image $image, string $before): bool
    {
        return substr_count($before, ']') <= substr_count($image->alt ?? '', ']');
    }
}
