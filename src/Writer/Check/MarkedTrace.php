<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

/**
 * The marked write of a group, matched to the parsed source once for all blocks of a comparison: work over the whole
 * group per block costs the square of a table (C2-W-088).
 *
 * @phpstan-type MarkedWrite array{
 *     source: string,
 *     ranges: array<string, array{int, int}>,
 *     compactNodes?: string,
 *     nodeTypes?: list<string>,
 *     ...
 * }
 * @internal
 */
final class MarkedTrace
{
    /**
     * @var string The marked spelling, without the optional leading read-back blank.
     */
    public readonly string $spelling;

    /**
     * @var int|null The bytes the parsed source holds before the spelling, or null where it is another source.
     */
    public readonly ?int $shift;

    /**
     * @var array<string, array{int, int}> The byte range of each written text by path.
     */
    public readonly array $ranges;

    /**
     * @var array<string, int> The id of each node type in `$held`.
     */
    public readonly array $types;

    /**
     * @var string Packed source offsets and type ids, in source order.
     */
    public readonly string $held;

    /**
     * @phpstan-param MarkedWrite $write
     *
     * @param array{source: string, ...} $write
     * @param string $source The parsed source under comparison.
     */
    public function __construct(private readonly array $write, private readonly string $source)
    {
        $this->spelling = $write['source'];
        $this->shift = match ($this->spelling) {
            $source => 0,
            substr($source, 1) => 1,
            default => null,
        };
        $this->ranges = $write['ranges'];
        $this->types = array_flip($write['nodeTypes'] ?? []);
        $this->held = $write['compactNodes'] ?? '';
    }

    /**
     * @phpstan-param MarkedWrite $write
     *
     * @param array{source: string, ...} $write
     * @param string $source
     */
    public function isOf(array $write, string $source): bool
    {
        return $this->write === $write && $this->source === $source;
    }
}
