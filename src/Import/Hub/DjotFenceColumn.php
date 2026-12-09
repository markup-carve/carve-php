<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Closure;
use Djot\Node\Block\CodeBlock;
use Djot\Node\Block\RawBlock;

/**
 * carve-php#6937: djot.js strips a code line's indentation up to the source column of its opening fence. The library
 * strips an item's later lines only to its two-column bullet base, so a fence opened past a task box (`* [ ] `) or
 * extra marker spaces kept those columns as code indentation. The missing columns are read back from the source.
 * Raw fences follow the same rule (carve-php#6981).
 *
 * @internal
 */
final class DjotFenceColumn
{
    /**
     * @param array<string> $sourceLines The document lines.
     */
    public function __construct(private array $sourceLines)
    {
    }

    /**
     * @param \Djot\Node\Block\CodeBlock|\Djot\Node\Block\RawBlock $code The block read from `$lines[$start]` on.
     * @param array<string> $lines The body lines the block was read from.
     * @param int $start
     * @param int $consumed
     * @param \Closure(int): int $source The document line of a body line, -1 where none.
     */
    public function restore(CodeBlock|RawBlock $code, array $lines, int $start, int $consumed, Closure $source): void
    {
        $opener = $this->prefixWidth($lines, $start, $source);
        if ($opener === null) {
            return;
        }
        $content = explode("\n", $code->getContent());
        $changed = false;
        foreach ($content as $at => $text) {
            $line = $start + 1 + $at;
            if ($line >= $start + $consumed) {
                break;
            }
            $prefix = $this->prefixWidth($lines, $line, $source);
            $extra = $prefix === null ? 0 : min($opener - $prefix, strspn($text, ' '));
            if ($extra > 0) {
                $content[$at] = substr($text, $extra);
                $changed = true;
            }
        }
        if ($changed) {
            $code->setContent(implode("\n", $content));
        }
    }

    /**
     * A body line reaches the library with its leading tabs as spaces; the block's content gets the source tabs back.
     *
     * @param \Djot\Node\Block\CodeBlock|\Djot\Node\Block\RawBlock $block The block read from `$lines[$start]` on.
     * @param array<string> $lines
     * @param int $start
     * @param int $consumed
     * @param \Closure(int): int $source
     */
    public function restoreTabs(CodeBlock|RawBlock $block, array $lines, int $start, int $consumed, Closure $source): void
    {
        $content = explode("\n", $block->getContent());
        $changed = false;
        foreach ($content as $at => $text) {
            $line = $start + 1 + $at;
            $raw = $this->sourceLines[$source($line)] ?? '';
            $length = strlen($text);
            if ($line >= $start + $consumed || $length === 0 || $length > strlen($raw) || !str_contains($raw, "\t")) {
                continue;
            }
            $original = substr($raw, -$length);
            if ($original !== $text && strtr($original, "\t", ' ') === strtr($text, "\t", ' ')) {
                $content[$at] = $original;
                $changed = true;
            }
        }
        if ($changed) {
            $block->setContent(implode("\n", $content));
        }
    }

    /**
     * carve-php#7061: the library puts a blank line of its own between an item's lines and a marker-line sublist's
     * region, which can fall inside a fence opened in the item. A line with no source line is not code.
     *
     * @param \Djot\Node\Block\CodeBlock|\Djot\Node\Block\RawBlock $block The block read from `$lines[$start]` on.
     * @param array<string> $lines
     * @param int $start
     * @param int $consumed
     * @param \Closure(int): int $source
     */
    public function dropInsertedLines(CodeBlock|RawBlock $block, array $lines, int $start, int $consumed, Closure $source): void
    {
        $content = explode("\n", $block->getContent());
        $kept = [];
        foreach ($content as $at => $text) {
            $line = $start + 1 + $at;
            if ($text === '' && $line < $start + $consumed && $lines[$line] === '' && $source($line) < 0) {
                continue;
            }
            $kept[] = $text;
        }
        if (count($kept) !== count($content)) {
            $block->setContent(implode("\n", $kept));
        }
    }

    /**
     * carve-php#6982: an unclosed fence runs to the end of its container and keeps the blank lines inside it, which
     * the library's list and footnote readers trim from the body. Appends the blank source lines after the body's last
     * line that still carry that line's quote markers, with their white space past the fence column.
     *
     * @param \Djot\Node\Block\CodeBlock|\Djot\Node\Block\RawBlock $block An unclosed block read from `$start` to `$last`.
     * @param array<string> $lines
     * @param int $start
     * @param int $last
     * @param \Closure(int): int $source
     */
    public function keepOwnedBlankLines(CodeBlock|RawBlock $block, array $lines, int $start, int $last, Closure $source): void
    {
        $at = $source($last);
        $prefix = $this->prefixWidth($lines, $last, $source);
        $opener = $this->prefixWidth($lines, $start, $source);
        if ($last !== count($lines) - 1 || $at < 0 || $prefix === null || $opener === null) {
            return;
        }
        $column = $opener + strspn($lines[$start], ' ');
        $quotes = substr_count(substr($this->sourceLines[$at], 0, $prefix), '>');
        $blank = '/\A[ \t]*+(?:>[ \t]*+){' . $quotes . '}\z/';
        $tail = '';
        while (preg_match($blank, $this->sourceLines[++$at] ?? 'x') === 1) {
            $spaces = (string)substr($this->sourceLines[$at], $column);
            $tail .= (strspn($spaces, " \t") === strlen($spaces) ? $spaces : '') . "\n";
        }
        $block->setContent($block->getContent() . $tail);
    }

    /**
     * How many source columns the body line `$line` lost to its container prefix, null where unknown.
     *
     * @param array<string> $lines
     * @param int $line
     * @param \Closure(int): int $source
     */
    private function prefixWidth(array $lines, int $line, Closure $source): ?int
    {
        $body = $lines[$line] ?? null;
        $raw = $this->sourceLines[$source($line)] ?? null;
        if ($body === null || $raw === null || !str_ends_with(strtr($raw, "\t", ' '), strtr($body, "\t", ' '))) {
            return null;
        }

        return strlen($raw) - strlen($body);
    }
}
