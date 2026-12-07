<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Preservation;

use MarkupCarve\Carve\Node;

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

    private function table(Node $table, string $path): void
    {
        $this->attributes->check($table, $path);
        $caption = $table->f['caption'] ?? null;
        if ($caption instanceof Node) {
            $this->caption($caption, $path . '/caption');
        }
        $this->alignFallback = [];
        $this->valignFallback = [];
        $heads = new TableHeadMarks($table);
        $this->groups($table, $path, $heads);
        $columns = $table->f['columns'] ?? [];
        foreach (is_array($columns) ? $columns : [] as $at => $column) {
            if ($column instanceof Node) {
                $this->column($column, $path . '/columns/' . $at, (int)$at, $heads->align[$at] ?? null, $heads->valign[$at] ?? null);
            }
        }
        $this->findings->finishTable();
    }

    private function caption(Node $caption, string $path): void
    {
        $this->attributes->check($caption, $path, false, true);
        $inline = $this->captions->inlineParagraph($caption);
        foreach ($caption->children ?? [] as $at => $child) {
            $this->attributes->check($child, $path . '/children/' . $at, false, $child === $inline || !$this->captions->visible($child));
        }
        if (!$this->html) {
            $reason = $this->markdown ? TableReason::Conditional : TableReason::Flattened;
            $this->findings->add($path, TableField::CaptionAssociation, $reason);
        }
        if (isset($caption->f['short'])) {
            $this->findings->add($path . '/short', TableField::CaptionShort, TableReason::Omitted);
        }
    }

    private function groups(Node $table, string $path, TableHeadMarks $heads): void
    {
        $groups = array_values(array_filter($table->children ?? [], static fn (Node $group): bool => $group->type !== 'comment'));
        $aligns = $heads->markdownAlignments($table);
        $rowsSeen = 0;
        foreach ($table->children ?? [] as $at => $group) {
            if ($group->type === 'comment') {
                continue;
            }
            $groupPath = $path . '/children/' . $at;
            $hasRows = $this->hasRows($group);
            $this->attributes->check($group, $groupPath, false, !$hasRows);
            $this->partition($group, $groupPath, count($groups), $hasRows);
            $covered = new ColumnCover();
            foreach ($group->children ?? [] as $rowAt => $row) {
                if ($row->type !== 'table_row') {
                    continue;
                }
                $firstHeader = $this->markdown && $rowsSeen === 0 && $heads->fullHeader($row);
                $rowHeads = $group->type === 'table_body' && is_int($group->f['rowHeadColumns'] ?? null) ? $group->f['rowHeadColumns'] : 0;
                $rowPath = $groupPath . '/children/' . $rowAt;
                $columns = $this->cells->row($row, $rowPath, $firstHeader, $rowHeads, $group->type === 'table_head', $aligns, $covered);
                $this->fallbacks($row, $columns);
                $rowsSeen++;
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Node $row
     * @param array<int, int> $columns The column of each cell.
     */
    private function fallbacks(Node $row, array $columns): void
    {
        foreach (array_values($row->children ?? []) as $at => $cell) {
            if (isset($cell->f['span'])) {
                continue;
            }
            $column = $columns[$at] ?? $at;
            if (!isset($cell->f['align'])) {
                $this->alignFallback[$column] = true;
            }
            if (!isset($cell->f['valign'])) {
                $this->valignFallback[$column] = true;
            }
        }
    }

    private function partition(Node $group, string $path, int $total, bool $hasRows): void
    {
        if ($this->html) {
            if (!$hasRows) {
                $this->findings->add($path, TableField::GroupPartition, TableReason::Omitted);
            }

            return;
        }
        if ($this->tableDropped || $total > 1 || $group->type !== 'table_body') {
            $this->findings->add($path, TableField::GroupPartition, TableReason::Flattened);
        }
    }

    private function column(Node $column, string $path, int $at, ?string $headAlign, ?string $headValign): void
    {
        $this->attributes->check($column, $path);
        if (isset($column->f['width']) && !$this->html) {
            $this->findings->add($path, TableField::ColumnWidth, $this->markdown ? TableReason::Conditional : TableReason::Omitted);
        }
        $align = $headAlign ?? $column->f['align'] ?? $column->f['resolvedAlign'] ?? null;
        $valign = $headValign ?? $column->f['valign'] ?? $column->f['resolvedValign'] ?? null;
        if ($align !== null && $align !== 'left' && !$this->html && !$this->markdown && isset($this->alignFallback[$at])) {
            $this->findings->add($path, TableField::CellAlignment, TableReason::Omitted);
        }
        if ($valign !== null && !$this->html && isset($this->valignFallback[$at])) {
            $this->findings->add($path, TableField::CellAlignment, TableReason::Omitted);
        }
    }

    private function hasRows(Node $group): bool
    {
        foreach ($group->children ?? [] as $child) {
            if ($child->type === 'table_row') {
                return true;
            }
        }

        return false;
    }
}
