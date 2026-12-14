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
        $fence = $this->contentColumn($lines, $start, $source);
        if ($fence === null) {
            return;
        }
        $content = explode("\n", $code->getContent());
        $changed = false;
        foreach ($content as $at => $text) {
            $line = $start + 1 + $at;
            if ($line >= $start + $consumed) {
                break;
            }
            $kept = $this->keptText($lines, $line, $source, $fence, $text);
            if ($kept !== null && $kept !== $text) {
                $content[$at] = $kept;
                $changed = true;
            }
        }
        if ($changed) {
            $code->setContent(implode("\n", $content));
        }
    }

    /**
     * The code line djot.js reads from body line `$line`: its source from the fence column on, or from its first
     * non-space when that comes first. Null where the source does not tell.
     *
     * @param array<string> $lines
     * @param int $line
     * @param \Closure(int): int $source
     * @param int $fence The source column of the opening fence.
     * @param string $text The line as the library read it.
     */
    private function keptText(array $lines, int $line, Closure $source, int $fence, string $text): ?string
    {
        $first = $this->contentColumn($lines, $line, $source);
        $raw = $this->sourceLines[$source($line)] ?? null;
        if ($first === null || $raw === null) {
            return null;
        }
        $from = min($fence, $first);
        // djot.js gives back every column past the fence, quote markers included (carve-php#7111).
        if (strspn($raw, " \t>", $from) < $first - $from) {
            return null;
        }

        return ltrim(substr($raw, $first), " \t") === ltrim($text, " \t") ? substr($raw, $from) : null;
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
     * Brings the block's lines back in step with the source. carve-php#7061: the library puts a blank line of its own
     * between an item's lines and a marker-line sublist's region, which can fall inside a fence opened in the item; a
     * line with no source line is not code. carve-php#7096: the library's list reader can fold a run of blank lines
     * inside the fence into one; the blank source lines between two code lines are all code.
     *
     * @param \Djot\Node\Block\CodeBlock|\Djot\Node\Block\RawBlock $block The block read from `$lines[$start]` on.
     * @param array<string> $lines
     * @param int $start
     * @param int $consumed
     * @param \Closure(int): int $source
     */
    public function resyncLines(CodeBlock|RawBlock $block, array $lines, int $start, int $consumed, Closure $source): void
    {
        $content = explode("\n", $block->getContent());
        $kept = [];
        $previous = $source($start);
        $column = $this->contentColumn($lines, $start, $source) ?? strspn($lines[$start], ' ');
        foreach ($content as $at => $text) {
            $line = $start + 1 + $at;
            if ($line >= $start + $consumed) {
                $kept[] = $text;

                continue;
            }
            $from = $source($line);
            if ($text === '' && $lines[$line] === '' && $from < 0) {
                continue;
            }
            if ($from >= 0) {
                array_push($kept, ...$this->foldedBlanks($previous, $from, $column));
                $previous = $from;
            }
            $kept[] = $text;
        }
        if ($kept !== $content) {
            $block->setContent(implode("\n", $kept));
        }
    }

    /**
     * The code lines of the source lines strictly between `$from` and `$to` when all are blank, else none.
     *
     * @param int $from
     * @param int $to
     * @param int $column The source column of the opening fence.
     *
     * @return array<string>
     */
    private function foldedBlanks(int $from, int $to, int $column): array
    {
        $blanks = [];
        for ($at = $from + 1; $from >= 0 && $at < $to; $at++) {
            $raw = $this->sourceLines[$at] ?? 'x';
            if (strspn($raw, " \t") !== strlen($raw)) {
                return [];
            }
            $blanks[] = (string)substr($raw, $column);
        }

        return $blanks;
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
        $prefix = $this->contentColumn($lines, $last, $source);
        $column = $this->contentColumn($lines, $start, $source);
        if ($last !== count($lines) - 1 || $at < 0 || $prefix === null || $column === null) {
            return;
        }
        $quotes = substr_count(substr($this->sourceLines[$at], 0, $prefix), '>');
        $blank = '/\A[ \t]*+(?:>[ \t]*+){' . $quotes . '}\z/';
        $tail = '';
        while (preg_match($blank, $this->sourceLines[++$at] ?? 'x') === 1) {
            $spaces = (string)substr($this->sourceLines[$at], $column);
            $tail .= (strspn($spaces, " \t") === strlen($spaces) ? $spaces : '') . "\n";
        }
        $content = $block->getContent();
        // The library adds one empty payload line for a whitespace-only final source line.
        // That line already supplies the separator before the synthetic closer.
        $lastSource = $source($last);
        $final = $this->sourceLines[$lastSource] ?? null;
        $opener = $this->sourceLines[$source($start)] ?? '';
        $container = preg_match('/\A[ \t]*(?:>[ \t]*|[-+*][ \t]+|[0-9]+[.)][ \t]+)+[`~]{3}/', $opener) === 1;
        if (
            $container && $tail === '' && $final !== null && $lastSource >= count($this->sourceLines) - 2
            && preg_match($blank, $final) === 1 && str_ends_with($content, "\n\n")
        ) {
            $content = substr($content, 0, -1);
        }
        $block->setContent($content . $tail);
    }

    /**
     * The source column of the body line's first non-space, null where the line is not the tail of its source line.
     * A quote line moved to its source column (DjotQuoteColumns) carries white space its source holds as markers.
     *
     * @param array<string> $lines
     * @param int $line
     * @param \Closure(int): int $source
     */
    private function contentColumn(array $lines, int $line, Closure $source): ?int
    {
        $content = ltrim($lines[$line] ?? '', " \t");
        $raw = $this->sourceLines[$source($line)] ?? null;
        if (!isset($lines[$line]) || $raw === null || !str_ends_with(strtr($raw, "\t", ' '), strtr($content, "\t", ' '))) {
            return null;
        }

        return strlen($raw) - strlen($content);
    }
}
