<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use Closure;
use MarkupCarve\Carve\Ast\BlockContent;
use MarkupCarve\Carve\Ast\EditorTreeMap;
use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\CellParagraph;
use MarkupCarve\Carve\Ast\Node\Document;
use MarkupCarve\Carve\Ast\Node\Table;
use MarkupCarve\Carve\Ast\Node\TableBody;
use MarkupCarve\Carve\Ast\Node\TableCell;
use MarkupCarve\Carve\Ast\Node\TableFoot;
use MarkupCarve\Carve\Ast\Node\TableHead;
use MarkupCarve\Carve\Ast\Node\TableRow;
use MarkupCarve\Carve\Ast\Node\Text;
use MarkupCarve\Carve\Layout\Layout;
use MarkupCarve\Carve\Layout\SourceFormat;
use MarkupCarve\Carve\Writer\NodeRead;

/**
 * Tables of readonly nodes as ProseMirror tables: rectangular, with the sections, comments and span marks they cannot
 * hold kept in `carve`.
 *
 * @phpstan-import-type EditorAttributes from \MarkupCarve\Carve\ProseMirror\Kit
 * @phpstan-import-type EditorNode from \MarkupCarve\Carve\ProseMirror\Kit
 * @phpstan-import-type EditorNodes from \MarkupCarve\Carve\ProseMirror\Kit
 *
 * @internal
 */
final class ProseMirrorTables
{
    private DelimitedCells $delimited;

    /**
     * @var array<int, string>
     */
    private array $dataTables = [];

    /**
     * @param \MarkupCarve\Carve\ProseMirror\TreeJson $json
     * @param \Closure(\MarkupCarve\Carve\Ast\Node\TableCell): array<int, EditorNode> $cellContent
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     * @param \MarkupCarve\Carve\ProseMirror\InlineEdits $edits
     */
    public function __construct(private TreeJson $json, private Closure $cellContent, Document $tree, ?Layout $layout, InlineEdits $edits)
    {
        $this->delimited = new DelimitedCells($edits);
        $map = null;
        foreach ($layout->nodes ?? [] as $entry) {
            if ($entry->sourceFormat === SourceFormat::Csv || $entry->sourceFormat === SourceFormat::Tsv) {
                $map ??= EditorTreeMap::of($tree);
                $table = $map->at($entry->path);
                if ($table instanceof Table) {
                    $this->dataTables[spl_object_id($table)] = $entry->sourceFormat->value;
                }
            }
        }
    }

    /**
     * The formats of the CSV and TSV tables an opaque editor block holds, by path.
     *
     * @return array<array{string, string}>
     */
    public function formatsIn(object $node): array
    {
        return $this->dataTables === [] ? [] : $this->inside($node);
    }

    /**
     * The path and format of each table below `$value`.
     *
     * @param mixed $value
     * @param string $path
     *
     * @return array<array{string, string}>
     */
    private function inside(mixed $value, string $path = ''): array
    {
        $found = [];
        if ($value instanceof Table && isset($this->dataTables[spl_object_id($value)])) {
            $found[] = [$path, $this->dataTables[spl_object_id($value)]];
        }
        if ($value instanceof Node) {
            $value = get_object_vars($value);
        }
        foreach (is_array($value) ? $value : [] as $key => $item) {
            array_push($found, ...$this->inside($item, $path . '/' . $key));
        }

        return $found;
    }

    /**
     * The ProseMirror table, or null for a table it cannot hold, which loads as an atom.
     *
     * @return array{type: 'table', attrs: EditorAttributes, content: EditorNodes}|null
     */
    public function table(Table $node): ?array
    {
        [$marks, $bare] = $this->spanKinds($node);
        $sections = [];
        $rows = [];
        foreach ($node->children as $index => $section) {
            $sections[] = $section instanceof TableHead || $section instanceof TableBody || $section instanceof TableFoot
                ? $this->tableSection($section, $section->children, $index, $rows, $marks)
                : ['$node' => $this->json->clean($section)];
        }
        if ($rows === [] || in_array([], array_column($rows, 'content'), true)) {
            return null;
        }
        // ProseMirror tables are rectangular: short rows get marked padding cells, which the way back drops while empty.
        $sizes = $this->rowSpans($rows);
        $widths = Kit::gridWidths($sizes);
        $written = $this->writtenWidths($rows, $sizes) ?? $widths;
        $width = $widths === [] ? 0 : max($widths);
        $writtenWidth = $written === [] ? 0 : max($written);
        $pad = ['type' => 'tableCell', 'attrs' => ['carve' => ['$pad' => true]], 'content' => [['type' => 'paragraph']]];
        foreach ($rows as $i => $row) {
            $missing = $width - $widths[$i];
            if ($missing === 0) {
                continue;
            }
            // The columns that are never written share the last padding cell, so no count sets the number of cells.
            $length = max(1, min($missing, $writtenWidth - $written[$i]));
            $cells = array_fill(0, $length, $pad);
            if ($missing > $length) {
                $rest = $missing - $length + 1;
                $cells[$length - 1]['attrs'] = ['carve' => ['$pad' => true, '$padColumns' => $rest], 'colspan' => $rest];
            }
            $rows[$i]['content'] = [...Kit::nodes($row['content']), ...$cells];
        }
        $carve = $this->json->fields($node, ['caption']);
        $carve['$sections'] = $sections;
        if ($this->isDataTable($node) && $this->allowsData($this->json->clean($node))) {
            $carve['$data'] = $this->dataTables[spl_object_id($node)] ?? SourceFormat::Csv->value;
        }
        if ($marks) {
            $carve['$rowCount'] = count($rows);
            $carve['$rowSections'] = [];
            foreach ($rows as $row) {
                $carve['$rowSections'][] = Kit::carveOf($row)['$section'];
            }
        }
        if ($bare) {
            $carve['$bareSpans'] = true;
        }

        return ['type' => 'table', 'attrs' => ['carve' => $carve], 'content' => $rows];
    }

    /**
     * The row widths with each count as it is written, null where no count is above the limit (C2-W-145).
     *
     * @param array<int, EditorNode> $rows
     * @param list<list<array{int, int}>> $sizes
     *
     * @return array<int>|null
     */
    private function writtenWidths(array $rows, array $sizes): ?array
    {
        $wide = array_filter($sizes, static fn (array $cells): bool => max([0, ...array_column($cells, 0)]) > NodeRead::WRITTEN_COLSPAN);
        if ($wide === []) {
            return null;
        }
        $spans = new TableSpans();
        $written = [];
        foreach ($sizes as $index => $cells) {
            $marked = isset($wide[$index]) ? $spans->marked(Kit::carveOf($rows[$index])['$spanPattern'] ?? null) : [];
            $row = [];
            foreach ($cells as $at => [$colspan, $rowspan]) {
                $row[] = [min($colspan, max(NodeRead::WRITTEN_COLSPAN, $marked[$at] ?? 1)), $rowspan];
            }
            $written[] = $row;
        }

        return Kit::gridWidths($written);
    }

    /**
     * @param array<int, EditorNode> $rows
     *
     * @return list<list<array{int, int}>>
     */
    private function rowSpans(array $rows): array
    {
        $spans = [];
        foreach ($rows as $row) {
            $cells = [];
            foreach (Kit::nodes($row['content']) as $cell) {
                $attrs = Kit::map($cell['attrs'] ?? null);
                $cells[] = [Kit::spanCount($attrs['colspan'] ?? null), Kit::spanCount($attrs['rowspan'] ?? null)];
            }
            $spans[] = $cells;
        }

        return $spans;
    }

    /**
     * @param array<string, mixed> $table
     */
    private function allowsData(array $table): bool
    {
        return $this->delimited->allowed($table, Kit::nodes($table['children'] ?? null));
    }

    private function isDataTable(Table $node): bool
    {
        if (isset($this->dataTables[spl_object_id($node)])) {
            return true;
        }
        foreach ($this->rowsOf($node) as $row) {
            foreach ($row->children as $cell) {
                if ($cell instanceof TableCell && $this->needsDataTable($cell)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function needsDataTable(TableCell $cell): bool
    {
        $first = $last = null;
        foreach ($cell->children as $child) {
            if ($child instanceof CellParagraph && $child->children !== []) {
                $first ??= $child->children[0];
                $last = $child->children[array_key_last($child->children)];
            }
        }

        return ($first instanceof Text && preg_match('/^[ \t]|\n/', $first->value))
            || ($last instanceof Text && preg_match('/[ \t]$/', $last->value));
    }

    /**
     * @return array{bool, bool}
     */
    private function spanKinds(Table $node): array
    {
        $counted = false;
        foreach ($this->rowsOf($node) as $row) {
            foreach ($row->children as $cell) {
                if (!$cell instanceof TableCell) {
                    continue;
                }
                if ($cell->span !== null) {
                    return [true, false];
                }
                $counted = $counted || ($cell->colspan ?? 1) > 1 || ($cell->rowspan ?? 1) > 1;
            }
        }

        return [false, $counted];
    }

    /**
     * @return array<\MarkupCarve\Carve\Ast\Node\TableRow>
     */
    private function rowsOf(Table $node): array
    {
        $rows = [];
        foreach ($node->children as $section) {
            if ($section instanceof TableHead || $section instanceof TableBody || $section instanceof TableFoot) {
                foreach ($section->children as $row) {
                    if ($row instanceof TableRow) {
                        $rows[] = $row;
                    }
                }
            }
        }

        return $rows;
    }

    /**
     * The `$sections` entry of a table section; its rows are appended to `$rows`.
     *
     * @param \MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent $section
     * @param array<\MarkupCarve\Carve\Ast\Node|\MarkupCarve\Carve\Ast\BlockContent|\MarkupCarve\Carve\Ast\InlineContent> $sectionRows
     * @param int $index
     * @param array<int, EditorNode> $rows
     * @param bool $marks
     *
     * @return array<string, mixed>
     */
    private function tableSection(
        Node|BlockContent|InlineContent $section,
        array $sectionRows,
        int $index,
        array &$rows,
        bool $marks,
    ): array {
        $entry = ['type' => $section->type()->value] + $this->json->fields($section);
        $before = [];
        $hasRow = false;
        foreach ($sectionRows as $row) {
            if (!$row instanceof TableRow) {
                $before[] = $this->json->clean($row);

                continue;
            }
            $hasRow = true;
            $carve = $this->json->fields($row);
            $carve['$section'] = $index;
            if ($marks) {
                $carve += $this->spanFields($row, count($rows));
            }
            if ($before !== []) {
                $carve['$before'] = $before;
            }
            $before = [];
            // ProseMirror has no cell where a span mark stands: the covering cell's counts span it.
            $cells = array_values(array_filter(
                $row->children,
                static fn (Node|BlockContent|InlineContent $cell): bool => $cell instanceof TableCell && $cell->span === null,
            ));
            $content = array_map($this->cell(...), $cells);
            if ($marks) {
                foreach ($content as $at => $cell) {
                    $attrs = Kit::map($cell['attrs']);
                    $attrs['carve'] = Kit::carveOf($cell) + ['$cellIndex' => $at];
                    $content[$at]['attrs'] = $attrs;
                }
            }
            $th = array_filter($content, static fn (array $c): bool => $c['type'] !== 'tableHeader') === [];
            if (!$section instanceof TableHead && $content !== [] && $th) {
                $carve['$th'] = true;
            }
            $rows[] = [
                'type' => 'tableRow',
                'attrs' => ['carve' => $carve],
                'content' => $content,
            ];
        }
        if ($before !== []) {
            $entry['$after'] = $before;
        }
        if (!$hasRow) {
            $entry['$empty'] = true;
        }

        return $entry;
    }

    /**
     * @return array{type: 'tableHeader'|'tableCell', attrs: EditorAttributes, content: EditorNodes}
     */
    private function cell(TableCell $cell): array
    {
        $content = ($this->cellContent)($cell);
        $carve = $this->json->fields($cell, ['header', 'colspan', 'rowspan']);
        if ($content === []) {
            $carve['$empty'] = true;
        }
        $attrs = ['carve' => Kit::carveAttr($carve)];
        if ($cell->colspan !== null && $cell->colspan > 1) {
            $attrs['colspan'] = $cell->colspan;
        }
        if ($cell->rowspan !== null && $cell->rowspan > 1) {
            $attrs['rowspan'] = $cell->rowspan;
        }

        return [
            'type' => $cell->header ? 'tableHeader' : 'tableCell',
            'attrs' => $attrs,
            'content' => $content !== [] ? $content : [['type' => 'paragraph']],
        ];
    }

    /**
     * @return array{
     *     '$rowIndex': int, '$bareSpans'?: true, '$spanPattern'?: list<string|null>,
     *     '$spanCounts': list<array{int, int}>, '$spanHeaders': list<bool>
     * }
     */
    private function spanFields(TableRow $row, int $index): array
    {
        $pattern = [];
        $counts = [];
        $headers = [];
        foreach ($row->children as $cell) {
            if (!$cell instanceof TableCell) {
                continue;
            }
            $pattern[] = $cell->span?->value;
            if ($cell->span === null) {
                $counts[] = [Kit::spanCount($cell->colspan), Kit::spanCount($cell->rowspan)];
                $headers[] = $cell->header;
            }
        }
        $shape = count($counts) === count($pattern) ? ['$bareSpans' => true] : ['$spanPattern' => $pattern];

        return ['$rowIndex' => $index] + $shape + ['$spanCounts' => $counts, '$spanHeaders' => $headers];
    }
}
