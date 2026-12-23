<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Lint;

/**
 * C2-B-234: where the marker of a heading, a caption or a term stands. The block holds only lines indented past it.
 *
 * @internal
 */
final readonly class LabelIndent
{
    private int $quotes;

    private int $column;

    /**
     * @param string $source
     * @param \MarkupCarve\Carve\Lint\Layout $layout
     * @param int $text Where the text behind the marker starts.
     */
    public function __construct(private string $source, private Layout $layout, int $text)
    {
        $feed = strrpos($source, "\n", $text - strlen($source) - 1);
        $line = $feed === false ? 0 : $feed + 1;
        $before = substr($source, $line, $text - $line);
        $this->quotes = substr_count($before, '>');
        $this->column = $layout->columnOf($line + strlen(rtrim(rtrim($before, " \t"), '=#^:')), $this->quotes);
    }

    /**
     * Whether the comment of a comment-only line would, as text, end the block.
     */
    public function endsAt(int $line): bool
    {
        $before = substr($this->source, $line, strspn($this->source, " \t>", $line));
        $comment = $line + strlen($before);
        $quotes = substr_count($before, '>');
        // A `>` more than the open quotes have is text.
        if (substr($this->source, $comment, 2) !== '%%' || $quotes > $this->quotes) {
            return false;
        }

        return $quotes < $this->quotes || $this->layout->columnOf($comment, $quotes) <= $this->column;
    }
}
