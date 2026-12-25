<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

/**
 * A standalone or marker-line plus waiting for the next line block structure sees (C2-B-243).
 *
 * @internal
 */
final class PlusPending
{
    /**
     * Comment-only lines the standalone plus waited across, as start and end offsets.
     *
     * @var array<int, array{0: int, 1: int}>
     */
    public array $comments = [];

    /**
     * The column, quote base and position behind the marker, for the merged line of a marker-line plus.
     */
    public int $col = 0;

    public int $base = 0;

    public bool $acceptsTask = false;

    public int $content = 0;

    public function __construct(
        public readonly bool $marker,
        public readonly int $host,
        public readonly int $ls,
        public readonly int $le,
        public readonly int $at,
    ) {
    }
}
