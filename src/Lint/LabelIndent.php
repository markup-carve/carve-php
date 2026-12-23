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
    private const PREFIX = '/^(?:[ ]*+(?:>|[-*:](?=[ ])|\w++[.)]|\[[ -=?-~]\]|\[\^[^\]\\\\>\x80-\xFF]*+\]:))*+[ ]*+[=#^:]++[ \t]*+\z/';

    /**
     * What stands before the marker, or null where its column is not known.
     */
    private ?string $before;

    /**
     * @param string $source
     * @param int $text Where the text behind the marker starts.
     */
    public function __construct(private string $source, int $text)
    {
        $feed = strrpos($source, "\n", $text - strlen($source) - 1);
        $line = $feed === false ? 0 : $feed + 1;
        $before = substr($source, $line, $text - $line);
        $this->before = preg_match(self::PREFIX, $before) === 1 ? rtrim(rtrim($before, " \t"), '=#^:') : null;
    }

    /**
     * Whether the comment of a comment-only line would, as text, end the block, or null where that is not known.
     */
    public function endsAt(int $line): ?bool
    {
        $before = substr($this->source, $line, strspn($this->source, " \t>", $line));
        if (substr($this->source, $line + strlen($before), 2) !== '%%') {
            return false;
        }
        if ($this->before === null || str_contains($before, "\t")) {
            return null;
        }
        $extra = substr_count($before, '>') - substr_count($this->before, '>');
        if ($extra > 0) {
            // Behind the indent of the block a `>` is text. Elsewhere an attached block may stand in a quote of its host.
            return !str_contains($this->before, '>') && strspn($before, ' ') > strlen($this->before) ? false : null;
        }

        return $extra < 0 || $this->width($before) <= $this->width($this->before);
    }

    /**
     * The width behind the last quote mark and its space.
     */
    private function width(string $before): int
    {
        $quote = strrpos($before, '>');

        return $quote === false ? strlen($before) : max(0, strlen($before) - $quote - 2);
    }
}
