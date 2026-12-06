<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Json\TreeEncoder;

/**
 * Readonly positions of one source while the typed parse closes its nodes.
 *
 * In an ASCII source a column is a byte count, and closure asks for nearby offsets, so a cursor keeps the current
 * line's range and line starts are found as the cursor moves. Any other source uses the AST encoder's code point
 * columns (C2-A-140, C2-B-165).
 *
 * @internal
 */
final class TypedPositions
{
    private ?TreeEncoder $encoder = null;

    private bool $ascii;

    /**
     * Line starts found so far, in order; the last entry is the start of the last line found.
     *
     * @var array<int, int>
     */
    private array $lineStarts = [0];

    /**
     * Whether `$lineStarts` already holds every line of the source.
     */
    private bool $allLines = false;

    private int $line = 0;

    private int $lineFrom = 0;

    private int $lineTo;

    public function __construct(private string $source)
    {
        $this->ascii = preg_match('/[\x80-\xFF]/', $source) === 0;
        $this->lineTo = $this->nextLineStart(0);
    }

    public function typedPosition(int $start, int $end): Position
    {
        if (!$this->ascii || $end < $start) {
            $this->encoder ??= TreeEncoder::positions($this->source);

            return $this->encoder->typedPosition($start, $end);
        }
        if ($start < $this->lineFrom || $start >= $this->lineTo) {
            $this->seek($start);
        }
        $startLine = $this->line + 1;
        $startColumn = $start - $this->lineFrom + 1;
        if ($end >= $this->lineTo) {
            $this->seek($end);
        }

        return new Position($startLine, $this->line + 1, $startColumn, $end - $this->lineFrom + 1, $start, $end);
    }

    /**
     * Moves the cursor to the line holding `$offset`.
     */
    private function seek(int $offset): void
    {
        $line = $this->line;
        if ($offset < $this->lineFrom) {
            $lo = 0;
            $hi = $line;
            while ($lo < $hi) {
                $mid = ($lo + $hi + 1) >> 1;
                if ($this->lineStarts[$mid] <= $offset) {
                    $lo = $mid;
                } else {
                    $hi = $mid - 1;
                }
            }
            $line = $lo;
        } else {
            while ($offset >= $this->lineTo) {
                $line++;
                $this->lineTo = $this->nextLineStart($line);
            }
        }
        $this->line = $line;
        $this->lineFrom = $this->lineStarts[$line];
        $this->lineTo = $this->nextLineStart($line);
    }

    /**
     * The start of the line after `$line`, or `PHP_INT_MAX` behind the last line.
     */
    private function nextLineStart(int $line): int
    {
        $next = $this->lineStarts[$line + 1] ?? null;
        if ($next !== null) {
            return $next;
        }
        if ($this->allLines) {
            return PHP_INT_MAX;
        }
        $feed = strpos($this->source, "\n", $this->lineStarts[$line]);
        if ($feed === false) {
            $this->allLines = true;

            return PHP_INT_MAX;
        }
        $this->lineStarts[$line + 1] = $feed + 1;

        return $feed + 1;
    }
}
