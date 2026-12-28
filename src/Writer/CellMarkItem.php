<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;

/**
 * One inline node of a cell whose marks are split around its hard breaks (`CellMarks`).
 *
 * @internal
 */
final readonly class CellMarkItem
{
    /**
     * @param \MarkupCarve\Carve\Ast\Node $node
     * @param string $path Its path in the supplied tree; for one part of a split mark that of the mark.
     * @param list<\MarkupCarve\Carve\Writer\CellMarkItem>|null $children The content of a part of a split mark.
     * @param array<string, list<\MarkupCarve\Carve\Writer\CellMarkItem>> $bases The base of each pair of a ruby whose
     *   marks were split, by the path of the base below the ruby.
     */
    public function __construct(public Node $node, public string $path, public ?array $children = null, public array $bases = [])
    {
    }
}
