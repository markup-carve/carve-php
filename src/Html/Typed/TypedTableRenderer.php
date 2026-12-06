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
use MarkupCarve\Carve\Attrs;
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
    /**
     * @var array<string>
     */
    private const READ_KEYS = [
        'aligns', 'valigns', 'widths', 'header-rows', 'footer-rows', 'body-rows', 'body-header-rows', 'body-header-cols',
    ];

    public function __construct(private TypedHtmlRenderer $r, private TypedInlineRenderer $inline, private AttrWriter $aw)
    {
    }

    public function table(Table $table, int $depth): string
    {
        if ($table->caption !== null) {
            throw new UnsupportedNode();
        }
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
            $rowHeads = $group instanceof TableBody ? $group->rowHeadColumns ?? 0 : 0;
            $rows = $this->rows($group->children, $group instanceof TableHead, $rowHeads, $table->columns, $depth + 2);
            if ($rows !== []) {
                $open = '<' . $tag . $this->r->attrs($group->attrs, $group->lang, $group->dir) . '>';
                $lines[] = $pad . $open . "\n" . implode("\n", $rows) . "\n" . $pad . '</' . $tag . '>';
            }
        }
        $open = '<table' . $this->aw->build([], null, $this->tableAttrs($table), $table->lang, dir: $table->dir) . '>';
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
     * @param array<\MarkupCarve\Carve\Ast\Generated\TableColumn> $columns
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
                . ($column->width !== null ? ' style="width: ' . TableRenderer::decimal($column->width * 100) . '%;"' : '')
                . $close;
        }

        return $out . "\n" . $pad . '</colgroup>';
    }

    /**
     * @param array<\MarkupCarve\Carve\Ast\Node> $children
     * @param bool $head The rows of a `<thead>`, whose header cells take `scope="col"`.
     * @param int $rowHeads The leading columns of a body that are row headers.
     * @param array<\MarkupCarve\Carve\Ast\Generated\TableColumn> $columns
     * @param int $depth
     *
     * @return array<string>
     */
    private function rows(array $children, bool $head, int $rowHeads, array $columns, int $depth): array
    {
        $rows = [];
        foreach ($children as $row) {
            if (!$row instanceof TableRow) {
                continue;
            }
            $rows[] = $this->r->pad($depth) . '<tr' . $this->r->attrs($row->attrs, $row->lang, $row->dir) . '>'
                . $this->cells($row, $head, $rowHeads, $columns) . '</tr>';
        }

        return $rows;
    }

    /**
     * C2-H-056 to C2-H-058; without spans the grid column of a cell is its place in the row.
     *
     * @param \MarkupCarve\Carve\Ast\Generated\TableRow $row
     * @param bool $head
     * @param int $rowHeads
     * @param array<\MarkupCarve\Carve\Ast\Generated\TableColumn> $columns
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    private function cells(TableRow $row, bool $head, int $rowHeads, array $columns): string
    {
        $out = '';
        foreach ($row->children as $index => $cell) {
            if (!$cell instanceof TableCell) {
                throw new UnsupportedNode();
            }
            if ($cell->span !== null || ($cell->colspan ?? 1) > 1 || ($cell->rowspan ?? 1) > 1) {
                throw new UnsupportedNode();
            }
            $header = $cell->header || $index < $rowHeads;
            $tag = $header ? 'th' : 'td';
            $attrs = $this->aw->build(
                $this->structural($cell, $head, $header),
                null,
                $cell->attrs === null ? null : $this->cellAttrs($cell),
                $cell->lang,
                style: $this->style($cell, $columns[$index] ?? null),
                dir: $cell->dir,
            );
            $out .= '<' . $tag . $attrs . '>' . $this->content($cell) . '</' . $tag . '>';
        }

        return $out;
    }

    /**
     * @param \MarkupCarve\Carve\Ast\Generated\TableCell $cell
     * @param bool $head
     * @param bool $header
     *
     * @return array<array{0: string, 1: string|null}>
     */
    private function structural(TableCell $cell, bool $head, bool $header): array
    {
        $structural = [];
        if ($header) {
            $structural[] = ['scope', $cell->scope ?? ($head ? 'col' : 'row')];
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
    private function style(TableCell $cell, ?TableColumn $column): array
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

    private function content(TableCell $cell): string
    {
        $kids = $cell->children;
        if (count($kids) !== 1 || !$kids[0] instanceof CellParagraph) {
            throw new UnsupportedNode();
        }

        return $this->inline->inlines($kids[0]->children);
    }
}
