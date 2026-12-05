<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * Internal engine type.
 *
 * @internal
 */
final class ChainBatch
{
    /**
     * @param \MarkupCarve\Carve\Writer\Check\PassState $state
     * @param list<string> $recent
     * @param array<string, true> $seen
     * @param int $charges
     * @param int $checks
     * @param int $logged
     * @param int $parses
     * @param int $rewritten
     * @param int $chars
     * @param int $round
     * @param array{int, int} $skipped
     * @param array<int, array<int, true>> $linkPlaced
     * @param array<int, \MarkupCarve\Carve\Writer\Check\Node> $braced
     * @param list<\MarkupCarve\Carve\Writer\Check\Escape>|null $trialLog
     * @param int $margin
     * @param int $source
     * @param int $size
     * @param int $from
     * @param bool $trialsRetested
     * @param list<bool> $pattern
     * @param int $charged
     * @param int $kind `Chain::BRACKETS` or `Chain::PROGRESSION`.
     */
    public function __construct(
        public readonly PassState $state,
        public readonly array $recent,
        public readonly array $seen,
        public readonly int $round,
        public readonly int $chars,
        public readonly int $rewritten,
        public readonly int $parses,
        public readonly int $logged,
        public readonly int $checks,
        public readonly int $charges,
        public readonly array $skipped,
        public readonly array $linkPlaced,
        public readonly array $braced,
        public readonly ?array $trialLog,
        public readonly bool $trialsRetested,
        public readonly int $from,
        public readonly int $size,
        public readonly int $source,
        public readonly int $margin,
        public readonly array $pattern,
        public readonly int $charged,
        public readonly int $kind,
    ) {
    }
}
