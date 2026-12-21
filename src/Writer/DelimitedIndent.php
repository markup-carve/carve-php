<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Block\LineShapes;
use MarkupCarve\Carve\Block\Markers;
use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Utf8;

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
            // The marker grammar owns its labels, attributes and task box, including embedded quote bytes.
            $end = $this->markerEnd($source, $i, $opener + 1);
            if ($end > $i) {
                while ($i < $end) {
                    $column++;
                    $i += Utf8::unitLength($source, $i);
                }
                $i--;

                continue;
            }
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

    private function markerEnd(string $source, int $at, int $end): int
    {
        if ($source[$at] === '[') {
            return LineShapes::footnoteDef($source, $at, $end)['content'] ?? $at;
        }
        if (Markers::quickReject($source, $at, $end)) {
            return $at;
        }

        return Markers::read($source, $at, $end)?->content ?? $at;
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
