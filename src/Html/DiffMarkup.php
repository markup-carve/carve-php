<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Html\Typed\Diff\DiffLayout;
use MarkupCarve\Carve\Html\Typed\Diff\DiffMarkup as TypedDiffMarkup;

/**
 * C2-H-220 to C2-H-222: the string edits a diff makes on rendered fragments.
 *
 * @internal
 */
final readonly class DiffMarkup
{
    /**
     * @var string
     */
    private const INS = '<ins class="carve-diff">';

    /**
     * @var string
     */
    private const DEL = '<del class="carve-diff">';

    public function inert(string $html): string
    {
        return preg_replace_callback(
            '/<[A-Za-z][^>]*>/',
            static fn (array $m): string => preg_replace(
                '/\s(?:id|name|data-carve-[\w-]+|data-source-[\w-]+)="[^"]*"/',
                '',
                $m[0],
            ) ?? $m[0],
            $html,
        ) ?? $html;
    }

    /**
     * A replaced block: an empty side (a block that renders nothing) writes no line.
     */
    public function replaced(string $before, string $after): string
    {
        $marks = [$this->mark('old', $before, true), $this->mark('new', $after, true)];

        return implode("\n", array_filter($marks, static fn (string $html): bool => $html !== ''));
    }

    public function hasMarks(string $html): bool
    {
        return str_contains($html, self::INS) || str_contains($html, self::DEL);
    }

    public function mark(string $kind, string $html, bool $block = false): string
    {
        if ($html === '') {
            return '';
        }
        $open = $kind === 'old' ? self::DEL : self::INS;
        $close = $kind === 'old' ? '</del>' : '</ins>';
        if (!$block) {
            return $open . $html . $close;
        }

        return $open . "\n" . $this->indent($html, 1) . "\n" . $close;
    }

    /**
     * Tag lines move by `$level` steps; text lines and a code block's `</code>` keep their column (C2-H-009).
     */
    public function indent(string $html, int $level): string
    {
        return (new DiffLayout())->indent($html, $level);
    }

    /**
     * The text of a rendered paragraph, without the blocks of a long description behind it (C2-H-080).
     */
    public function paragraphText(string $html): string
    {
        $end = strpos($html, "</p>\n");

        return $this->inside($end === false ? $html : substr($html, 0, $end + strlen('</p>')));
    }

    public function inside(string $html): string
    {
        $start = strpos($html, '>');
        $end = strrpos($html, '</');

        return $start !== false && $end !== false && $end > $start ? substr($html, $start + 1, $end - $start - 1) : $html;
    }

    /**
     * Whether two lone images are the same beside their captions and figures: a resolved source is no field of the tree.
     */
    public function sameImage(string $before, string $after): bool
    {
        $image = fn (string $html): string => trim(preg_replace(
            ['~<figcaption\b.*</figcaption>~s', '~</?figure\b[^>]*>~'],
            '',
            $this->inert($html),
        ) ?? $html);

        return $image($before) === $image($after);
    }

    public function withInside(string $html, string $value): string
    {
        $start = strpos($html, '>');
        $end = strrpos($html, '</');

        return $start !== false && $end !== false && $end > $start
            ? substr($html, 0, $start + 1) . $value . substr($html, $end) : $html;
    }

    /**
     * The text of a cell that holds a paragraph. C2-H-200: in a supplied tree it keeps its own element.
     */
    public function withParagraphText(string $html, string $text): string
    {
        $content = $this->inside($html);

        return $this->withInside($html, preg_match('/^<p[\s>]/', $content) ? $this->withInside($content, $text) : $text);
    }

    /**
     * A table cell on one side only. An empty one is marked too, since its element stays.
     */
    public function markCell(string $kind, string $html): string
    {
        $inside = $this->inside($html);
        $empty = $kind === 'old' ? self::DEL . '</del>' : self::INS . '</ins>';

        return $this->withInside($html, $inside === '' ? $empty : $this->mark($kind, $inside));
    }

    public function replaceText(string $html, string $body): string
    {
        return (new TypedDiffMarkup())->replaceText($html, $body);
    }

    /**
     * The item's text, after the checkbox of a task item.
     */
    public function replaceItemText(string $html, string $value, bool $task): string
    {
        // A loose item keeps its `<p>`: only the paragraph's content is replaced (C2-H-221).
        $pattern = $task ? '/^<li\b[^>]*>(?:<input\b[^>]*>)?\s*(<p\b[^>]*>)?/' : '/^<li\b[^>]*>\s*(<p\b[^>]*>)?/';
        if (!preg_match($pattern, $html, $head)) {
            return $this->replaceText($html, $value);
        }
        $start = strlen($head[0]);
        $paragraph = ($head[1] ?? '') === '' ? false : strpos($html, '</p>', $start);
        $end = $paragraph === false ? strrpos($html, '</li>') : $paragraph;

        return $end === false || $end < $start ? $html : substr($html, 0, $start) . $value . substr($html, $end);
    }

    /**
     * The old content deleted and the new one inserted inside the after element.
     */
    public function pairInside(string $before, string $after): string
    {
        return $this->withInside($after, $this->mark('old', $this->inside($before)) . $this->mark('new', $this->inside($after)));
    }

    /**
     * C2-H-219: a deleted `<li>` still takes a number, so a later live item states its after-list ordinal.
     */
    public function liveOrdinal(string $item, int $ordinal): string
    {
        return preg_replace('/^<li\b(?![^>]*\svalue=)/', '<li value="' . $ordinal . '"', $item, 1) ?? $item;
    }

    /**
     * The first match of `$pattern` replaced by `$text` taken literally, so a `$1` in it is not a backreference.
     */
    public function replaceFirst(string $pattern, string $html, string $text): string
    {
        return preg_replace_callback($pattern, static fn (): string => $text, $html, 1) ?? $html;
    }
}
