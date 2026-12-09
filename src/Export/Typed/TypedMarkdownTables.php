<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Generated\CellParagraph;
use MarkupCarve\Carve\Ast\Generated\CodeBlock;
use MarkupCarve\Carve\Ast\Generated\Table;
use MarkupCarve\Carve\Ast\Generated\TableBody;
use MarkupCarve\Carve\Ast\Generated\TableCell;
use MarkupCarve\Carve\Ast\Generated\TableFoot;
use MarkupCarve\Carve\Ast\Generated\TableHead;
use MarkupCarve\Carve\Ast\Generated\TableRow;
use MarkupCarve\Carve\Export\MarkdownSyntax;
use MarkupCarve\Carve\Html\Typed\UnsupportedNode;

/**
 * Readonly tables as GFM tables, the output of Markdown::table() for tables that lose nothing: no caption, no spans,
 * and header cells only in the first row.
 *
 * @internal
 */
final class TypedMarkdownTables
{
    /**
     * @var array<string, string>
     */
    private const ALIGN_ROW = ['left' => ':---', 'center' => ':---:', 'right' => '---:'];

    public function __construct(
        private TypedMarkdownExport $blocks,
        private TypedMarkdownInlines $inline,
        private TypedMarkdownFlattened $flattened,
        private TypedMarkdownRun $run,
        private TypedMarkdownListTable $listTables,
    ) {
    }

    public function table(Table $node): string
    {
        [$header, $rows] = $this->rows($node);
        $width = max(count($node->columns), count($header ?? []), ...array_map('count', $rows ?: [[]]));
        $fallback = $header === null ? $this->bodyAligns($node) : [];
        $align = [];
        for ($at = 0; $at < $width; $at++) {
            $column = $node->columns[$at] ?? null;
            $align[] = self::ALIGN_ROW[$column->resolvedAlign->value ?? $column->align->value ?? $fallback[$at] ?? ''] ?? '---';
        }
        $out = $this->row($header ?? [], $width) . "\n| " . implode(' | ', $align) . " |\n";
        foreach ($rows as $row) {
            $out .= $this->row($row, $width) . "\n";
        }

        return $this->flattened->captioned($node, $out . "\n", $node->caption, "\n\n");
    }

    /**
     * @param array<string> $cells
     * @param int $width
     */
    private function row(array $cells, int $width): string
    {
        return '| ' . implode(' | ', array_pad($cells, $width, '')) . ' |';
    }

    /**
     * The rows of each section. A comment between rows writes nothing.
     *
     * @return array<\MarkupCarve\Carve\Ast\Generated\TableRow>
     */
    private function tableRows(Table $node): array
    {
        $rows = [];
        foreach ($node->children as $section) {
            if (!$section instanceof TableHead && !$section instanceof TableBody && !$section instanceof TableFoot) {
                continue;
            }
            foreach ($section->children as $row) {
                if ($row instanceof TableRow) {
                    $rows[] = $row;
                }
            }
        }

        return $rows;
    }

    /**
     * Markdown::tableRows(): the first row when it is all header cells, and the others. A header row or cell further
     * down, and a cell spanning more than one column or row, are reported. A span placeholder takes the engine path.
     *
     * @return array{0: array<string>|null, 1: array<array<string>>}
     */
    private function rows(Table $node): array
    {
        $header = null;
        $rows = [];
        foreach ($this->tableRows($node) as $row) {
            $rowCells = $this->cells($row);
            $isHeader = $rowCells !== [];
            foreach ($rowCells as $cell) {
                $isHeader = $isHeader && ($cell->header || $cell->span !== null);
            }
            $first = $header === null && $rows === [];
            if ($isHeader && !$first) {
                $this->run->losses->record($row, 'table-header-row-demoted', 'Wrote a header row as an ordinary row in Markdown');
            }
            $cells = [];
            foreach ($rowCells as $cell) {
                $cells[] = $this->cell($cell, $isHeader);
            }
            if ($isHeader && $first) {
                $header = $cells;
            } else {
                $rows[] = $cells;
            }
        }

        return [$header, $rows];
    }

    /**
     * The cells of a row; any other node takes the engine path.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     *
     * @return array<\MarkupCarve\Carve\Ast\Generated\TableCell>
     */
    private function cells(TableRow $row): array
    {
        $cells = [];
        foreach ($row->children as $cell) {
            if (!$cell instanceof TableCell) {
                throw new UnsupportedNode();
            }
            $cells[] = $cell;
        }

        return $cells;
    }

    /**
     * Markdown::tableCells() for one cell.
     */
    private function cell(TableCell $cell, bool $headerRow): string
    {
        if (($cell->colspan ?? 1) > 1 || ($cell->rowspan ?? 1) > 1 || $this->listTables->isSpanMark($cell)) {
            $this->run->losses->record($cell, 'table-span-flattened', 'Flattened a spanned table cell while rendering markdown');
        }
        if (!$headerRow && $cell->header) {
            $this->run->losses->record($cell, 'table-header-cell-demoted', 'Wrote a header cell as an ordinary cell in Markdown');
        }

        return $cell->span === null ? $this->cellText($cell) : '';
    }

    /**
     * Markdown::bodyAligns(): each column takes the alignment of its first cell that has one.
     *
     * @return array<int, string|null>
     */
    private function bodyAligns(Table $node): array
    {
        $aligns = [];
        foreach ($this->tableRows($node) as $row) {
            foreach ($row->children as $at => $cell) {
                $aligns[$at] ??= $cell instanceof TableCell ? $cell->align?->value : null;
            }
        }

        return $aligns;
    }

    private function cellText(TableCell $cell): string
    {
        $this->inline->singleLine++;
        try {
            $parts = [];
            foreach ($cell->children as $child) {
                $parts[] = match (true) {
                    $child instanceof CellParagraph => $this->inline->inlines($child->children),
                    $child instanceof BlockContent => $this->cellBlockText($child),
                    default => throw new UnsupportedNode(),
                };
            }
        } finally {
            $this->inline->singleLine--;
        }

        return str_replace('|', '\\|', MarkdownSyntax::trimSpace(str_replace(["\r", "\n"], ' ', implode(' ', $parts))));
    }

    private function cellBlockText(BlockContent $child): string
    {
        if ($child instanceof CodeBlock) {
            $content = (string)preg_replace('/\r\n|\r|\n/', ' ', $child->value);

            $special = preg_match('/[\\\\`*~\[\]_<&]/', $content) === 1;

            return MarkdownSyntax::trimSpace($special ? MarkdownSyntax::escapeText($content) : MarkdownSyntax::clean($content));
        }

        return (string)preg_replace('/\n+/', ' ', MarkdownSyntax::trimSpace($this->blocks->blocks([$child])));
    }
}
