<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;

/**
 * One node of a table cell in the form its source can hold, with the supplied nodes it stands for.
 *
 * @internal
 */
final readonly class CellItem
{
    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param array<string, \MarkupCarve\Carve\Ast\Node> $origins The supplied nodes by path.
     * @param \MarkupCarve\Carve\Writer\LostFields|null $lost The fields that a report names in its cell.
     */
    public function __construct(public Node $node, public array $origins, public ?LostFields $lost = null)
    {
    }
}
