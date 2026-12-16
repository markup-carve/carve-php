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

/**
 * Tables of readonly nodes as ProseMirror tables: rectangular, with the sections, comments and span marks they cannot
 * hold kept in `carve`.
 *
 * @internal
 */
final class ProseMirrorTables
{
    /**
     * @var array<int, string>
     */
    private array $dataTables = [];

    /**
     * @param \MarkupCarve\Carve\ProseMirror\TreeJson $json
     * @param \Closure(\MarkupCarve\Carve\Ast\Node\TableCell): array<array<string, mixed>> $cellContent
     * @param \MarkupCarve\Carve\Ast\Node\Document $tree
     * @param \MarkupCarve\Carve\Layout\Layout|null $layout
     */
    public function __construct(private TreeJson $json, private Closure $cellContent, Document $tree, ?Layout $layout)
    {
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
        return $this->dataTables === [] ? [] : TableFormats::inside($node, $this->dataTables);
    }

    /**
     * The ProseMirror table, or null for a table it cannot hold, which loads as an atom.
     *
     * @return array<string, mixed>|null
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
        $widths = Kit::gridWidths(array_map(
            static fn (array $row): array => array_map(static function (array $cell): array {
                $attrs = Kit::map($cell['attrs'] ?? null);

                return [Kit::spanCount($attrs['colspan'] ?? null), Kit::spanCount($attrs['rowspan'] ?? null)];
            }, Kit::nodes($row['content'])),
            $rows,
        ));
        $width = $widths === [] ? 0 : max($widths);
        $pad = ['type' => 'tableCell', 'attrs' => ['carve' => ['$pad' => true]], 'content' => [['type' => 'paragraph']]];
        foreach ($rows as $i => $row) {
            $content = Kit::nodes($row['content']);
            for ($column = $widths[$i]; $column < $width; $column++) {
                $content[] = $pad;
            }
            $rows[$i]['content'] = $content;
        }
        $carve = $this->json->fields($node, ['caption']);
        $carve['$sections'] = $sections;
        if ($this->isDataTable($node) && self::allowsData($this->json->clean($node))) {
            $carve['$data'] = $this->dataTables[spl_object_id($node)] ?? SourceFormat::Csv->value;
        }
        if ($marks) {
            $carve['$rowCount'] = count($rows);
            $carve['$rowSections'] = array_map(static fn (array $row): mixed => Kit::carveOf($row)['$section'], $rows);
        }
        if ($bare) {
            $carve['$bareSpans'] = true;
        }

        return ['type' => 'table', 'attrs' => ['carve' => $carve], 'content' => $rows];
    }

    /**
     * @param array<string, mixed> $table
     */
    private static function allowsData(array $table): bool
    {
        return DelimitedCells::allowed($table, Kit::nodes($table['children'] ?? null));
    }

    private function isDataTable(Table $node): bool
    {
        if (isset($this->dataTables[spl_object_id($node)])) {
            return true;
        }
        foreach ($this->rowsOf($node) as $row) {
            foreach ($row->children as $cell) {
                if ($cell instanceof TableCell && self::needsDataTable($cell)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function needsDataTable(TableCell $cell): bool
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
     * @param array<array<string, mixed>> $rows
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
                $carve += self::spanFields($row, count($rows));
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
     * @return array<string, mixed>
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
     * @return array<string, mixed>
     */
    private static function spanFields(TableRow $row, int $index): array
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
