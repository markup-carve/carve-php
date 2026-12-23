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
        // A `>` in the key of a footnote is no quote mark.
        $before = preg_replace_callback(
            '/\[[^\]]*\]:/',
            static fn (array $key): string => str_repeat('x', strlen($key[0])),
            substr($source, $line, $text - $line),
        ) ?? '';
        $this->quotes = substr_count($before, '>');
        $this->column = $this->columnBehind($line, rtrim(rtrim($before, " \t"), '=#^:'));
    }

    /**
     * Whether the comment of a comment-only line would, as text, end the block.
     */
    public function endsAt(int $line): bool
    {
        $before = substr($this->source, $line, strspn($this->source, " \t>", $line));
        $quotes = substr_count($before, '>');
        // A `>` more than the open quotes have is text.
        if (substr($this->source, $line + strlen($before), 2) !== '%%' || $quotes > $this->quotes) {
            return false;
        }

        return $quotes < $this->quotes || $this->columnBehind($line, $before) <= $this->column;
    }

    /**
     * The column behind the start of a line, counted from the content of its last quote mark.
     */
    private function columnBehind(int $line, string $before): int
    {
        $quote = strrpos($before, '>');
        $origin = $quote === false ? 0 : $this->layout->columnOf($line + $quote + 1, 0) + 1;

        return $this->layout->columnOf($line + strlen($before), 0) - $origin;
    }
}
