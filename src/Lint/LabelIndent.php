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
    /**
     * The quote marks, item markers, task boxes and footnote keys that may stand before the marker. Behind any other
     * prefix, and behind a tab, the column is not known.
     *
     * @var string
     */
    private const PREFIX = '/^(?:[ ]*+(?:>|[-*:](?=[ ])|\w*+[.)]|\[[ -=?-~]\]|\[\^[ -=?-Z^-~]*+\]:))*+[ ]*+[=#^:]++[ \t]*+\z/';

    /**
     * The quotes that are open at the marker.
     */
    private int $quotes;

    /**
     * The column of the marker behind the last quote mark, or -1 where it is not known.
     */
    private int $column;

    /**
     * Whether an item holds the innermost quote; its indent decides too who owns a line.
     */
    private bool $isQuoteInItem;

    /**
     * @param string $source
     * @param int $text Where the text behind the marker starts.
     */
    public function __construct(private string $source, int $text)
    {
        $feed = strrpos($source, "\n", $text - strlen($source) - 1);
        $line = $feed === false ? 0 : $feed + 1;
        $before = substr($source, $line, $text - $line);
        // Behind a `+` the block stands at the column of its host.
        $isKnown = preg_match(self::PREFIX, $before) === 1 && !str_ends_with(rtrim($this->lineAbove($line)), '+');
        $before = rtrim(rtrim($before, " \t"), '=#^:');
        $this->quotes = substr_count($before, '>');
        $this->column = $isKnown ? $this->width($before) : -1;
        $this->isQuoteInItem = trim(substr($before, 0, (int)strrpos($before, '>')), ' >') !== '';
    }

    /**
     * Whether the comment of a comment-only line would, as text, end the block, or null where that is not known.
     *
     * @param int $line Where its line starts.
     * @param int $comment Where it starts itself.
     */
    public function endsAt(int $line, int $comment): ?bool
    {
        $before = substr($this->source, $line, strspn($this->source, " \t>", $line));
        if ($line + strlen($before) < $comment) {
            return false;
        }
        if ($this->column < 0 || str_contains($before, "\t")) {
            return null;
        }
        $marks = explode('>', $before);
        $isQuoted = count($marks) - 1 >= $this->quotes;
        if (count($marks) - 1 > $this->quotes) {
            // Behind the indent of the block a `>` is text. Elsewhere an attached block may stand in a quote of its host.
            $before = implode('>', array_slice($marks, 0, $this->quotes + 1));
        }
        if ($isQuoted && $this->width($before) > $this->column) {
            return $this->isQuoteInItem ? null : false;
        }

        return count($marks) - 1 > $this->quotes ? null : true;
    }

    /**
     * The width behind the last quote mark and its space.
     */
    private function width(string $before): int
    {
        $quote = strrpos($before, '>');

        return $quote === false ? strlen($before) : max(0, strlen($before) - $quote - 2);
    }

    private function lineAbove(int $line): string
    {
        if ($line < 2) {
            return '';
        }
        $feed = strrpos($this->source, "\n", $line - 2 - strlen($this->source));
        $start = $feed === false ? 0 : $feed + 1;

        return substr($this->source, $start, $line - $start);
    }
}
