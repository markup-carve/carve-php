<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use Closure;

/**
 * The bare write of a group. Its ranges take a second, marked write, made only when a repair asks for them.
 *
 * @internal
 */
final class PendingRanges
{
    /**
     * @var array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>,
     *     ranges: array<string, array{int, int}>,
     *     compactNodes?: string,
     *     nodeTypes?: list<string>
     * }|null
     */
    private ?array $candidate = null;

    /**
     * @param string $source
     * @param array<string, array{int, int}> $paragraphStarts
     * @param \MarkupCarve\Carve\Writer\CellPairFragments|null $fragments
     * @param \Closure(): array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>,
     *     ranges: array<string, array{int, int}>,
     *     compactNodes?: string,
     *     nodeTypes?: list<string>
     * } $write
     */
    public function __construct(
        public readonly string $source,
        public readonly array $paragraphStarts,
        public readonly ?CellPairFragments $fragments,
        private readonly Closure $write,
    ) {
    }

    /**
     * @return array{
     *     source: string,
     *     text: array<int, int>,
     *     paths: array<int, string>,
     *     nodes: array<int, array{string, string, int, int}>,
     *     ranges: array<string, array{int, int}>,
     *     compactNodes?: string,
     *     nodeTypes?: list<string>
     * }
     */
    public function candidate(): array
    {
        return $this->candidate ??= ($this->write)();
    }
}
