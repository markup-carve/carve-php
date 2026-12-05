<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * Parentheses of an inline content matched once per run of non-space characters, so every `](` of a line asks for its
 * destination in constant time instead of scanning the rest of the line again.
 *
 * @internal
 */
final class ParenRuns
{
    /**
     * By offset of a `(`: its run, the offset of its `)` (-1 when the run does not close it) and, when unmatched, its
     * index among the run's unmatched openers.
     *
     * @var array<int, array{int, int, int}>
     */
    private array $parens = [];

    /**
     * By offset of a run's first character: the run.
     *
     * @var array<int, int>
     */
    private array $starts = [];

    /**
     * By run: its end offset, its unmatched openers and the offset of its first unmatched `)` (-1 when none).
     *
     * @var array<int, array{int, array<int>, int}>
     */
    private array $runs = [];

    private int $length;

    public function __construct(private string $line)
    {
        $this->length = strlen($line);
        $this->read();
    }

    /**
     * For the `(` at `$paren`: the offset the destination ends at, its run and the index of its first unmatched opener
     * in that run, when a space or line end ends it before an unmatched `)` and it holds an unmatched opener.
     *
     * @return array{int, int, int}|null
     */
    public function destination(int $paren): ?array
    {
        $start = $paren + 1 + strspn($this->line, " \t\n\r", $paren + 1);
        if ($start >= $this->length) {
            return null;
        }
        if ($start === $paren + 1) {
            [$run, $match, $index] = $this->parens[$paren];
            if ($match !== -1) {
                return null;
            }
            $from = $index + 1;
        } else {
            $run = $this->starts[$start];
            if ($this->runs[$run][2] !== -1) {
                return null;
            }
            $from = 0;
        }
        $end = $this->runs[$run][0];

        return $end >= $this->length || $from >= count($this->runs[$run][1]) ? null : [$end, $run, $from];
    }

    /**
     * The unmatched openers of a run from an index on.
     *
     * @return array<int>
     */
    public function openers(int $run, int $from): array
    {
        return array_slice($this->runs[$run][1], $from);
    }

    private function read(): void
    {
        $at = 0;
        while ($at < $this->length) {
            $at += strspn($this->line, " \t\n\r", $at);
            if ($at < $this->length) {
                $at = $this->readRun($at);
            }
        }
    }

    /**
     * Matches the parentheses of the run starting at `$at` and returns its end.
     */
    private function readRun(int $at): int
    {
        $run = count($this->runs);
        $this->starts[$at] = $run;
        $stack = [];
        $stray = -1;
        for (; $at < $this->length; $at++) {
            $char = $this->line[$at];
            if ($char === '\\') {
                $at++;
            } elseif ($char === '(') {
                $stack[] = $at;
                $this->parens[$at] = [$run, -1, -1];
            } elseif ($char === ')') {
                $opener = array_pop($stack);
                if ($opener !== null) {
                    $this->parens[$opener][1] = $at;
                } elseif ($stray === -1) {
                    $stray = $at;
                }
            } elseif ($char === ' ' || $char === "\t" || $char === "\n" || $char === "\r") {
                break;
            }
        }
        foreach ($stack as $index => $opener) {
            $this->parens[$opener][2] = $index;
        }
        $this->runs[$run] = [min($at, $this->length), $stack, $stray];

        return $at;
    }
}
