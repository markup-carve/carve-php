<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Generated\WriterBlocks as Shape;

/**
 * C2-W-088: a round escapes every potential opener of each kind its parse reports in a leaf block, a port of carve-js
 * write-kinds.ts. Offsets are bytes; the byte map carve-js keeps for its UTF-16 source is the identity here.
 *
 * @phpstan-type Starts array<int, array{int, list<int>}>
 * @phpstan-type BlockCache array{list<\MarkupCarve\Carve\Writer\Check\Node>, array<int, \MarkupCarve\Carve\Writer\Check\KindBlock>}
 * @phpstan-type BraceContext array{ranges: list<array{int, int}>, starts: Starts, comments: array<int, true>}
 *
 * @internal
 */
final class Kinds
{
    use KindsRules1;
    use KindsRules2;
    use KindsRules3;

    /**
     * The first characters of the block line shapes of data/line-shapes.json; digits and letters start ordered markers.
     *
     * @var string
     */
    private const LINE_FIRST = Shape::FIRST;

    public function __construct(private readonly Check $c)
    {
    }
}
