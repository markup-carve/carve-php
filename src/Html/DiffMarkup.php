<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

/**
 * C2-H-220 to C2-H-222: the string edits a diff makes on rendered fragments.
 *
 * @internal
 */
final class DiffMarkup
{
    /**
     * @var string
     */
    private const INS = '<ins class="carve-diff">';

    /**
     * @var string
     */
    private const DEL = '<del class="carve-diff">';

    public static function inert(string $html): string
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
    public static function replaced(string $before, string $after): string
    {
        $marks = [self::mark('old', $before, true), self::mark('new', $after, true)];

        return implode("\n", array_filter($marks, static fn (string $html): bool => $html !== ''));
    }

    public static function mark(string $kind, string $html, bool $block = false): string
    {
        if ($html === '') {
            return '';
        }
        $open = $kind === 'old' ? self::DEL : self::INS;
        $close = $kind === 'old' ? '</del>' : '</ins>';
        if (!$block) {
            return $open . $html . $close;
        }

        return $open . "\n" . self::indent($html, 1) . "\n" . $close;
    }

    /**
     * The block lines of `$html` moved by `$level` steps; text lines and code content keep their column (C2-H-009).
     */
    public static function indent(string $html, int $level): string
    {
        return (new DiffLayout())->indent($html, $level);
    }

    public static function inside(string $html): string
    {
        $start = strpos($html, '>');
        $end = strrpos($html, '</');

        return $start !== false && $end !== false && $end > $start ? substr($html, $start + 1, $end - $start - 1) : $html;
    }

    public static function withInside(string $html, string $value): string
    {
        $start = strpos($html, '>');
        $end = strrpos($html, '</');

        return $start !== false && $end !== false && $end > $start
            ? substr($html, 0, $start + 1) . $value . substr($html, $end) : $html;
    }

    public static function replaceText(string $html, string $body): string
    {
        if (!preg_match('/<(p|h[1-6]|li|dt|dd)\b[^>]*>/', $html, $match, PREG_OFFSET_CAPTURE)) {
            return self::withInside($html, $body);
        }
        $tag = $match[1][0];
        $start = $match[0][1] + strlen($match[0][0]);
        $end = strpos($html, '</' . $tag . '>', $start);

        return $end === false ? $html : substr($html, 0, $start) . $body . substr($html, $end);
    }

    /**
     * The item's text, after the checkbox of a task item.
     */
    public static function replaceItemText(string $html, string $value, bool $task): string
    {
        if (!$task || !preg_match('/<input\b[^>]*>/', $html, $control, PREG_OFFSET_CAPTURE)) {
            return self::replaceText($html, $value);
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

    public static function withoutNotes(string $html): string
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
    public static function pairInside(string $before, string $after): string
    {
        return self::withInside($after, self::mark('old', self::inside($before)) . self::mark('new', self::inside($after)));
    }
}
