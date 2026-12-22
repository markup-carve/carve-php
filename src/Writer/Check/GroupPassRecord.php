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
     * @param list<array{int, string|null}> $losses The place in the group and the field of each loss, in their order.
     * @param string $outline The `GroupShape` outline the places hold for; empty without losses.
     * @param int $chars The parse work the pass charged.
     * @param int $rewritten The rewritten bytes the pass charged.
     */
    public function __construct(
        public readonly array $lines,
        public readonly bool $blankFirst,
        public readonly array $losses,
        public readonly string $outline,
        public readonly int $chars,
        public readonly int $rewritten,
    ) {
    }
}
