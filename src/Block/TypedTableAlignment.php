<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Ast\Generated\TableCell;
use MarkupCarve\Carve\Ast\Generated\TableHead;
use MarkupCarve\Carve\Ast\Generated\TableRow;

/**
 * Resolves column alignment from readonly header cells and authored column declarations.
 *
 * @internal
 */
final class TypedTableAlignment
{
    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $groups
     * @param list<\MarkupCarve\Carve\Ast\Generated\TableColumn> $columns
     *
     * @return list<\MarkupCarve\Carve\Ast\Generated\TableColumn>
     */
    public function resolve(array $groups, array $columns): array
    {
        $align = [];
        $valign = [];
        foreach ($groups as $group) {
            if (!$group instanceof TableHead) {
                continue;
            }
            foreach ($group->children as $row) {
                if ($row instanceof TableRow) {
                    $this->headRowMarks($row, $align, $valign);
                }
            }
        }
        foreach ($columns as $index => $column) {
            $horizontal = $align[$index] ?? $column->align;
            $vertical = $valign[$index] ?? $column->valign;
            $columns[$index] = $column->withResolvedAlign($horizontal === 'none' ? null : $horizontal)
                ->withResolvedValign($vertical);
        }

        return $columns;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\TableRow $row
     * @param array<int, string> $align
     * @param array<int, string> $valign
     */
    private function headRowMarks(TableRow $row, array &$align, array &$valign): void
    {
        foreach ($row->children as $column => $cell) {
            if (!$cell instanceof TableCell || $cell->span !== null) {
                continue;
            }
            if ($cell->align !== null) {
                $align[$column] = $cell->align;
            }
            if ($cell->valign !== null) {
                $valign[$column] = $cell->valign;
            }
        }
    }
}
