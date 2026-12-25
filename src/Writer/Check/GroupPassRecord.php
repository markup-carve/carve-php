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
     * @param int $chars The parse work the pass charged.
     * @param int $rewritten The rewritten bytes the pass charged.
     * @param bool $lintChecked Whether the pass checked its lines for the lint escapes.
     * @param bool $plainKept Whether the lines are those of the plain fallback.
     * @param list<string>|null $authored The lines of the group in its authored source, where the pass gave them.
     */
    public function __construct(
        public readonly array $lines,
        public readonly bool $blankFirst,
        public readonly array $losses,
        public readonly int $chars,
        public readonly int $rewritten,
        public readonly bool $lintChecked,
        public readonly bool $plainKept,
        public readonly ?array $authored,
    ) {
    }
}
