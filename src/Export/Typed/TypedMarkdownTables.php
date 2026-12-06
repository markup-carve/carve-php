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
use MarkupCarve\Carve\Export\Markdown;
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

    public function __construct(private TypedMarkdownExport $blocks, private TypedMarkdownInlines $inline)
    {
    }

    /**
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     */
    public function table(Table $node): string
    {
        if ($node->caption !== null) {
            throw new UnsupportedNode();
        }
        [$header, $rows] = $this->rows($node);
        $width = max(count($node->columns), count($header ?? []), ...array_map('count', $rows ?: [[]]));
        $fallback = $header === null ? $this->bodyAligns($node) : [];
        $align = [];
        for ($at = 0; $at < $width; $at++) {
            $column = $node->columns[$at] ?? null;
            $align[] = self::ALIGN_ROW[$column->resolvedAlign ?? $column->align ?? $fallback[$at] ?? ''] ?? '---';
        }
        $out = $this->row($header ?? [], $width) . "\n| " . implode(' | ', $align) . " |\n";
        foreach ($rows as $row) {
            $out .= $this->row($row, $width) . "\n";
        }

        return $out . "\n";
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
     * down, and a span, record a loss.
     *
     * @throws \MarkupCarve\Carve\Html\Typed\UnsupportedNode
     *
     * @return array{0: array<string>|null, 1: array<array<string>>}
     */
    private function rows(Table $node): array
    {
        $header = null;
        $rows = [];
        foreach ($this->tableRows($node) as $row) {
            $isHeader = $row->children !== [];
            foreach ($row->children as $cell) {
                if (!$cell instanceof TableCell || $cell->span !== null || ($cell->colspan ?? 1) > 1 || ($cell->rowspan ?? 1) > 1) {
                    throw new UnsupportedNode();
                }
                $isHeader = $isHeader && $cell->header;
            }
            $first = $header === null && $rows === [];
            if ($isHeader ? !$first : $this->holdsHeaderCell($row)) {
                throw new UnsupportedNode();
            }
            $cells = [];
            foreach ($row->children as $cell) {
                $cells[] = $this->cellText($cell);
            }
            if ($isHeader) {
                $header = $cells;
            } else {
                $rows[] = $cells;
            }
        }

        return [$header, $rows];
    }

    private function holdsHeaderCell(TableRow $row): bool
    {
        foreach ($row->children as $cell) {
            if ($cell instanceof TableCell && $cell->header) {
                return true;
            }
        }

        return false;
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
                $aligns[$at] ??= $cell instanceof TableCell ? $cell->align : null;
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

        return str_replace('|', '\\|', Markdown::trimSpace(str_replace(["\r", "\n"], ' ', implode(' ', $parts))));
    }

    private function cellBlockText(BlockContent $child): string
    {
        if ($child instanceof CodeBlock) {
            $content = (string)preg_replace('/\r\n|\r|\n/', ' ', $child->value);

            $special = preg_match('/[\\\\`*~\[\]_<&]/', $content) === 1;

            return Markdown::trimSpace($special ? Markdown::escapeText($content) : Markdown::clean($content));
        }

        return (string)preg_replace('/\n+/', ' ', Markdown::trimSpace($this->blocks->blocks([$child])));
    }
}
