<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import\Hub;

use Djot\Node\Block\ListBlock;
use Djot\Node\Node;

/**
 * Check whether a parsed list needs its nested-start tightness review.
 *
 * @internal
 */
trait DjotListTightness
{
    /**
     * @param \Djot\Node\Node|false $list
     * @param array<string> $lines
     * @param int $start
     * @param int $consumed
     * @param array{content: string} $marker
     */
    private function reviewListTightness(Node|false $list, array $lines, int $start, int $consumed, array $marker): bool
    {
        if (!$list instanceof ListBlock) {
            return false;
        }
        if ((new DjotQuoteBoundary($this->djotFences, $this->djotLists))->spacesList($lines, $start, $consumed, $marker)) {
            $list->setTight(false);

            return false;
        }

        return !$list->isTight();
    }
}
