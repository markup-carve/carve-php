<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html\Typed;

use MarkupCarve\Carve\Ast\Generated\CellParagraph;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\TableBody;
use MarkupCarve\Carve\Ast\Generated\TableCell;
use MarkupCarve\Carve\Ast\Generated\TableColumn;
use MarkupCarve\Carve\Ast\Generated\TableFoot;
use MarkupCarve\Carve\Ast\Generated\TableHead;
use MarkupCarve\Carve\Ast\Generated\TableRow;
use MarkupCarve\Carve\Html\AttrWriter;
use MarkupCarve\Carve\Html\TableRenderer;

/**
 * Tables without spans or captions from readonly nodes, the output of TableRenderer for them (C2-H-055 to C2-H-061,
 * C2-H-152).
 *
 * @internal
 */
final class TypedTableRenderer
{
    public function __construct(private TypedHtmlRenderer $r, private TypedInlineRenderer $inline, private AttrWriter $aw)
    {
    }

    public function table(Table $table, int $depth): string
    {
        if ($table->caption !== null) {
            throw new UnsupportedNode();
        }
        TypedInlineRenderer::plain($table->attrs, $table->lang, $table->dir);
        $lines = [];
        $colgroup = $this->colgroup($table->columns, $depth + 1);
        if ($colgroup !== null) {
            $lines[] = $colgroup;
        }
        $pad = $this->r->pad($depth + 1);
        foreach ($table->children as $group) {
            $tag = match (true) {
                $group instanceof TableHead => 'thead',
                $group instanceof TableBody => 'tbody',
                $group instanceof TableFoot => 'tfoot',
                default => null,
            };
            if ($tag === null) {
                continue;
            }
            TypedInlineRenderer::plain($group->attrs, $group->lang, $group->dir);
            $rows = $this->rows($group, $table->columns, $depth + 2);
            if ($rows !== []) {
                $lines[] = $pad . '<' . $tag . '>' . "\n" . implode("\n", $rows) . "\n" . $pad . '</' . $tag . '>';
            }
        }
        if ($lines === []) {
            return $this->r->pad($depth) . "<table>\n" . $this->r->pad($depth) . '</table>';
        }

        return $this->r->container('<table>', '</table>', $lines, $depth);
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Generated\TableColumn> $columns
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
                . ($column->width !== null ? ' style="width: ' . TableRenderer::decimal($column->width * 100) . '%;"' : '')
                . $close;
        }

        return $out . "\n" . $pad . '</colgroup>';
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\TableHead|\MarkupCarve\Carve\Ast\Generated\TableBody|\MarkupCarve\Carve\Ast\Generated\TableFoot $group
     * @param array<\MarkupCarve\Carve\Ast\Generated\TableColumn> $columns
     *
     * @return array<string>
     */
    private function rows(TableHead|TableBody|TableFoot $group, array $columns, int $depth): array
    {
        $rows = [];
        foreach ($group->children as $row) {
            if (!$row instanceof TableRow) {
                continue;
            }
            TypedInlineRenderer::plain($row->attrs, $row->lang, $row->dir);
            $rows[] = $this->r->pad($depth) . '<tr>' . $this->cells($row, $group, $columns) . '</tr>';
        }

        return $rows;
    }

    /**
     * C2-H-056 to C2-H-058; without spans the grid column of a cell is its place in the row.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\TableRow $row
     * @param \MarkupCarve\Carve\Ast\Generated\TableHead|\MarkupCarve\Carve\Ast\Generated\TableBody|\MarkupCarve\Carve\Ast\Generated\TableFoot $group
     * @param array<\MarkupCarve\Carve\Ast\Generated\TableColumn> $columns
     */
    private function cells(TableRow $row, TableHead|TableBody|TableFoot $group, array $columns): string
    {
        $out = '';
        $rowHeads = $group instanceof TableBody ? $group->rowHeadColumns ?? 0 : 0;
        foreach ($row->children as $index => $cell) {
            if (!$cell instanceof TableCell) {
                throw new UnsupportedNode();
            }
            if ($cell->span !== null || ($cell->colspan ?? 1) > 1 || ($cell->rowspan ?? 1) > 1) {
                throw new UnsupportedNode();
            }
            TypedInlineRenderer::plain($cell->attrs, $cell->lang, $cell->dir);
            $header = $cell->header || $index < $rowHeads;
            $tag = $header ? 'th' : 'td';
            $attrs = $this->aw->build(
                self::structural($cell, $group, $header),
                null,
                null,
                style: self::style($cell, $columns[$index] ?? null),
            );
            $out .= '<' . $tag . $attrs . '>' . $this->content($cell) . '</' . $tag . '>';
        }

        return $out;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\TableCell $cell
     * @param \MarkupCarve\Carve\Ast\Generated\TableHead|\MarkupCarve\Carve\Ast\Generated\TableBody|\MarkupCarve\Carve\Ast\Generated\TableFoot $group
     *
     * @return array<array{0: string, 1: string|null}>
     */
    private static function structural(TableCell $cell, TableHead|TableBody|TableFoot $group, bool $header): array
    {
        $structural = [];
        if ($header) {
            $structural[] = ['scope', $cell->scope ?? ($group instanceof TableHead ? 'col' : 'row')];
        } elseif ($cell->scope !== null) {
            $structural[] = ['scope', $cell->scope];
        }
        if ($cell->headerIds !== null && $cell->headerIds !== []) {
            $structural[] = ['headers', implode(' ', $cell->headerIds)];
        }

        return $structural;
    }

    /**
     * @return array{decl?: string, first?: bool}
     */
    private static function style(TableCell $cell, ?TableColumn $column): array
    {
        $decl = [];
        $align = $cell->align ?? $column?->resolvedAlign;
        if ($align !== null && $align !== 'none') {
            $decl[] = 'text-align: ' . $align . ';';
        }
        $valign = $cell->valign ?? $column?->resolvedValign;
        if ($valign !== null) {
            $decl[] = 'vertical-align: ' . $valign . ';';
        }

        return $decl === [] ? [] : ['decl' => implode(' ', $decl), 'first' => true];
    }

    private function content(TableCell $cell): string
    {
        $kids = $cell->children;
        if (count($kids) !== 1 || !$kids[0] instanceof CellParagraph) {
            throw new UnsupportedNode();
        }
        TypedInlineRenderer::plain($kids[0]->attrs, $kids[0]->lang, $kids[0]->dir);

        return $this->inline->inlines($kids[0]->children);
    }
}
