<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed\Diff;

/**
 * Moves fragment HTML to the depth render writes it at: only lines of block layout move, inline text lines and the
 * content of a `<pre>` keep column 0, as render writes them.
 *
 * @internal
 */
final readonly class DiffLayout
{
    /**
     * Elements whose content lines are all block lines.
     *
     * @var array<string, true>
     */
    private const BLOCK_PARENTS = [
        'blockquote' => true,
        'colgroup' => true,
        'details' => true,
        'div' => true,
        'dl' => true,
        'figure' => true,
        'aside' => true,
        'nav' => true,
        'ol' => true,
        'section' => true,
        'table' => true,
        'tbody' => true,
        'tfoot' => true,
        'thead' => true,
        'tr' => true,
        'ul' => true,
    ];

    /**
     * Elements that hold inline text or blocks: render writes their block lines indented, their text lines at column 0.
     *
     * @var array<string, true>
     */
    private const MIXED_PARENTS = [
        'caption' => true,
        'dd' => true,
        'dt' => true,
        'figcaption' => true,
        'li' => true,
        'td' => true,
        'th' => true,
    ];

    /**
     * @var array<string, true>
     */
    private const VOID_ELEMENTS = [
        'area' => true,
        'base' => true,
        'br' => true,
        'col' => true,
        'embed' => true,
        'hr' => true,
        'img' => true,
        'input' => true,
        'link' => true,
        'meta' => true,
        'param' => true,
        'source' => true,
        'track' => true,
        'wbr' => true,
    ];

    /**
     * How `track()` names the `div` of a heading below level six (C2-H-021), whose lines are inline text.
     *
     * @var string
     */
    private const HEADING = 'div role="heading"';

    /**
     * @var string
     */
    private const TAG = '~<(/?)([A-Za-z][\w-]*)\b[^>]*?(/?)>~';

    /**
     * @var string
     */
    private const LOW_HEADING = '/ role="heading" aria-level="(?:[7-9]|[1-9]\d+)"/';

    /**
     * The block lines of `$html` moved by `$level` steps of two spaces; a negative level removes them.
     */
    public function indent(string $html, int $level): string
    {
        if ($level === 0) {
            return $html;
        }
        // One line opens inside no element: it moves when it starts with a tag.
        if (!str_contains($html, "\n")) {
            return str_starts_with(ltrim($html), '<') ? $this->move($html, $level) : $html;
        }
        $open = [];
        $lines = explode("\n", $html);
        foreach ($lines as $i => $line) {
            // A line without a tag opens nothing and is never a block line.
            if (!str_contains($line, '<')) {
                continue;
            }
            $block = $this->isBlockLine($line, $open === [] ? null : $open[count($open) - 1]);
            $this->track($lines, $i, $open);
            if ($block) {
                $lines[$i] = $this->move($line, $level);
            }
        }

        return implode("\n", $lines);
    }

    private function move(string $line, int $level): string
    {
        return $level > 0 ? str_repeat('  ', $level) . $line
            : substr($line, min(-2 * $level, strlen($line) - strlen(ltrim($line))));
    }

    /**
     * Whether `$line`, opened inside `$parent`, is a line of block layout and not inline text or `<pre>` content.
     */
    private function isBlockLine(string $line, ?string $parent): bool
    {
        if ($parent === null || isset(self::BLOCK_PARENTS[$parent])) {
            return preg_match('/^\s*</', $line) === 1;
        }
        if (!isset(self::MIXED_PARENTS[$parent])) {
            return false;
        }

        return preg_match('/^\s+</', $line) === 1 || str_starts_with($line, '</' . $parent . '>');
    }

    /**
     * Follows the open elements through a line; the generated `<ins>` and `<del>` markers belong to their parent.
     *
     * @param list<string> $lines
     * @param int $at The place of the line.
     * @param list<string> $open
     */
    private function track(array $lines, int $at, array &$open): void
    {
        $line = $lines[$at];
        preg_match_all(self::TAG, $line, $tags, PREG_SET_ORDER);
        foreach ($tags as [$text, $closing, $tag, $selfClosing]) {
            $name = strtolower($tag);
            if ($name === 'ins' || $name === 'del' || isset(self::VOID_ELEMENTS[$name]) || $selfClosing === '/') {
                continue;
            }
            if ($closing !== '') {
                $this->close($name, str_ends_with($line, $text), $open);

                continue;
            }
            $heading = $name === 'div' && !in_array(self::HEADING, $open, true) && $this->opensHeading($text, $lines, $at);
            $open[] = $heading ? self::HEADING : $name;
        }
    }

    /**
     * @param string $name
     * @param bool $endsLine
     * @param list<string> $open
     */
    private function close(string $name, bool $endsLine, array &$open): void
    {
        // A heading ends its line, and raw HTML in it can leave a div of its own open.
        $heading = $name === 'div' && $endsLine ? array_search(self::HEADING, $open, true) : false;
        $places = $heading !== false ? [$heading] : array_keys($open, $name, true);
        if ($places !== []) {
            $open = array_slice($open, 0, max($places));
        }
    }

    /**
     * Whether the `div` of `$tag` is a heading below level six. An authored `role` gives a block container the same name,
     * but its content starts on the next line, indented, or behind a blank line when it is empty. The first line of a
     * heading can write nothing.
     *
     * @param string $tag
     * @param list<string> $lines
     * @param int $at
     */
    private function opensHeading(string $tag, array $lines, int $at): bool
    {
        if (!str_contains($tag, ' role="heading"')) {
            return false;
        }
        if (!str_ends_with($lines[$at], $tag)) {
            return true;
        }
        if (preg_match(self::LOW_HEADING, $tag) !== 1) {
            return false;
        }
        $next = $at + 1;
        while (($lines[$next] ?? null) === '') {
            $next++;
        }
        $line = $lines[$next] ?? null;

        return $line !== null && preg_match('/^\s/', $line) !== 1 && ($next === $at + 1 || !str_starts_with($line, '</div>'));
    }
}
