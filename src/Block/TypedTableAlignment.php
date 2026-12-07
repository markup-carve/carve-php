<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Block;

use MarkupCarve\Carve\Ast\Generated\TableCell;
use MarkupCarve\Carve\Ast\Generated\TableColumn;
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
     * @var array<int, string>
     */
    private array $align = [];

    /**
     * @var array<int, string>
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
    public function column(int $index, ?string $align, ?string $valign, ?float $width): TableColumn
    {
        $horizontal = $this->align[$index] ?? $align;

        return new TableColumn(
            align: $align,
            valign: $valign,
            width: $width,
            resolvedAlign: $horizontal === 'none' ? null : $horizontal,
            resolvedValign: $this->valign[$index] ?? $valign,
        );
    }

    private function headRowMarks(TableRow $row): void
    {
        foreach ($row->children as $column => $cell) {
            if (!$cell instanceof TableCell || $cell->span !== null) {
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
