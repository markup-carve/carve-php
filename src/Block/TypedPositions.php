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

    /**
     * The index of the last entry in `$lineStarts`.
     */
    private int $lastStart = 0;

    private int $line = 0;

    private int $lineFrom = 0;

    private int $lineTo;

    /**
     * @param string $source The whole file the offsets count in.
     * @param int $delta Added to every offset: where the parsed text starts in `$source` (an include selection, a BOM).
     * @param string|null $file The include id of an expanded file.
     * @param \MarkupCarve\Carve\Block\ClaimScope|null $scope Positions only inside claimable nodes.
     */
    public function __construct(
        private string $source,
        private int $delta = 0,
        private ?string $file = null,
        public readonly ?ClaimScope $scope = null,
    ) {
        $this->ascii = preg_match('/[\x80-\xFF]/', $source) === 0;
        $this->lineTo = $this->nextLineStart(0);
    }

    /**
     * The offset in the parsed text of an offset a built position holds.
     */
    public function local(int $offset): int
    {
        return $offset - $this->delta;
    }

    public function typedPosition(int $start, int $end): ?Position
    {
        if ($this->scope !== null && $this->scope->depth === 0) {
            return null;
        }
        $start += $this->delta;
        $end += $this->delta;
        if (!$this->ascii || $end < $start) {
            $this->encoder ??= TreeEncoder::positions($this->source);

            return $this->encoder->typedPosition($start, $end, $this->file);
        }
        if ($start < $this->lineFrom || $start >= $this->lineTo) {
            $this->seek($start);
        }
        $startLine = $this->line + 1;
        $startColumn = $start - $this->lineFrom + 1;
        if ($end >= $this->lineTo) {
            $this->seek($end);
        }

        return new Position($startLine, $this->line + 1, $startColumn, $end - $this->lineFrom + 1, $start, $end, $this->file);
    }

    /**
     * Moves the cursor to the line holding `$offset`: a search among the line starts found so far, a scan past them.
     *
     * Containers close after their children, so the cursor moves back and forth over lines it has already seen.
     */
    private function seek(int $offset): void
    {
        $last = $this->lastStart;
        if ($offset >= $this->lineStarts[$last] && !$this->allLines) {
            $line = $last;
            while ($this->nextLineStart($line) <= $offset) {
                $line++;
            }
        } else {
            $line = $this->near($offset, $last);
        }
        $this->line = $line;
        $this->lineFrom = $this->lineStarts[$line];
        $this->lineTo = $this->nextLineStart($line);
    }

    /**
     * The line holding `$offset` among the line starts found so far: a few steps from the cursor, then a search.
     */
    private function near(int $offset, int $last): int
    {
        $line = $this->line;
        $back = $offset < $this->lineFrom;
        for ($step = 0; $step < 4; $step++) {
            $line += $back ? -1 : 1;
            if ($back ? $this->lineStarts[$line] <= $offset : ($this->lineStarts[$line + 1] ?? PHP_INT_MAX) > $offset) {
                return $line;
            }
        }
        [$lo, $hi] = $back ? [0, $line] : [$line, $last];
        while ($lo < $hi) {
            $mid = ($lo + $hi + 1) >> 1;
            if ($this->lineStarts[$mid] <= $offset) {
                $lo = $mid;
            } else {
                $hi = $mid - 1;
            }
        }

        return $lo;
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
        $this->lastStart = $line + 1;

        return $feed + 1;
    }
}
