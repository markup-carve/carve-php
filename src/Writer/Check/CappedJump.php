<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * The rounds a kind rescue takes at once in a group.
 *
 * @internal
 */
final class CappedJump
{
    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $document
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     * @param bool $lead
     * @param \MarkupCarve\Carve\Writer\Check\CappedRuns $runs
     */
    public function __construct(
        public readonly Node $document,
        public readonly array $group,
        public readonly bool $lead,
        public readonly CappedRuns $runs,
    ) {
    }
}
