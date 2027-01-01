<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Closure;
use Djot\Node\Block\CodeBlock;

/**
 * Code lines the library changes, read back from the source as djot.js keeps them.
 *
 * carve#7835: the library empties a white-space-only line in some item bodies (the region of a marker-line sublist),
 * so a code line loses its spaces past the fence column. djot.js keeps them; they are read back from the source.
 *
 * @internal
 */
final class DjotCodeLines
{
    /**
     * @param array<string> $sourceLines The document lines.
     */
    public function __construct(private array $sourceLines)
    {
    }

    /**
     * @param \Djot\Node\Block\CodeBlock $code The block read from `$lines[$start]` on.
     * @param array<string> $lines The body lines the block was read from.
     * @param int $start
     * @param int $consumed
     * @param \Closure(int): int $source The document line of a body line, -1 where none.
     * @param int $indent The indentation of the opening fence in its body line.
     */
    public function restore(CodeBlock $code, array $lines, int $start, int $consumed, Closure $source, int $indent): void
    {
        $opener = $this->sourceLines[$source($start)] ?? null;
        if ($opener === null) {
            return;
        }
        // The body line is the source line after its container prefix.
        $column = strlen($opener) - strlen($lines[$start]) + $indent;
        if ($column < 0 || !str_ends_with(strtr($opener, "\t", ' '), strtr($lines[$start], "\t", ' '))) {
            return;
        }
        $content = explode("\n", $code->getContent());
        $changed = false;
        foreach ($content as $at => $text) {
            $line = $start + 1 + $at;
            $kept = $line < $start + $consumed ? $this->authored($text, $this->sourceLines[$source($line)] ?? '') : null;
            if ($kept !== null) {
                $content[$at] = $kept;
                $changed = true;

                continue;
            }
            if ($text !== '' || $line >= $start + $consumed || ($lines[$line] ?? null) !== '') {
                continue;
            }
            $raw = $this->sourceLines[$source($line)] ?? '';
            $tail = (string)substr($raw, $column);
            // Only a blank line of the source, under any quote markers.
            if ($tail !== '' && strspn($tail, ' ') === strlen($tail) && strspn($raw, " \t>") === strlen($raw)) {
                $content[$at] = $tail;
                $changed = true;
            }
        }
        if ($changed) {
            $code->setContent(implode("\n", $content));
        }
    }

    /**
     * The library writes spaces for the quote markers right of the fence column; djot.js reads them as code
     * (carve-php#7111). Null where the source holds the line as it is.
     */
    private function authored(string $text, string $source): ?string
    {
        $lead = strspn($text, ' ');
        $length = strlen($text);
        if ($lead === 0 || $lead === $length || $length > strlen($source) || str_ends_with($source, $text)) {
            return null;
        }
        $authored = substr($source, -$length);

        return strspn($authored, " \t>", 0, $lead) === $lead && substr($authored, $lead) === substr($text, $lead) ? $authored : null;
    }

    /**
     * carve-php#6982: an unclosed fence runs to the end of its container and keeps the blank lines inside it, which
     * the library's list and footnote readers trim from the body. Appends the blank source lines after the body's last
     * line that still carry that line's quote markers, with their white space past the fence column.
     *
     * @param \Djot\Node\Block\CodeBlock $block An unclosed block read from `$start` to `$last`.
     * @param array<string> $lines
     * @param int $start
     * @param int $last
     * @param \Closure(int): int $source
     */
    public function keepOwned(CodeBlock $block, array $lines, int $start, int $last, Closure $source): void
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
        $item = $this->quotedItemColumn(substr($this->sourceLines[$source($start)], 0, $column));
        while (preg_match($blank, $this->sourceLines[++$at] ?? 'x') === 1) {
            if ($item !== null && (int)strrpos($this->sourceLines[$at], '>') <= $item) {
                break;
            }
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
     * The column where the last list marker ends that has a quote marker after it. A line whose quote marker is left of
     * it belongs to the quote around the item.
     */
    private function quotedItemColumn(string $prefix): ?int
    {
        $markers = rtrim($prefix, " \t>");

        return $markers === '' || !str_contains(substr($prefix, strlen($markers)), '>') ? null : strlen($markers) - 1;
    }

    /**
     * The source column of the body line's first non-space, null where the line is not the tail of its source line.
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
