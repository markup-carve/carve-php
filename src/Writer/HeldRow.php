<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Enum\TableCellSpan;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Generated\WriterBlocks as BlockSpelling;

/**
 * A table row with its place in a tree.
 *
 * @internal
 */
final readonly class HeldRow
{
    /**
     * @var array<\MarkupCarve\Carve\Ast\Node\TableCell>
     */
    public array $cells;

    public function __construct(public TableRow $row, public string $path, public Table $table, public string $tablePath)
    {
        $this->cells = array_values(array_filter($row->children, static fn (Node $cell): bool => $cell instanceof TableCell));
    }

    /**
     * The places of the cells that are no mark of a span.
     *
     * @return array<int, int>
     */
    public function contentPlaces(): array
    {
        return array_keys(array_filter(
            $this->cells,
            static fn (TableCell $cell): bool => $cell->span === null || $cell->children !== [],
        ));
    }

    /**
     * Whether the cell at `$at` is the mark of a row span, also where it joins nothing and reads as its text.
     */
    public function isRowMark(int $at): bool
    {
        $cell = $this->cells[$at];
        if ($cell->span !== null) {
            return $cell->span === TableCellSpan::Rowspan;
        }
        $content = $cell->children[0] ?? null;
        $only = $content instanceof CellParagraph && count($content->children) === 1 ? $content->children[0] : null;

        return $only instanceof Text && $only->value === BlockSpelling::ROWSPAN;
    }
}
