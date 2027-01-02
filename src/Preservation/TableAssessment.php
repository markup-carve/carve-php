<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Caption;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableFoot;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Export\Typed\TypedTableSlots;

/**
 * C2-T-074: one walk of the table matrix over a tree for one target.
 *
 * @internal
 */
final class TableAssessment
{
    /**
     * The columns with a cell that takes its horizontal alignment from the column.
     *
     * @var array<int, true>
     */
    private array $alignFallback = [];

    /**
     * The columns with a cell that takes its vertical alignment from the column.
     *
     * @var array<int, true>
     */
    private array $valignFallback = [];

    private readonly TableCells $cells;

    private readonly TableCaption $captions;

    private readonly bool $html;

    private readonly bool $markdown;

    public function __construct(
        private readonly TableFindings $findings,
        private readonly TableAttributes $attributes,
        TableTarget $target,
        private readonly bool $tableDropped,
    ) {
        $this->html = $target === TableTarget::Html && !$tableDropped;
        $this->markdown = $target === TableTarget::Markdown;
        $this->cells = new TableCells($findings, $attributes, $target, $tableDropped);
        $this->captions = new TableCaption();
    }

    public function walk(Node $tree): void
    {
        foreach ((new TableWalk())->tables($tree) as [$table, $path]) {
            $this->table($table, $path);
        }
    }

    private function table(Table $table, string $path): void
    {
        $this->attributes->check($table, $path);
        if ($table->caption !== null) {
            $this->caption($table->caption, $path . '/caption');
        }
        $this->alignFallback = [];
        $this->valignFallback = [];
        $heads = new TableHeadMarks($table);
        $this->groups($table, $path, $heads);
        foreach ($table->columns as $at => $column) {
            $this->column($column, $path . '/columns/' . $at, $at, $heads->align[$at] ?? null, $heads->valign[$at] ?? null);
        }
        $this->findings->finishTable();
    }

    private function caption(Caption $caption, string $path): void
    {
        $this->attributes->check($caption, $path, false, true);
        $inline = $this->captions->inlineParagraph($caption);
        foreach ($caption->children as $at => $child) {
            if (!$child instanceof Node) {
                continue;
            }
            $this->attributes->check($child, $path . '/children/' . $at, false, $child === $inline || !$this->captions->visible($child));
        }
        if (!$this->html) {
            $reason = $this->markdown ? TableReason::Conditional : TableReason::Flattened;
            $this->findings->add($path, TableField::CaptionAssociation, $reason);
        }
        if ($caption->short !== null) {
            $this->findings->add($path . '/short', TableField::CaptionShort, TableReason::Omitted);
        }
    }

    private function groups(Table $table, string $path, TableHeadMarks $heads): void
    {
        $groups = array_filter(
            $table->children,
            static fn (Node $group): bool => $group instanceof TableHead || $group instanceof TableBody || $group instanceof TableFoot,
        );
        $placed = new TypedTableSlots($table);
        $aligns = $heads->markdownAlignments($table, $placed);
        $rowsSeen = 0;
        foreach ($groups as $at => $group) {
            $groupPath = $path . '/children/' . $at;
            $hasRows = $this->hasRows($group);
            $this->attributes->check($group, $groupPath, false, !$hasRows);
            $this->partition($group, $groupPath, count($groups), $hasRows);
            $covered = new ColumnCover();
            $rowHeads = $group instanceof TableBody ? $group->rowHeadColumns ?? 0 : 0;
            foreach ($group->children as $rowAt => $row) {
                if (!$row instanceof TableRow) {
                    continue;
                }
                $firstHeader = $this->markdown && $rowsSeen === 0 && $heads->fullHeader($row);
                $rowPath = $groupPath . '/children/' . $rowAt;
                $columns = $this->cells->row(
                    $row,
                    $rowPath,
                    $firstHeader,
                    $rowHeads,
                    $group instanceof TableHead,
                    $aligns,
                    $covered,
                    $placed->rows[$rowsSeen]->slots,
                );
                $this->fallbacks($row, $columns);
                $rowsSeen++;
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\TableRow $row
     * @param array<int, int> $columns The column of each cell.
     */
    private function fallbacks(TableRow $row, array $columns): void
    {
        foreach ($row->children as $at => $cell) {
            if (!$cell instanceof TableCell || $cell->span !== null) {
                continue;
            }
            $column = $columns[$at] ?? $at;
            if ($cell->align === null) {
                $this->alignFallback[$column] = true;
            }
            if ($cell->valign === null) {
                $this->valignFallback[$column] = true;
            }
        }
    }

    private function partition(TableHead|TableBody|TableFoot $group, string $path, int $total, bool $hasRows): void
    {
        if ($this->html) {
            if (!$hasRows) {
                $this->findings->add($path, TableField::GroupPartition, TableReason::Omitted);
            }

            return;
        }
        if ($this->tableDropped || $total > 1 || !$group instanceof TableBody) {
            $this->findings->add($path, TableField::GroupPartition, TableReason::Flattened);
        }
    }

    private function column(TableColumn $column, string $path, int $at, ?string $headAlign, ?string $headValign): void
    {
        $this->attributes->check($column, $path);
        if ($column->width !== null && !$this->html) {
            $this->findings->add($path, TableField::ColumnWidth, $this->markdown ? TableReason::Conditional : TableReason::Omitted);
        }
        $align = $headAlign ?? ($column->align ?? $column->resolvedAlign)?->value;
        $valign = $headValign ?? ($column->valign ?? $column->resolvedValign)?->value;
        if ($align !== null && $align !== 'left' && !$this->html && !$this->markdown && isset($this->alignFallback[$at])) {
            $this->findings->add($path, TableField::CellAlignment, TableReason::Omitted);
        }
        if ($valign !== null && !$this->html && isset($this->valignFallback[$at])) {
            $this->findings->add($path, TableField::CellAlignment, TableReason::Omitted);
        }
    }

    private function hasRows(TableHead|TableBody|TableFoot $group): bool
    {
        foreach ($group->children as $child) {
            if ($child instanceof TableRow) {
                return true;
            }
        }

        return false;
    }
}
