<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * Whether the lines of a container so far end in a block attribute group. djot.js reads such a group as a block of its
 * own, also while it is open, so no lazy line continues it.
 *
 * @internal
 */
final class DjotOpenRun
{
    private ?string $state = null;

    private bool $complete = false;

    private int $indent = 0;

    /**
     * Whether a block can start on the next line: not below the text of a paragraph.
     */
    private bool $fresh = true;

    /**
     * @var array<int, int|null> The open containers: the column of the marker of a list item or note, null for a quote.
     */
    private array $containers = [];

    private int $column = 0;

    public function __construct(private readonly DjotListParser $lists)
    {
    }

    /**
     * Whether the last line belongs to a group, open or complete.
     */
    public function endsInGroup(): bool
    {
        return $this->state !== null || $this->complete;
    }

    /**
     * @param string $line A line without the markers of the container.
     */
    public function read(string $line): void
    {
        $this->complete = false;
        $this->column = 0;
        $matched = 0;
        $open = count($this->containers);
        $text = $this->indented($line);
        while ($matched < $open && $this->continues($this->containers[$matched], $text)) {
            $matched++;
        }
        $inside = $matched === $open;
        if ($text === '') {
            array_splice($this->containers, $matched);
            $this->state = null;
            $this->fresh = true;

            return;
        }
        if ($inside && $this->state !== null && $this->column > $this->indent) {
            $this->feed($this->state, $text, 0);

            return;
        }
        $lazy = $this->state === null && !$this->fresh;
        $this->state = null;
        $this->fresh = false;
        if ($inside && $lazy) {
            return;
        }
        $opened = $this->opened($text);
        if ($lazy && $opened === [] && !str_starts_with($text, '{')) {
            return;
        }
        $this->containers = [...array_slice($this->containers, 0, $matched), ...$opened];
        $this->fresh = $text === '';
        if (str_starts_with($text, '{')) {
            $this->indent = $this->column;
            $this->feed('scan', $text, 1);
        }
    }

    /**
     * The text after the leading whitespace, whose width goes to the column.
     */
    private function indented(string $line): string
    {
        $text = ltrim($line, " \t");
        $this->column += strlen($line) - strlen($text);

        return trim($text) === '' ? '' : $text;
    }

    /**
     * Whether the line continues a container; the marker of a quote is taken off the text.
     */
    private function continues(?int $item, string &$text): bool
    {
        if ($item !== null) {
            return $text === '' || $this->column > $item;
        }
        if (preg_match('/^>(?=[ \t]|$)/', $text) !== 1) {
            return false;
        }
        $this->column++;
        $text = $this->indented(substr($text, 1));

        return true;
    }

    /**
     * The containers that open at the start of the text; their markers are taken off.
     *
     * @return array<int, int|null>
     */
    private function opened(string &$text): array
    {
        $opened = [];
        while ($text !== '') {
            $column = $this->column;
            if ($this->continues(null, $text)) {
                $opened[] = null;

                continue;
            }
            $content = preg_match('/\A\[\^[^\]]+\]:(?=[ \t]|\z)/', $text, $note) === 1
                ? substr($text, strlen($note[0])) : ($this->lists->parseListItemMarker($text)['content'] ?? null);
            if ($content === null) {
                break;
            }
            $this->column += strlen($text) - strlen($content);
            $text = $this->indented($content);
            $opened[] = $column;
        }

        return $opened;
    }

    private function feed(string $state, string $text, int $at): void
    {
        [$state, $end] = DjotAttributeOpener::advance($state, $text . "\n", $at);
        $this->state = $state === 'done' || $state === 'fail' ? null : $state;
        $this->complete = $state === 'done' && trim(substr($text, $end + 1)) === '';
        $this->fresh = $this->complete;
    }
}
