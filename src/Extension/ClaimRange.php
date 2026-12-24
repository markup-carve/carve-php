<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

/**
 * The lines of a div inside a written claimed div: the written lines, shared by every div of that write, the line
 * range of the div and the prefix of its container.
 *
 * @internal
 */
final readonly class ClaimRange
{
    /**
     * @param list<string> $lines
     * @param string $prefix
     * @param int $endLine
     * @param int $startLine
     */
    public function __construct(
        public array $lines,
        public int $startLine,
        public int $endLine,
        public string $prefix,
    ) {
    }
}
