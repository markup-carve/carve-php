<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Generated\Tables;

/**
 * C2-B-029. A layout span may start at the opener, after its physical container markers.
 * Count its columns once. Each body line then consumes only its own prefix.
 *
 * @internal
 */
final readonly class DelimitedIndent
{
    private int $quotes;

    private int $indent;

    public function __construct(string $source, int $opener)
    {
        $lf = strrpos($source, "\n", $opener - strlen($source));
        $from = $lf === false ? (str_starts_with($source, "\u{FEFF}") ? 3 : 0) : $lf + 1;
        $quotes = $column = $after = 0;
        for ($i = $from; $i < $opener; $i++) {
            $column += $source[$i] === "\t" ? Tables::TAB_STOP - $column % Tables::TAB_STOP : 1;
            if ($source[$i] === '>') {
                $quotes++;
                $after = $column;
            }
        }
        $this->quotes = $quotes;
        // The quote marker consumes its following space. Additional indent is relative to that base.
        $this->indent = max(0, $column - $after - ($quotes === 0 ? 0 : 1));
    }

    public function strip(string $line): string
    {
        $at = 0;
        $column = 0;
        for ($quote = 0; $quote < $this->quotes; $quote++) {
            $column = $this->skipIndent($line, $at, $column, PHP_INT_MAX);
            if (($line[$at] ?? '') !== '>') {
                return $line;
            }
            $length = ($line[$at + 1] ?? '') === ' ' ? 2 : 1;
            $at += $length;
            $column += $length;
        }
        $this->skipIndent($line, $at, $column, $column + $this->indent);

        return substr($line, $at);
    }

    private function skipIndent(string $line, int &$at, int $column, int $target): int
    {
        while ($column < $target && isset($line[$at])) {
            if ($line[$at] === ' ') {
                $next = $column + 1;
            } elseif ($line[$at] === "\t") {
                $next = $column + Tables::TAB_STOP - $column % Tables::TAB_STOP;
            } else {
                break;
            }
            if ($next > $target) {
                break;
            }
            $column = $next;
            $at++;
        }

        return $column;
    }
}
