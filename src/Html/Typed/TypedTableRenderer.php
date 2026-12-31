<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableColumn;
use MarkupCarve\Carve\Ast\Node\TableFoot;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Attrs;
use MarkupCarve\Carve\Html\AttrWriter;
use MarkupCarve\Carve\Html\ColumnWidth;
use MarkupCarve\Carve\Html\RenderLog;

/**
 * Tables from readonly nodes, the output of TableRenderer (C2-H-055 to C2-H-061, C2-H-152).
 *
 * @internal
 */
final class TypedTableRenderer
{
    /**
     * @var array<string>
     */
    private const READ_KEYS = [
        'aligns', 'valigns', 'widths', 'header-rows', 'footer-rows', 'body-rows', 'body-header-rows', 'body-header-cols',
    ];

    public function __construct(
        private TypedHtmlRenderer $r,
        private TypedFigures $figures,
        private TypedInlineRenderer $inline,
        private AttrWriter $aw,
        private RenderLog $log,
    ) {
    }

    public function table(Table $table, int $depth): string
    {
        $lines = [];
        if ($table->caption !== null) {
            $lines[] = $this->figures->caption('caption', $table->caption, $depth + 1);
        }
        $grid = new TypedTableGrid($table);
        $colgroup = $this->colgroup($table->columns, $depth + 1);
        if ($colgroup !== null) {
            $lines[] = $colgroup;
        }
        $pad = $this->r->pad($depth + 1);
        foreach ($grid->groups() as $entry) {
            $rows = $this->rows($entry->rows, $grid, $table->columns, $depth + 2);
            $tag = $entry->tag;
            $group = $entry->node();
            if ($rows !== []) {
                $open = '<' . $tag . $this->r->attrs($group->attrs, $group->lang, $group->dir, line: $this->r->line($group->pos)) . '>';
                $lines[] = $pad . $open . "\n" . implode("\n", $rows) . "\n" . $pad . '</' . $tag . '>';
            }
        }
        $line = $this->r->line($table->pos);
        $attrs = $this->aw->build([], null, $this->tableAttrs($table), $table->lang, sourceLine: $line, dir: $table->dir?->value);
        $open = '<table' . $attrs . '>';
        if ($lines === []) {
            return $this->r->pad($depth) . $open . "\n" . $this->r->pad($depth) . '</table>';
        }

        return $this->r->container($open, '</table>', $lines, $depth);
    }

    /**
     * C2-H-153: the table keys that are read and never written are left out.
     */
    private function tableAttrs(Table $table): ?Attrs
    {
        $attrs = $this->inline->attrsOf($table->attrs);
        foreach ($attrs === null ? [] : self::READ_KEYS as $key) {
            $attrs?->remove($key);
        }

        return $attrs;
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node\TableColumn> $columns
     * @param int $depth
     */
    private function colgroup(array $columns, int $depth): ?string
    {
        $any = false;
        foreach ($columns as $column) {
            $any = $any || $column->width !== null;
        }
        if (!$any) {
            return null;
        }
        $pad = $this->r->pad($depth);
        $close = $this->r->o->xhtml ? ' />' : '>';
        $out = $pad . '<colgroup>';
        foreach ($columns as $column) {
            $out .= "\n" . $pad . '  <col'
                . ($column->width !== null ? ' style="width: ' . (new ColumnWidth())->percent($column->width) . '%;"' : '')
                . $close;
        }

        return $out . "\n" . $pad . '</colgroup>';
    }

    /**
     * @param array<\MarkupCarve\Carve\Html\Typed\TypedGridRow> $rows
     * @param \MarkupCarve\Carve\Html\Typed\TypedTableGrid $grid
     * @param array<\MarkupCarve\Carve\Ast\Node\TableColumn> $columns
     * @param int $depth
     *
     * @return array<string>
     */
    private function rows(array $rows, TypedTableGrid $grid, array $columns, int $depth): array
    {
        $out = [];
        foreach ($rows as $entry) {
            $row = $entry->row;
            $previous = $this->log->currentTyped;
            $from = count($this->log->losses);
            $this->log->currentTyped = $row;
            $attrs = $this->r->attrs($row->attrs, $row->lang, $row->dir, line: $this->r->line($row->pos));
            $out[] = $this->r->pad($depth) . '<tr' . $attrs . '>'
                . $this->cells($entry, $grid, $columns, $depth) . '</tr>';
            $this->log->currentTyped = $previous;
            if (count($this->log->losses) > $from + 1) {
                $this->log->attributesFirst($row, $from);
            }
        }

        return $out;
    }

    /**
     * C2-H-056 to C2-H-058: a cell spanned by another writes nothing; the grid gives each cell its column.
     *
     * @param \MarkupCarve\Carve\Html\Typed\TypedGridRow $entry
     * @param \MarkupCarve\Carve\Html\Typed\TypedTableGrid $grid
     * @param array<\MarkupCarve\Carve\Ast\Node\TableColumn> $columns
     * @param int $depth
     */
    private function cells(TypedGridRow $entry, TypedTableGrid $grid, array $columns, int $depth): string
    {
        $out = '';
        foreach ($entry->row->children as $cell) {
            if ($cell instanceof TableCell && $cell->span === null) {
                $previous = $this->log->currentTyped;
                $from = count($this->log->losses);
                $this->log->currentTyped = $cell;
                $out .= $this->cell($cell, $entry->group, $grid, $columns, $depth);
                $this->log->currentTyped = $previous;
                if (count($this->log->losses) > $from + 1) {
                    $this->log->attributesFirst($cell, $from);
                }
            }
        }

        return $out;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\TableCell $cell
     * @param \MarkupCarve\Carve\Ast\Node\TableHead|\MarkupCarve\Carve\Ast\Node\TableBody|\MarkupCarve\Carve\Ast\Node\TableFoot $group
     * @param \MarkupCarve\Carve\Html\Typed\TypedTableGrid $grid
     * @param array<\MarkupCarve\Carve\Ast\Node\TableColumn> $columns
     * @param int $depth
     */
    private function cell(TableCell $cell, TableHead|TableBody|TableFoot $group, TypedTableGrid $grid, array $columns, int $depth): string
    {
        $index = $grid->column($cell);
        $header = $cell->header || $index < ($group instanceof TableBody ? $group->rowHeadColumns ?? 0 : 0);
        $tag = $header ? 'th' : 'td';
        $attrs = $this->aw->build(
            $this->structural($cell, $grid, $group instanceof TableHead, $header),
            null,
            $cell->attrs === null ? null : $this->cellAttrs($cell),
            $cell->lang,
            style: $this->style($cell, $columns[$index] ?? null),
            dir: $cell->dir?->value,
        );

        return '<' . $tag . $attrs . '>' . $this->content($cell, $depth) . '</' . $tag . '>';
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Node\TableCell $cell
     * @param \MarkupCarve\Carve\Html\Typed\TypedTableGrid $grid
     * @param bool $head
     * @param bool $header
     *
     * @return array<array{0: string, 1: string|null}>
     */
    private function structural(TableCell $cell, TypedTableGrid $grid, bool $head, bool $header): array
    {
        $structural = [];
        [$rows, $cols] = $grid->spans($cell);
        if ($rows > 1) {
            $structural[] = ['rowspan', (string)$rows];
        }
        if ($cols > 1) {
            $structural[] = ['colspan', (string)$cols];
        }
        if ($header) {
            $structural[] = ['scope', $cell->scope->value ?? ($head ? 'col' : 'row')];
        } elseif ($cell->scope !== null) {
            $structural[] = ['scope', $cell->scope->value];
        }
        if ($cell->headerIds !== null && $cell->headerIds !== []) {
            $structural[] = ['headers', implode(' ', $cell->headerIds)];
        }

        return $structural;
    }

    /**
     * @return array{decl?: string, first?: bool}
     */
    private function style(TableCell $cell, ?TableColumn $column): array
    {
        $decl = [];
        $align = $cell->align ?? $column?->resolvedAlign;
        if ($align !== null) {
            $decl[] = 'text-align: ' . $align->value . ';';
        }
        $valign = $cell->valign ?? $column?->resolvedValign;
        if ($valign !== null) {
            $decl[] = 'vertical-align: ' . $valign->value . ';';
        }

        return $decl === [] ? [] : ['decl' => implode(' ', $decl), 'first' => true];
    }

    /**
     * The authored attributes of a cell without `rowspan` and `colspan`, which the cell's own spans write.
     */
    private function cellAttrs(TableCell $cell): ?Attrs
    {
        $attrs = $this->inline->attrsOf($cell->attrs);
        if ($attrs === null) {
            return null;
        }
        $kept = [];
        foreach ($attrs->pairs as $pair) {
            if (!in_array(strtolower($pair[0]), ['rowspan', 'colspan'], true)) {
                $kept[] = $pair;
            }
        }
        $attrs->pairs = $kept;

        return $attrs;
    }

    /**
     * A cell of one cell paragraph writes its inlines; other content writes its blocks, a lead paragraph on the
     * `<td>` line.
     */
    private function content(TableCell $cell, int $depth): string
    {
        $kids = $cell->children;
        if (count($kids) === 1 && $kids[0] instanceof CellParagraph) {
            return $this->cellText($kids[0]);
        }
        $visible = [];
        foreach ($kids as $kid) {
            if ($kid instanceof CellParagraph || ($kid instanceof BlockContent && $this->r->visible($kid))) {
                $visible[] = $kid;
            }
        }
        $first = '';
        $lead = $visible[0] ?? null;
        if ($lead instanceof BlockContent && $this->r->paragraphLike($lead)) {
            $first = (string)$this->r->lead($lead, 0, false);
            array_shift($visible);
        }
        if ($visible === []) {
            return $first;
        }
        $lines = [];
        foreach ($visible as $block) {
            $html = match (true) {
                $block instanceof CellParagraph => $this->r->pad($depth + 1) . '<p>' . $this->cellText($block) . '</p>',
                $this->r->paragraphLike($block) => $this->r->lead($block, $depth + 1, false),
                default => $this->r->block($block, $depth + 1),
            };
            if ($html !== null) {
                $lines[] = $html;
            }
        }

        return $first . "\n" . implode("\n", $lines) . "\n" . $this->r->pad($depth);
    }

    private function cellText(CellParagraph $paragraph): string
    {
        $outer = $this->inline->cellText;
        $this->inline->cellText = true;
        try {
            return $this->inline->inlines($paragraph->children);
        } finally {
            $this->inline->cellText = $outer;
        }
    }
}
