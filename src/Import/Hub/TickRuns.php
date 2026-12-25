<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

/**
 * The backtick runs of a text, indexed once, so the closer of a code span is a binary search, not a scan.
 *
 * @internal
 */
final class TickRuns
{
    /**
     * Run length => the byte offsets of the runs of that length, in order.
     *
     * @var array<int, array<int>>
     */
    private array $runs = [];

    public function __construct(string $text)
    {
        preg_match_all('/`++/', $text, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$run, $offset]) {
            $this->runs[strlen($run)][] = $offset;
        }
    }

    /**
     * The start of the first run exactly `$length` long at or after `$from`.
     */
    public function closer(int $from, int $length): ?int
    {
        $runs = $this->runs[$length] ?? [];

        return $runs[self::firstAtLeast($runs, $from)] ?? null;
    }

    /**
     * The index of the first offset at or after `$from`, or the count when there is none.
     *
     * @param array<int> $offsets In ascending order.
     * @param int $from
     */
    public static function firstAtLeast(array $offsets, int $from): int
    {
        $low = 0;
        $high = count($offsets);
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if ($offsets[$middle] < $from) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }

        return $low;
    }

    /**
     * The content of a span: line endings as spaces, one padding space stripped from both ends.
     */
    public static function content(string $source): string
    {
        $value = strtr($source, ["\r\n" => ' ', "\r" => ' ', "\n" => ' ']);

        return str_starts_with($value, ' ') && str_ends_with($value, ' ') && trim($value, ' ') !== '' ? substr($value, 1, -1) : $value;
    }
}
