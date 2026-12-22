<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Ast\Value\Position;
use MarkupCarve\Carve\Json\TreeEncoder;
use function chr;
use function count;
use function strlen;

/**
 * Readonly positions of one source while the typed parse closes its nodes.
 *
 * Where a line is ASCII up to an offset, its column is a byte count, and closure asks for nearby offsets, so a cursor
 * keeps the current line's range and line starts are found as the cursor moves. Any other offset takes the AST
 * encoder's code point columns (C2-A-140, C2-B-165).
 *
 * @internal
 */
final class TypedPositions
{
    /**
     * Lines the cursor steps over one by one before it searches: a container closes a few lines below its start, often
     * more than four, and a step costs a fraction of a search.
     *
     * @var int
     */
    private const STEPS = 12;

    /**
     * Bytes `scan()` reads past the line it was asked for.
     *
     * @var int
     */
    private const SCAN_AHEAD = 4096;

    private ?TreeEncoder $encoder = null;

    private bool $ascii;

    /**
     * The bytes 0x80 to 0xFF, set in a source that holds any of them.
     */
    private string $highBytes = '';

    /**
     * Line starts found so far, in order; the last entry is the start of the last line found.
     *
     * @var array<int, int>
     */
    private array $lineStarts = [0];

    /**
     * Per line seen so far, the offset of its first byte 0x80 to 0xFF, or of its end.
     *
     * @var array<int, int>
     */
    private array $highs = [];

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

    public ?JoinedText $joinedText = null;

    /**
     * @param string $source The whole file the offsets count in.
     * @param int $delta Added to every offset: where the parsed text starts in `$source` (an include selection, a BOM).
     * @param string|null $file The include id of an expanded file.
     * @param \MarkupCarve\Carve\Block\ClaimScope|null $scope Positions only inside claimable nodes.
     * @param bool $texts Whether inline texts and soft breaks take positions; a layout parse for the writer reads none.
     */
    public function __construct(
        private string $source,
        private int $delta = 0,
        private ?string $file = null,
        public readonly ?ClaimScope $scope = null,
        public readonly bool $texts = true,
    ) {
        $this->ascii = preg_match('/[\x80-\xFF]/', $source) === 0;
        if (!$this->ascii) {
            $this->highBytes = implode('', array_map(chr(...), range(0x80, 0xFF)));
        }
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
        if ($end < $start) {
            return $this->encoded($start, $end);
        }
        if ($start < $this->lineFrom || $start >= $this->lineTo) {
            $this->seek($start);
        }
        $startLine = $this->line;
        $startFrom = $this->lineFrom;
        if ($end >= $this->lineTo) {
            $this->seek($end);
        }
        $endFrom = $this->lineFrom;
        if (!$this->ascii && ($start > $this->high($startLine, $startFrom) || $end > $this->high($this->line, $endFrom))) {
            return $this->encoded($start, $end);
        }

        return new Position($startLine + 1, $this->line + 1, $start - $startFrom + 1, $end - $endFrom + 1, $start, $end, $this->file);
    }

    private function encoded(int $start, int $end): Position
    {
        $this->encoder ??= TreeEncoder::positions($this->source);

        return $this->encoder->typedPosition($start, $end, $this->file);
    }

    /**
     * The offset of the first non-ASCII byte of a line, or of its end: up to there the byte count is the column. Each
     * line is scanned once, however many positions it holds.
     */
    private function high(int $line, int $lineStart): int
    {
        return $this->highs[$line] ??= $lineStart + strcspn($this->source, $this->highBytes, $lineStart, $this->lineLength($line));
    }

    private function lineLength(int $line): int
    {
        $next = $this->lineStarts[$line + 1] ?? null;

        return $next === null ? strlen($this->source) - $this->lineStarts[$line] : $next - $this->lineStarts[$line];
    }

    /**
     * Moves the cursor to the line holding `$offset`. Containers close after their children, so the cursor moves back
     * and forth, mostly by a line or two: those steps run here without a call, farther moves search.
     */
    private function seek(int $offset): void
    {
        $line = $this->line;
        if ($offset >= $this->lineTo) {
            for ($step = 0; $step < self::STEPS; $step++) {
                $line++;
                $next = $this->lineStarts[$line + 1] ?? ($this->allLines ? PHP_INT_MAX : $this->scan($line));
                if ($next > $offset) {
                    $this->line = $line;
                    $this->lineFrom = $this->lineStarts[$line];
                    $this->lineTo = $next;

                    return;
                }
            }
        } else {
            for ($step = 0; $step < self::STEPS && $line > 0; $step++) {
                $line--;
                if ($this->lineStarts[$line] <= $offset) {
                    $this->line = $line;
                    $this->lineFrom = $this->lineStarts[$line];
                    $this->lineTo = $this->lineStarts[$line + 1];

                    return;
                }
            }
        }
        $this->search($offset);
    }

    /**
     * A far move: a scan past the line starts found so far, or a search among them.
     */
    private function search(int $offset): void
    {
        $last = $this->lastStart;
        if ($offset >= $this->lineStarts[$last] && !$this->allLines) {
            $line = $last;
            while ($this->nextLineStart($line) <= $offset) {
                $line++;
            }
        } else {
            [$lo, $hi] = [0, $last];
            while ($lo < $hi) {
                $mid = ($lo + $hi + 1) >> 1;
                if ($this->lineStarts[$mid] <= $offset) {
                    $lo = $mid;
                } else {
                    $hi = $mid - 1;
                }
            }
            $line = $lo;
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
        return $this->lineStarts[$line + 1] ?? ($this->allLines ? PHP_INT_MAX : $this->scan($line));
    }

    /**
     * Finds the line starts after `$line`, the last line found so far, a few KiB ahead in one loop; returns the start of
     * the line after `$line`. Only as far as asked, so a position early in a large included file stays cheap.
     */
    private function scan(int $line): int
    {
        $source = $this->source;
        $at = $this->lineStarts[$line];
        $until = $at + self::SCAN_AHEAD;
        do {
            $feed = strpos($source, "\n", $at);
            if ($feed === false) {
                $this->allLines = true;

                break;
            }
            $at = $feed + 1;
            $this->lineStarts[] = $at;
        } while ($at <= $until);
        $this->lastStart = count($this->lineStarts) - 1;

        return $this->lineStarts[$line + 1] ?? PHP_INT_MAX;
    }
}
