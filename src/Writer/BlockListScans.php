<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

/**
 * What the per-write scans of a block list found, for the next write of the identical list in the call. Each write of
 * a format call scans the whole tree again, and a scan reads the nodes only.
 *
 * @internal
 */
final class BlockListScans
{
    /**
     * @var int
     */
    private const LISTS = 8;

    /**
     * @var list<array{array<int, \MarkupCarve\Carve\Ast\Node>, list<array{string, string, string}>}>
     */
    private array $losses = [];

    /**
     * @var list<array{array<int, \MarkupCarve\Carve\Ast\Node>, array{array<string, string>, array<string, true>}}>
     */
    private array $definitions = [];

    /**
     * The `FieldLossScan` losses of `children`, null where they are not known yet.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     *
     * @return list<array{string, string, string}>|null
     */
    public function losses(array $children): ?array
    {
        foreach ($this->losses as [$known, $losses]) {
            if ($known === $children) {
                return $losses;
            }
        }

        return null;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param list<array{string, string, string}> $losses The path, node type and field of each loss, in scan order.
     */
    public function rememberLosses(array $children, array $losses): void
    {
        if (count($this->losses) >= self::LISTS) {
            array_shift($this->losses);
        }
        $this->losses[] = [$children, $losses];
    }

    /**
     * The abbreviation expansions and link reference keys `children` defines, null where they are not known yet.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     *
     * @return array{array<string, string>, array<string, true>}|null
     */
    public function definitions(array $children): ?array
    {
        foreach ($this->definitions as [$known, $definitions]) {
            if ($known === $children) {
                return $definitions;
            }
        }

        return null;
    }

    /**
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     * @param array{array<string, string>, array<string, true>} $definitions
     *
     * @return array{array<string, string>, array<string, true>}
     */
    public function rememberDefinitions(array $children, array $definitions): array
    {
        if (count($this->definitions) >= self::LISTS) {
            array_shift($this->definitions);
        }
        $this->definitions[] = [$children, $definitions];

        return $definitions;
    }
}
