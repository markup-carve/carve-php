<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CellParagraph;

/**
 * Compares the content of table cells by the fields that tree equality compares.
 *
 * @internal
 */
final readonly class CellPrints
{
    private ReadbackPrint $prints;

    public function __construct()
    {
        $this->prints = new ReadbackPrint(new ReadonlyInput(kinds: true, readBack: true, nodeIds: false));
    }

    public function of(Node $node): string
    {
        return $this->prints->printNode($node);
    }

    /**
     * @param array<\MarkupCarve\Carve\Writer\CellItem> $cell
     * @param array<\MarkupCarve\Carve\Writer\CellItem> $other
     */
    public function same(array $cell, array $other): bool
    {
        if (count($cell) !== count($other) || $cell === []) {
            return count($cell) === count($other);
        }
        $lost = $this->lost($cell) ?? $this->lost($other);

        return $this->without($this->paragraph($cell), $lost) === $this->without($this->paragraph($other), $lost);
    }

    /**
     * The print of `$node` without the fields `$lost`.
     */
    public function without(Node $node, ?LostFields $lost): string
    {
        return $this->of($lost === null ? $node : $lost->without($node));
    }

    /**
     * The lost fields of a cell, which each of its nodes holds.
     *
     * @param array<\MarkupCarve\Carve\Writer\CellItem> $cell
     */
    public function lost(array $cell): ?LostFields
    {
        return $cell === [] ? null : $cell[array_key_first($cell)]->lost;
    }

    /**
     * @param array<\MarkupCarve\Carve\Writer\CellItem> $items
     */
    public function paragraph(array $items): CellParagraph
    {
        $nodes = [];
        foreach ($items as $item) {
            if ($item->node instanceof InlineContent) {
                $nodes[] = $item->node;
            }
        }

        return new CellParagraph($nodes);
    }
}
