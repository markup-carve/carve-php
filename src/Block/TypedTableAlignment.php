<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Ast\Enum\TableAlign;
use MarkupCarve\Carve\Ast\Enum\TableVerticalAlign;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Node\TableRow;

/**
 * Resolves column alignment from readonly header cells and authored column declarations.
 *
 * @internal
 */
final class TypedTableAlignment
{
    /**
     * @var array<int, \MarkupCarve\Carve\Ast\Enum\TableAlign>
     */
    private array $align = [];

    /**
     * @var array<int, \MarkupCarve\Carve\Ast\Enum\TableVerticalAlign>
     */
    private array $valign = [];

    /**
     * @param list<\MarkupCarve\Carve\Ast\Node> $groups
     */
    public function __construct(array $groups)
    {
        foreach ($groups as $group) {
            if (!$group instanceof TableHead) {
                continue;
            }
            foreach ($group->children as $row) {
                if ($row instanceof TableRow) {
                    $this->headRowMarks($row);
                }
            }
        }
    }

    /**
     * One column with its resolved alignment, built once: a wide table has a column per cell.
     */
    public function column(int $index, ?TableAlign $align, ?TableVerticalAlign $valign, ?float $width): TableColumn
    {
        return new TableColumn(
            align: $align,
            valign: $valign,
            width: $width,
            resolvedAlign: $this->align[$index] ?? $align,
            resolvedValign: $this->valign[$index] ?? $valign,
        );
    }

    private function headRowMarks(TableRow $row): void
    {
        foreach ($row->children as $column => $cell) {
            // C2-B-213: a data cell in the head keeps its marks to itself.
            if (!$cell instanceof TableCell || !$cell->header) {
                continue;
            }
            if ($cell->align !== null) {
                $this->align[$column] = $cell->align;
            }
            if ($cell->valign !== null) {
                $this->valign[$column] = $cell->valign;
            }
        }
    }
}
