<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * The lint requests of one round (C2-W-146), and what is known about the source without a read-back.
 *
 * @phpstan-import-type GroupRange from \MarkupCarve\Carve\Writer\WriteSession
 * @internal
 */
final class LintRoundRequests
{
    /**
     * @param bool $core Whether the tree is a document and the write has no extensions.
     * @param bool $same Whether the source is the one the tree was parsed from.
     * @param bool $known Whether the source is known to read back as the tree.
     * @param bool $pairs Whether a pair can ask without a lint finding.
     * @param array<int, true>|null $asking The top-level blocks that may ask, null where they are not known.
     * @param array<int, GroupRange>|null $groups The groups of the source, null where they are not known.
     */
    public function __construct(
        public readonly bool $core,
        public readonly bool $same,
        public readonly bool $known,
        public readonly bool $pairs,
        public ?array $asking = null,
        public readonly ?array $groups = null,
    ) {
    }
}
