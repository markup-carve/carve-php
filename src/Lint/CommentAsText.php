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

    /**
     * @var string
     */
    private const OPENER = 'x ';

    /**
     * The parses for the comments before the first note.
     */
    private int $parses = 0;

    /**
     * The parses for the comments behind it.
     */
    private int $noteParses = 0;

    private readonly string $source;

    private readonly int $firstNote;

    private readonly bool $allowed;

    /**
     * Whether the comments behind the first note are within the limit all together.
     */
    private readonly bool $notesFit;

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
     * @param array<int> $lines The start and the end of each line of the content.
     * @param \MarkupCarve\Carve\Ast\Node $content
     * @param string|null $definitions The source of the `PercentDefinitions`.
     */
    public function __construct(string $document, array $lines, private readonly Node $content, ?string $definitions)
    {
        $inCell = $content instanceof TableCell || $content instanceof CellParagraph;
        $this->source = $this->paragraph($document, $lines);
        $this->shift = $lines[0] - strlen(self::OPENER);
        $this->ends = new LabelEnds($this->source);
        $note = strpos($this->source, '^[');
        $this->firstNote = $note === false ? PHP_INT_MAX : $note;
        $needsDefinitions = $definitions !== '' && $this->hasImageBeforePercents();
        $this->behind = $needsDefinitions ? "\n\n" . $definitions : '';
        $this->letter = strtr('xqzjkvwybfghmpucldrnsioate', array_fill_keys(str_split(strtolower($this->behind)), ''))[0] ?? '';
        $this->allowed = $this->source !== '' && $this->letter !== '' && !($needsDefinitions && !$this->readsKeys($inCell, $definitions));
        $this->notesFit = $this->allowed && $this->fits($this->commentsBehindNote());
    }

    /**
     * The content as one paragraph, with each byte as far from the start as in the document: the opener keeps the content
     * from starting a block, and spaces stand for the prefixes of the later lines.
     *
     * @param string $document
     * @param array<int> $lines
     */
    private function paragraph(string $document, array $lines): string
    {
        $from = $lines[0];
        $length = $lines[count($lines) - 1] - $from;
        if ($length > self::LONGEST) {
            return '';
        }
        $source = substr($document, $from, $lines[1] - $from);
        for ($at = 2, $count = count($lines); $at < $count; $at += 2) {
            $between = substr($document, $lines[$at - 1], $lines[$at] - $lines[$at - 1]);
            $feed = strrpos($between, "\n");
            $source .= str_pad($feed === false ? '' : substr($between, 0, $feed + 1), strlen($between))
                . substr($document, $lines[$at], $lines[$at + 1] - $lines[$at]);
        }

        return self::OPENER . rtrim($source, ' ');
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
        if (!$this->allowed || !$this->mayParse($start)) {
            return null;
        }
        $end = min($end - $this->shift, strlen($this->source));
        if ($this->changesKey(substr($this->source, $start, $end - $start))) {
            return null;
        }
        if ($start < $this->firstNote) {
            $this->parses++;
        } else {
            $this->noteParses++;
        }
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
        return preg_match('/%%.*(?:[ \t]|\xC2\xA0)%%/', $this->behind) === 1 && str_contains($comment, '![');
    }

    /**
     * Whether the parse reads the keys of the content as the document does. Only a cell takes the backslash off a bar.
     */
    private function readsKeys(bool $inCell, ?string $definitions): bool
    {
        return $definitions !== null && !($inCell && str_contains($this->source, '\\|'));
    }

    private function mayParse(int $start): bool
    {
        return $start < $this->firstNote
            ? $this->fits($this->parses + 1)
            : $this->notesFit && $this->fits($this->noteParses + 1);
    }

    private function fits(int $parses): bool
    {
        return $parses <= self::COMMENTS || $parses * (strlen($this->source) - strlen(self::OPENER)) <= self::BYTES;
    }

    /**
     * The line comments behind the first note that lint asks about, without those in the slots of an extension.
     */
    private function commentsBehindNote(): int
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
            if ($start > 0 || $end < strlen($this->source)) {
                continue;
            }

            return in_array($child->type()->value, LabelComments::CONTENT, true)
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
