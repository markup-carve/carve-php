<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * The inline content of one leaf block as leaves (write-kinds.ts `KindBlock`): a text node, a break, or the markup
 * of another inline node. A leaf is `text` with `lineStart`, or a null `text` with `kind`, `dash`, `mark`, `backslash`.
 *
 * @internal
 */
final class KindBlock
{
    /**
     * @var list<\MarkupCarve\Carve\Writer\Check\KindLeaf>
     */
    public array $leaves = [];

    /**
     * @var array<int, int> The place of each text node in `leaves`, by node id.
     */
    public array $places = [];

    /**
     * @var array<int, array{list<int>, list<int>}> Per text leaf, the starts and ends of its hyphen runs, in order.
     */
    private array $hyphenRuns = [];

    /**
     * The run `[start, end)` of the hyphen at `$at` in `$value`, the text of leaf `$index`. Each text measures its runs
     * once, so a long run is not walked again for each of its hyphens.
     *
     * @return array{int, int}
     */
    public function hyphenRun(int $index, string $value, int $at): array
    {
        [$starts, $ends] = $this->hyphenRuns[$index] ??= $this->runsOf($value);
        $low = 0;
        $high = count($starts);
        while ($low < $high) {
            $middle = ($low + $high) >> 1;
            if ($starts[$middle] <= $at) {
                $low = $middle + 1;
            } else {
                $high = $middle;
            }
        }
        $run = $low - 1;

        return $run >= 0 && $at < $ends[$run] ? [$starts[$run], $ends[$run]] : [$at, $at + 1];
    }

    /**
     * @return array{list<int>, list<int>}
     */
    private function runsOf(string $value): array
    {
        $starts = [];
        $ends = [];
        for ($start = strpos($value, '-'); $start !== false; $start = strpos($value, '-', $end)) {
            $end = $start + strspn($value, '-', $start);
            $starts[] = $start;
            $ends[] = $end;
        }

        return [$starts, $ends];
    }
}
