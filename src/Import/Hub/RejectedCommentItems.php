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
     * @param bool $apart Whether the line follows the list that was open.
     *
     * @return bool Whether the line opens an item.
     */
    public function opens(string $line, bool $apart): bool
    {
        if (trim($line) === '') {
            $this->text = false;

            return false;
        }
        if ($apart || (!$this->text && $this->leaves($line))) {
            $this->items = [];
            $this->text = false;
        }
        $at = 0;
        $opens = false;
        while (
            preg_match('/\G[ \t]*+(?<marker>[-*+:]|\(?[0-9A-Za-z]++[.)])(?:[ \t]++|\r?\z)/', $line, $match, PREG_OFFSET_CAPTURE, $at) === 1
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
        $this->text = $this->text || trim(substr($line, $at)) !== '';

        return $opens;
    }

    private function innermost(): int
    {
        return $this->items === [] ? -1 : $this->items[array_key_last($this->items)];
    }

    /**
     * The list ends, and the line at hand is text behind it.
     */
    public function leave(): void
    {
        $this->items = [];
        $this->text = true;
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
        return $inItem && preg_match('/\A(?:[ \t>]|\r?\z|(?:[-*+:]|\(?[0-9A-Za-z]+[.)])(?:[ \t]|\r?\z))/', $lines[$refusal] ?? '') !== 1
            ? $refusal : null;
    }
}
