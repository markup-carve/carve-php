<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use function count;

/**
 * Where the block pass reads the lines of each paragraph, heading, caption and term, which the source alone does not
 * tell. Lint reads the content of a comment again with it (C2-I-077).
 *
 * @internal
 */
final class ContentLines implements Sink
{
    /**
     * @var array<int, bool>
     */
    private const KINDS = [Frame::PARAGRAPH => true, Frame::HEADING => true, Frame::TERM => true, Frame::CAPTION => true];

    /**
     * The start and the end of each line of a content behind the prefixes of its containers, in source order. A content of
     * one line is left out.
     *
     * @var list<array<int>>
     */
    private array $contents = [];

    /**
     * @var list<int> The depth of each content (C2-B-190).
     */
    private array $depths = [];

    private int $depth = 0;

    /**
     * @var array<int, true>
     */
    private array $labelEnds = [];

    public function __construct(string $source)
    {
        (new BlockParser($this))->parse($source);
    }

    public function enter(Frame $frame, Frame $parent): void
    {
        $this->depth += (int)isset(ParseSession::COUNTED[$frame->kind]);
    }

    public function leaf(Frame $frame, Frame $parent): void
    {
        if (count($frame->spans) > 2 && isset(self::KINDS[$frame->kind])) {
            $this->contents[] = $frame->spans;
            $this->depths[] = $this->depth;
        }
    }

    public function exit(Frame $frame): void
    {
        $this->depth -= (int)isset(ParseSession::COUNTED[$frame->kind]);
    }

    public function caption(Frame $caption, Frame $parent, Frame $target): void
    {
        $this->leaf($caption, $parent);
    }

    /**
     * Notes a comment-only line that would, as text, end the open heading, caption or term (C2-B-234).
     */
    public function endLabel(int $comment): void
    {
        $this->labelEnds[$comment] = true;
    }

    public function endsLabel(int $comment): bool
    {
        return isset($this->labelEnds[$comment]);
    }

    /**
     * The content of several lines that holds a byte, or null.
     */
    public function around(int $offset): ?ContentSpans
    {
        $low = 0;
        $high = count($this->contents);
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if ($this->contents[$middle][0] <= $offset) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }
        $spans = $this->contents[$low - 1] ?? null;

        return $spans !== null && $offset < $spans[count($spans) - 1] ? new ContentSpans($spans, $this->depths[$low - 1]) : null;
    }
}
