<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

/**
 * The content of a caption in the HTML of its block. That of a table stands before its cells, any other last in its
 * figure, on a line of its own.
 *
 * @internal
 */
final readonly class DiffCaptionHtml
{
    /**
     * @var array{int, int}|null The start and the end of the content.
     */
    private ?array $place;

    public function __construct(private string $html, bool $table)
    {
        $this->place = $table ? $this->inTable() : $this->inFigure();
    }

    public function end(): ?int
    {
        return $this->place[1] ?? null;
    }

    /**
     * Null where the HTML has no caption.
     */
    public function content(): ?string
    {
        return $this->place === null ? null : substr($this->html, $this->place[0], $this->place[1] - $this->place[0]);
    }

    /**
     * The HTML of the block with other content in its caption.
     */
    public function with(string $content): string
    {
        return $this->place === null ? $this->html
            : substr($this->html, 0, $this->place[0]) . $content . substr($this->html, $this->place[1]);
    }

    /**
     * @return array{int, int}|null
     */
    private function inFigure(): ?array
    {
        $open = strrpos($this->html, "\n  <figcaption");
        $start = $open === false ? false : strpos($this->html, '>', $open);
        $end = strrpos($this->html, '</figcaption>');

        return $start === false || $end === false || $end < $start ? null : [$start + 1, $end];
    }

    /**
     * @return array{int, int}|null
     */
    private function inTable(): ?array
    {
        $open = strpos($this->html, '>');
        if ($open === false || !str_starts_with(substr($this->html, $open + 1, 11), "\n  <caption")) {
            return null;
        }
        $start = strpos($this->html, '>', $open + 1);
        // Raw HTML in a caption can hold `</caption>` too, but what follows it is no line of the table.
        $end = '~</caption>(?=\n(?: {2}<(?:colgroup|thead|tbody|tfoot)[ >]|</table>))~';

        return $start !== false && preg_match($end, $this->html, $found, PREG_OFFSET_CAPTURE, $start + 1)
            ? [$start + 1, $found[0][1]] : null;
    }
}
