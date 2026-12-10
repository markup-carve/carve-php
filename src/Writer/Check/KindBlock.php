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
     * @var array<int, array<int, array{int, int}>> Per text leaf, the run `[start, end)` of each hyphen by its offset.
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
        if (!isset($this->hyphenRuns[$index])) {
            $runs = [];
            for ($start = strpos($value, '-'); $start !== false; $start = strpos($value, '-', $end)) {
                $end = $start + strspn($value, '-', $start);
                for ($k = $start; $k < $end; $k++) {
                    $runs[$k] = [$start, $end];
                }
            }
            $this->hyphenRuns[$index] = $runs;
        }

        return $this->hyphenRuns[$index][$at] ?? [$at, $at + 1];
    }
}
