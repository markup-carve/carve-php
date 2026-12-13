<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Inline;

/**
 * A bracket opener after it leaves the packed scan stack.
 *
 * @internal
 */
final readonly class BracketFrame
{
    /**
     * @param int $kind
     * @param int $tokenIndex
     * @param int $start
     * @param int $contentStart
     * @param string $name
     * @param array<array{string, int, int, int}> $capDelims
     * @param array<string, int> $capPoison
     */
    public function __construct(
        public int $kind,
        public int $tokenIndex,
        public int $start,
        public int $contentStart,
        public string $name,
        public array $capDelims,
        public array $capPoison,
    ) {
    }
}
