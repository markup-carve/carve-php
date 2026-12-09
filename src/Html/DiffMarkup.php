<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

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
        return preg_replace('/^(?=[^\S\n]*<)(?!<\/code>)/m', str_repeat('  ', $level), $html) ?? $html;
    }

    public function inside(string $html): string
    {
        $start = strpos($html, '>');
        $end = strrpos($html, '</');

        return $start !== false && $end !== false && $end > $start ? substr($html, $start + 1, $end - $start - 1) : $html;
    }

    public function withInside(string $html, string $value): string
    {
        $start = strpos($html, '>');
        $end = strrpos($html, '</');

        return $start !== false && $end !== false && $end > $start
            ? substr($html, 0, $start + 1) . $value . substr($html, $end) : $html;
    }

    public function replaceText(string $html, string $body): string
    {
        if (!preg_match('/<(p|h[1-6]|li|dt|dd)\b[^>]*>/', $html, $match, PREG_OFFSET_CAPTURE)) {
            return $this->withInside($html, $body);
        }
        $tag = $match[1][0];
        $start = $match[0][1] + strlen($match[0][0]);
        $end = strpos($html, '</' . $tag . '>', $start);

        return $end === false ? $html : substr($html, 0, $start) . $body . substr($html, $end);
    }

    /**
     * The item's text, after the checkbox of a task item.
     */
    public function replaceItemText(string $html, string $value, bool $task): string
    {
        if (!$task || !preg_match('/<input\b[^>]*>/', $html, $control, PREG_OFFSET_CAPTURE)) {
            return $this->replaceText($html, $value);
        }
        $start = $control[0][1] + strlen($control[0][0]);
        $paragraph = strpos($html, '</p>', $start);
        $item = (int)strrpos($html, '</li>');
        $end = $paragraph === false ? $item : min($paragraph, $item);
        if ($end < $start) {
            return $html;
        }
        preg_match('/^\s*/', substr($html, $start, $end - $start), $spacing);

        return substr($html, 0, $start) . ($spacing[0] ?? '') . $value . substr($html, $end);
    }

    public function withoutNotes(string $html): string
    {
        $start = strrpos($html, '<section role="doc-endnotes"');
        if ($start === false) {
            return $html;
        }
        $end = strpos($html, '</section>', $start);

        return $end === false ? $html : rtrim(substr($html, 0, $start)) . substr($html, $end + 10);
    }

    /**
     * The old content deleted and the new one inserted inside the after element.
     */
    public function pairInside(string $before, string $after): string
    {
        return $this->withInside($after, $this->mark('old', $this->inside($before)) . $this->mark('new', $this->inside($after)));
    }
}
