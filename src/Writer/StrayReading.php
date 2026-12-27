<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node\Document;

/**
 * What the source of a write reads as beside the tree: the code spans that the tree does not hold, and the nodes that are lost.
 *
 * @internal
 */
final readonly class StrayReading
{
    private bool $hasCounts;

    /**
     * @param \MarkupCarve\Carve\Ast\Node\Document $source What the source reads as.
     * @param int $strays
     * @param array<string, int|null> $strayed The leaves with a stray span by path, with their count where the leaves read are
     *     those of the tree.
     * @param array<string, int> $silent How many nodes of each leaf are lost without a report. All leaves stand at an empty
     *     path where the leaves read are not those of the tree.
     * @param array<string, int> $reported How many losses each leaf reports, those of a value aside. The empty path holds all.
     */
    public function __construct(
        public Document $source,
        public int $strays,
        public array $strayed,
        private array $silent,
        private array $reported,
    ) {
        $this->hasCounts = !in_array(null, $strayed, true);
    }

    /**
     * Whether the leaf at `$path` has fewer stray spans here than in `$first`, and loses no more.
     */
    public function improves(self $first, string $path): bool
    {
        $count = $first->strayed[$path] ?? null;
        if ($count === null || !$this->hasCounts) {
            return true;
        }

        return ($this->strayed[$path] ?? 0) < $count
            && $this->keeps($first->silent[$path] ?? 0, $this->silent[$path] ?? 0, $first->reportedAt($path), $this->reportedAt($path));
    }

    /**
     * Whether this reading has fewer stray spans than `$first`, and loses no more.
     */
    public function isBetterThan(self $first): bool
    {
        return $this->strays < $first->strays
            && $this->keeps(array_sum($first->silent), array_sum($this->silent), $first->reportedAt(''), $this->reportedAt(''));
    }

    /**
     * C2-W-117: a node that is lost without a report weighs more than any number of reports.
     */
    private function keeps(int $silentBefore, int $silent, int $reportedBefore, int $reported): bool
    {
        return $silent < $silentBefore || ($silent === $silentBefore && $reported <= $reportedBefore);
    }

    private function reportedAt(string $path): int
    {
        return $this->reported[$path] ?? 0;
    }
}
