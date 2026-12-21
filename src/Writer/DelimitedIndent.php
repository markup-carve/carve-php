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

    private int $afterQuote;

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
        $this->afterQuote = $after;
        $this->indent = $column;
    }

    public function strip(string $line): string
    {
        $at = 0;
        for ($quote = 0; $quote < $this->quotes; $quote++) {
            $at += strspn($line, " \t", $at);
            if (($line[$at] ?? '') !== '>') {
                return $line;
            }
            $at++;
        }
        $column = $this->afterQuote;
        while ($column < $this->indent && isset($line[$at])) {
            $next = match ($line[$at]) {
                ' ' => $column + 1,
                "\t" => $column + Tables::TAB_STOP - $column % Tables::TAB_STOP,
                default => $this->indent + 1,
            };
            if ($next > $this->indent) {
                break;
            }
            $column = $next;
            $at++;
        }

        return substr($line, $at);
    }
}
