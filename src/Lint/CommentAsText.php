<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

use MarkupCarve\Carve\Ast\Enum\RefForm;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\FootnoteRef;
use MarkupCarve\Carve\Ast\Node\Image;
use MarkupCarve\Carve\Ast\Node\Link;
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
     * A content is parsed again for each of its comments up to so many comments, or up to so many bytes in all. This keeps
     * lint linear.
     *
     * @var int
     */
    private const COMMENTS = 4;

    /**
     * @var int
     */
    private const BYTES = 4096;

    private readonly string $source;

    /**
     * Where the content starts in the source that is parsed.
     */
    private readonly int $contentStart;

    private readonly bool $allowed;

    private readonly int $shift;

    /**
     * @param string $document
     * @param int $from Where the content starts.
     * @param int $to
     * @param bool $inLine Whether the content is a part of a line; else its first line is parsed with the marks before it,
     * as the later lines have theirs.
     */
    public function __construct(string $document, int $from, int $to, bool $inLine)
    {
        $feed = $from === 0 ? false : strrpos($document, "\n", $from - 1 - strlen($document));
        $start = $inLine ? $from : ($feed === false ? 0 : $feed + 1);
        // The letter keeps a part of a line from starting a block.
        $before = $inLine ? 'x ' : '';
        $this->source = $before . rtrim(substr($document, $start, $to - $start), ' ');
        $this->contentStart = $inLine ? 0 : $from - $start;
        $this->shift = $start - strlen($before);
        $comments = substr_count($this->source, '%%');
        $this->allowed = $comments <= self::COMMENTS || $comments * strlen($this->source) <= self::BYTES;
    }

    /**
     * Whether a label holds the start of a comment, or null where the parse cannot tell.
     *
     * @param int $start The offset of the comment in the document.
     * @param int $end
     */
    public function isInLabel(int $start, int $end): ?bool
    {
        if (!$this->allowed) {
            return null;
        }
        $start -= $this->shift;
        $end = min($end - $this->shift, strlen($this->source));
        // With the percent signs changed no comment starts in the text.
        $text = str_replace('%%', 'xx', substr($this->source, $start, $end - $start));
        $content = $this->content(Carve::parse(substr_replace($this->source, $text, $start, $end - $start)));

        return $content === null ? null : $this->holdsLabel($content, $start);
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
        $close = $this->lastClose($start, $at);

        // C2-I-076: a label holds no `]`, so it starts behind the last one before the comment.
        return $node instanceof FootnoteRef
            ? $close === null
            : ($node instanceof Link || $node instanceof Image) && $node->refForm === RefForm::Full
                && $close !== null && $this->source[$close + 1] === '[';
    }

    /**
     * The last `]` between two bytes that no backslash escapes, or null.
     */
    private function lastClose(int $from, int $to): ?int
    {
        $close = $to;
        do {
            $close = strrpos(substr($this->source, $from, $close - $from), ']');
            $close = $close === false ? null : $from + $close;
        } while ($close !== null && Support::escaped($this->source, $close));

        return $close;
    }
}
