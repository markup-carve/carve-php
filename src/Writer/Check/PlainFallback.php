<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * What the plain fallback of C2-W-088 starts from. Where the authored-block fallback can still take the group, it waits
 * until that one has failed, so a form that reads back through its source keeps those bytes (carve#7872).
 *
 * @internal
 */
final readonly class PlainFallback
{
    /**
     * @param \MarkupCarve\Carve\Writer\Check\Node $host The first block of the group.
     * @param \MarkupCarve\Carve\Writer\Check\GroupSnapshot $candidate The reported-openers-only candidate, whose repairs
     *   stay where they read back.
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $forms The braced forms the parse of that candidate asked for.
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $earlier Those the parse of the bulk candidate asked for.
     */
    public function __construct(
        public Node $host,
        public GroupSnapshot $candidate,
        public array $forms,
        public array $earlier,
    ) {
    }
}
