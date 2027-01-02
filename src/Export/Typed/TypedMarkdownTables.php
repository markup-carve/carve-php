<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\CodeBlock;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableHead;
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
        $placed = new TypedTableSlots($node);
        [$header, $rows] = $this->rows($placed);
        $width = max(count($node->columns), $placed->width);
        $fallback = $header === null ? $this->bodyAligns($placed) : [];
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
     * Markdown::tableRows(): the first row when it is all header cells, and the others. A header row or cell further
     * down, and a cell spanning more than one column or row, are reported.
     *
     * @return array{0: array<string>|null, 1: array<array<string>>}
     */
    private function rows(TypedTableSlots $placed): array
    {
        $header = null;
        $rows = [];
        foreach ($placed->rows as $row) {
            $isHeader = $row->cells !== [];
            // A joining span mark holds no header flag, but with the header mark it makes its row a head row (C2-B-174).
            $hasHeaderCell = $row->group instanceof TableHead;
            foreach ($row->cells as $cell) {
                $hasHeaderCell = $hasHeaderCell || $cell->header;
                $isHeader = $isHeader && ($cell->header || $cell->span !== null);
            }
            $first = $header === null && $rows === [];
            if ($isHeader && $hasHeaderCell && !$first) {
                $this->run->losses->record($row->row, 'table-header-row-demoted', 'Wrote a header row as an ordinary row in Markdown');
            }
            $cells = $this->cells($row, $isHeader);
            if ($isHeader && $first) {
                $header = $cells;
            } else {
                $rows[] = $cells;
            }
        }

        return [$header, $rows];
    }

    /**
     * The text of each slot of a row; a slot that a cell to the left or above covers is empty.
     *
     * @return array<string>
     */
    private function cells(TypedPlacedRow $row, bool $isHeader): array
    {
        $rowHeads = $row->group instanceof TableBody ? $row->group->rowHeadColumns ?? 0 : 0;
        $written = [];
        foreach ($row->cells as $at => $cell) {
            for ($slot = count($written); $slot < $row->slots[$at]; $slot++) {
                $written[] = '';
            }
            // C2-H-056: a cell that starts in a row header column is a header cell too.
            $header = $cell->header || ($cell->span === null && $row->columns[$at] < $rowHeads);
            $written[] = $this->cell($cell, $header && !$isHeader);
        }

        return $written;
    }

    /**
     * Markdown::tableCells() for one cell.
     */
    private function cell(TableCell $cell, bool $demoted): string
    {
        if (($cell->colspan ?? 1) > 1 || ($cell->rowspan ?? 1) > 1 || $this->listTables->isSpanMark($cell)) {
            $this->run->losses->record($cell, 'table-span-flattened', 'Flattened a spanned table cell while rendering markdown');
        }
        if ($demoted) {
            $this->run->losses->record($cell, 'table-header-cell-demoted', 'Wrote a header cell as an ordinary cell in Markdown');
        }

        return $cell->span === null ? $this->cellText($cell) : '';
    }

    /**
     * Markdown::bodyAligns(): each column takes the alignment of its first cell that has one.
     *
     * @return array<int, string|null>
     */
    private function bodyAligns(TypedTableSlots $placed): array
    {
        $aligns = [];
        foreach ($placed->rows as $row) {
            foreach ($row->cells as $at => $cell) {
                $aligns[$row->slots[$at]] ??= $cell->align?->value;
            }
        }

        return $aligns;
    }

    private function cellText(TableCell $cell): string
    {
        foreach ($this->listTables->flattenedLosses($cell) as [$node, $lost]) {
            $this->run->losses->record($node, 'markdown-' . $lost . '-flattened', 'Flattened a ' . $lost . ' in Markdown');
        }
        $this->inline->singleLine++;
        $inCell = $this->inline->inCell;
        $this->inline->inCell = true;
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
            $this->inline->inCell = $inCell;
        }

        return str_replace('|', '\\|', MarkdownSyntax::trimSpace(str_replace(["\r", "\n"], ' ', implode(' ', $parts))));
    }

    private function cellBlockText(BlockContent $child): string
    {
        if ($child instanceof CodeBlock) {
            $content = (string)preg_replace('/\r\n|\r|\n/', ' ', $child->value);

            $special = preg_match('/[\\\\`*~\[\]_<&]/', $content) === 1;

            $code = MarkdownSyntax::trimSpace($special ? MarkdownSyntax::escapeText($content) : MarkdownSyntax::clean($content));
            if ($child->caption === null) {
                return $code;
            }
            $this->run->losses->record($child, 'markdown-caption-flattened', 'Flattened a caption in Markdown');
            $caption = $this->flattened->captionText($child->caption);

            return $code . ($code === '' || $caption === '' ? '' : ' ') . $caption;
        }

        return (string)preg_replace('/\n+/', ' ', MarkdownSyntax::trimSpace($this->blocks->blocks([$child])));
    }
}
