<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * The result of a group's Stage B pass that `GroupPassMemo` keeps.
 *
 * @internal
 */
final class GroupPassRecord
{
    /**
     * @param list<string> $lines
     * @param bool $blankFirst
     * @param list<\MarkupCarve\Carve\Writer\Check\GroupLoss> $losses In the order the pass recorded them.
     * @param int $chars The parse work the pass charged.
     * @param int $rewritten The rewritten bytes the pass charged.
     */
    public function __construct(
        public readonly array $lines,
        public readonly bool $blankFirst,
        public readonly array $losses,
        public readonly int $chars,
        public readonly int $rewritten,
    ) {
    }
}
