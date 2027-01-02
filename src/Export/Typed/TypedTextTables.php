<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Export\Typed;

use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableFoot;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Export\AnsiText;
use MarkupCarve\Carve\Writer\TextClusters;

/**
 * Tables as plain text rows or an ANSI box (Text::table()), with a loss for each spanned cell.
 *
 * @internal
 */
final class TypedTextTables
{
    public function __construct(private TypedTextExport $export, private TypedTextInlines $inline)
    {
    }

    /**
     * A table; any other kind left over writes nothing at its place (a comment, a footnote, frontmatter).
     */
    public function block(BlockContent $node): string
    {
        return $node instanceof Table ? $this->table($node) : '';
    }

    private function table(Table $node): string
    {
        $rows = [];
        foreach ($node->children as $section) {
            if (!$section instanceof TableHead && !$section instanceof TableBody && !$section instanceof TableFoot) {
                continue;
            }
            foreach ($section->children as $row) {
                if ($row instanceof TableRow) {
                    $rows[] = $this->cells($row);
                }
            }
        }
        if ($this->inline->ansi) {
            $out = $this->box($rows);
        } else {
            $out = '';
            foreach ($rows as $cells) {
                $out .= implode(' | ', array_column($cells, 0)) . "\n";
            }
        }
        if ($node->caption === null) {
            return $out . "\n";
        }

        return $this->inline->ansi
            ? $out . $this->export->captionBlock($node->caption)
            : AnsiText::trimEnd($out) . "\n" . $this->export->captionLine($node->caption) . "\n\n";
    }

    /**
     * @return array<array{0: string, 1: bool}> Each cell's text and whether it is a header cell.
     */
    private function cells(TableRow $row): array
    {
        $cells = [];
        foreach ($row->children as $cell) {
            if (!$cell instanceof TableCell) {
                continue;
            }
            if (($cell->colspan ?? 1) > 1 || ($cell->rowspan ?? 1) > 1) {
                $this->inline->losses->record(
                    $cell,
                    'table-span-flattened',
                    'Flattened a spanned table cell while rendering ' . $this->inline->target->value,
                );
            }
            // A cell a span covers writes nothing in plain text, and an empty cell in a box.
            if ($cell->span === null) {
                $cells[] = [$this->text($cell), $cell->header];
            } elseif ($this->inline->ansi) {
                $cells[] = ['', $cell->header];
            }
        }

        return $cells;
    }

    private function text(TableCell $cell): string
    {
        $out = '';
        foreach ($cell->children as $child) {
            $out .= match (true) {
                $child instanceof CellParagraph => $this->inline->inlines($child->children),
                $child instanceof BlockContent => $this->export->blocks([$child]) . "\n",
                default => '',
            };
        }

        $line = $this->inline->oneLine($out);

        // A terminal draws a tab up to its next tab stop, which would move the borders after it.
        return $this->inline->ansi ? strtr($line, "\t", ' ') : $line;
    }

    /**
     * @param array<array<array{0: string, 1: bool}>> $rows
     */
    private function box(array $rows): string
    {
        if ($rows === []) {
            return '';
        }
        $columns = max(array_map('count', $rows));
        $clusters = new TextClusters();
        $widths = array_fill(0, $columns, 0);
        foreach ($rows as $row) {
            foreach ($row as $at => [$text]) {
                $widths[$at] = max($widths[$at], AnsiText::displayWidth(AnsiText::stripAnsi($text), $clusters));
            }
        }
        $out = $this->border('┌', '┬', '┐', $widths);
        $bar = $this->inline->style('│', AnsiText::DIM);
        $headed = false;
        foreach ($rows as $row) {
            $header = $row !== [] && !in_array(false, array_column($row, 1), true);
            $parts = [];
            foreach ($widths as $at => $width) {
                $text = $row[$at][0] ?? '';
                $padded = $text . str_repeat(' ', max(0, $width - AnsiText::displayWidth(AnsiText::stripAnsi($text), $clusters)));
                $parts[] = ' ' . ($header ? $this->inline->style($padded, AnsiText::BOLD) : $padded) . ' ';
            }
            $out .= $bar . implode($bar, $parts) . $bar . "\n";
            if ($header && !$headed) {
                $out .= $this->border('├', '┼', '┤', $widths);
                $headed = true;
            }
        }

        return $out . $this->border('└', '┴', '┘', $widths);
    }

    /**
     * @param string $left
     * @param string $cross
     * @param string $right
     * @param array<int> $widths
     */
    private function border(string $left, string $cross, string $right, array $widths): string
    {
        $line = $left . implode($cross, array_map(static fn (int $width): string => str_repeat('─', $width + 2), $widths)) . $right;

        return $this->inline->style($line, AnsiText::DIM) . "\n";
    }
}
