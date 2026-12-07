<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Ast;

/**
 * A run of adjacent text nodes joined for the tree typography call: the URL ranges of the joined text and the node
 * boundaries mapped from the joined input to the output, in bytes.
 *
 * @internal
 */
final class TypographyRun
{
    /**
     * The node boundaries in the output, in the order of `$sources`.
     *
     * @var array<int, int>
     */
    public array $outputs = [];

    private int $rangeCursor = 0;

    private int $boundaryCursor = 0;

    /**
     * @param array<int, array{0: int, 1: int}> $ranges URL ranges of the joined text, start and end.
     * @param array<int, int> $sources Node boundaries in the joined text, ascending.
     */
    public function __construct(private array $ranges, private array $sources)
    {
    }

    /**
     * The bytes of the token at `$start` that lie inside a URL.
     */
    public function protectedPrefix(int $start, int $length): int
    {
        while (isset($this->ranges[$this->rangeCursor]) && $this->ranges[$this->rangeCursor][1] <= $start) {
            $this->rangeCursor++;
        }
        $range = $this->ranges[$this->rangeCursor] ?? null;
        if ($range === null || $range[0] > $start || $start >= $range[1]) {
            return 0;
        }

        return min($length, $range[1] - $start);
    }

    /**
     * Maps the boundaries up to `$sourceEnd`; a boundary inside a replaced token moves to its end.
     */
    public function map(int $sourceStart, int $sourceEnd, int $outputStart, int $outputEnd, bool $replaced): void
    {
        while (isset($this->sources[$this->boundaryCursor]) && $this->sources[$this->boundaryCursor] <= $sourceEnd) {
            $boundary = $this->sources[$this->boundaryCursor];
            $this->outputs[] = $replaced && $boundary > $sourceStart ? $outputEnd : $outputStart + $boundary - $sourceStart;
            $this->boundaryCursor++;
        }
    }
}
