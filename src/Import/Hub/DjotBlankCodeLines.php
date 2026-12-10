<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Closure;
use Djot\Node\Block\CodeBlock;

/**
 * carve#7835: the library empties a white-space-only line in some item bodies (the region of a marker-line sublist),
 * so a code line loses its spaces past the fence column. djot.js keeps them; they are read back from the source.
 *
 * @internal
 */
final class DjotBlankCodeLines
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
}
