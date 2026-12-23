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
     * prefix the column is not known.
     *
     * @var string
     */
    private const PREFIX = '/^(?:[ \t]*+(?:>|[-*:]|[0-9]+[.)]|\[[ -~]\]|\[\^[^\]\\\\\x80-\xFF]*+\]:))*+[ \t]*+[=#^:]++[ \t]*+\z/';

    /**
     * The open quotes, or -1 where the column is not known.
     */
    private int $quotes;

    /**
     * What stands between the last quote mark and the marker.
     */
    private string $indent;

    /**
     * @param string $source
     * @param int $text Where the text behind the marker starts.
     */
    public function __construct(private string $source, int $text)
    {
        $feed = strrpos($source, "\n", $text - strlen($source) - 1);
        $line = $feed === false ? 0 : $feed + 1;
        $before = substr($source, $line, $text - $line);
        $isKnown = preg_match(self::PREFIX, $before) === 1;
        // A `>` in a task box or a key is no quote mark.
        $marks = $isKnown ? (preg_replace('/>(?=[^\[\]]*+\])/', 'x', $before) ?? '') : '';
        $this->quotes = $isKnown ? substr_count($marks, '>') : -1;
        $this->indent = $this->behindQuotes(rtrim(rtrim($marks, " \t"), '=#^:'));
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
        $indent = $this->behindQuotes($before);
        if ($quotes < $this->quotes || str_starts_with($this->indent, $indent)) {
            return true;
        }

        // A tab is one to four columns wide.
        return strlen(str_replace("\t", '    ', $indent)) <= strlen($this->indent);
    }

    /**
     * What stands behind the last quote mark and its space.
     */
    private function behindQuotes(string $before): string
    {
        return preg_replace('/^.*> ?/', '', $before) ?? '';
    }
}
