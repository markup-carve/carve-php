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
        $lines = explode("\n", $html);
        $open = new OpenElements($lines);
        foreach ($lines as $i => $line) {
            // A line without a tag opens nothing and is never a block line.
            if (!str_contains($line, '<')) {
                continue;
            }
            $block = !$open->inHeadingText() && $this->isBlockLine($line, $open->parent());
            $open->follow($i);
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
}
