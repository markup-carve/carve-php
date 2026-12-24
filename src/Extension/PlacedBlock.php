<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Extension;

use MarkupCarve\Carve\Ast\Node;

/**
 * A block of a claimed tree, the block read back from its written lines, and the prefix of the container around it.
 *
 * @internal
 */
final readonly class PlacedBlock
{
    public function __construct(
        public Node $own,
        public Node $read,
        public string $prefix,
    ) {
    }
}
