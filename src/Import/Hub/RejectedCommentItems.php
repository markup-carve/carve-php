<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * Where a list item ends beside a comment that `RejectedDjotComments` keeps as text.
 *
 * @internal
 */
final class RejectedCommentItems
{
    /**
     * @var string
     */
    private const STYLES = '[-*+:]|\(?(?:[0-9]++|[A-Za-z]|[ivxlcdm]++|[IVXLCDM]++)[.)]';

    /**
     * A marker in the styles of Djot, with its task box.
     *
     * @var string
     */
    private const MARKER = '/\G[ \t]*+(?<marker>' . self::STYLES . ')(?:(?<=[-*+]) \[[ xX]\])?(?:[ \t]++|\r?\z)/';

    /**
     * A rest that opens no paragraph: nothing, a heading, a thematic break or a comment on one line.
     *
     * @var string
     */
    private const NO_TEXT = '/\G[ \t]*+(?:#{1,6}(?:[ \t]|\r?\z)|(?:[*-][ \t]*+){3,}\r?\z|\{%[^%}]*+%}[ \t]*+\r?\z|\r?\z)/';

    /**
     * The columns of the open item markers, outermost first.
     *
     * @var list<int>
     */
    private array $items = [];

    private bool $text = false;

    /**
     * As djot.js, a marker behind the text of an item is text too, unless it stands no deeper than an open marker.
     *
     * @param string $line
     *
     * @return bool Whether the line opens an item.
     */
    public function opens(string $line): bool
    {
        if (trim($line) === '') {
            $this->text = false;

            return false;
        }
        while (!$this->text && $this->innermost() >= strspn($line, " \t")) {
            array_pop($this->items);
        }
        $at = 0;
        $opens = false;
        while (
            preg_match(self::MARKER, $line, $match, PREG_OFFSET_CAPTURE, $at) === 1
            && (!$this->text || $match['marker'][1] <= $this->innermost())
        ) {
            while ($this->innermost() >= $match['marker'][1]) {
                array_pop($this->items);
            }
            $this->items[] = $match['marker'][1];
            $this->text = false;
            $opens = true;
            $at = $match[0][1] + strlen($match[0][0]);
        }
        $this->text = $this->text || preg_match(self::NO_TEXT, $line, offset: $at) !== 1;

        return $opens;
    }

    /**
     * A line of a fence stays as it is, and a fence interrupts no text. Any other line that is settled early is text.
     */
    public function early(string $line, string $written): void
    {
        if ($written !== $line) {
            $this->opens($written);
        }
    }

    /**
     * A line of a comment that stays one ends the text in front.
     */
    public function comment(): void
    {
        $this->text = false;
    }

    private function innermost(): int
    {
        return $this->items === [] ? -1 : $this->items[array_key_last($this->items)];
    }

    /**
     * The list ends.
     *
     * @param bool $text Whether the line at hand is text behind it.
     */
    public function leave(bool $text): void
    {
        $this->items = [];
        $this->text = $text;
    }

    public function leaves(string $line): bool
    {
        return $line !== '' && $line[0] !== ' ' && $line[0] !== "\t" && !str_starts_with($line, '{%');
    }

    /**
     * As djot.js, no lazy line continues the open comment of an item, so a line left of the item follows the list.
     *
     * @param array<string> $lines
     * @param int $refusal
     * @param bool $inItem
     *
     * @return int|null The line that ends the item.
     */
    public function end(array $lines, int $refusal, bool $inItem): ?int
    {
        return $inItem && preg_match('/\A(?:[ \t>]|\r?\z|(?:' . self::STYLES . ')(?:[ \t]|\r?\z))/', $lines[$refusal] ?? '') !== 1
            ? $refusal : null;
    }
}
