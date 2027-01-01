<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Json\CarveTreeError;
use MarkupCarve\Carve\Json\TableSpanCheck;

/**
 * @phpstan-import-type EditorAttributes from \MarkupCarve\Carve\ProseMirror\Kit
 * @phpstan-import-type EditorNode from \MarkupCarve\Carve\ProseMirror\Kit
 * @phpstan-import-type EditorNodes from \MarkupCarve\Carve\ProseMirror\Kit
 * @phpstan-type EditorRow array{carve: EditorAttributes, cells: EditorNodes, pointer: string, cellPointers: array<int, string>}
 * @phpstan-type PlacedRow array{
 *     carve: EditorAttributes, cells: EditorNodes, pointer: string, cellPointers: array<int, string>, section: int
 * }
 *
 * @internal
 */
trait ProseMirrorToCarveTables
{
    /**
     * @param array<string, mixed> $pm
     * @param string $pointer
     *
     * @return array<string, mixed>
     */
    private function table(array $pm, string $pointer): array
    {
        $carve = Kit::carveOf($pm);
        $sections = Kit::nodes($carve['$sections'] ?? null);
        if ($sections === []) {
            $sections = [['type' => 'table_body']];
        }
        $pmRows = [];
        foreach ($this->content($pm) as $at => $row) {
            $kept = $this->withoutPadding($this->content($row));
            $pmRows[] = [
                'carve' => Kit::carveOf($row),
                'cells' => array_values($kept),
                'pointer' => $pointer . '/content/' . $at,
                'cellPointers' => array_map(
                    static fn (int $index): string => $pointer . '/content/' . $at . '/content/' . $index,
                    array_keys($kept),
                ),
            ];
        }
        $lead = ($carve['$explicitHeader'] ?? false) ? 0 : $this->leadingHead($sections, $pmRows);
        $shift = 0;
        if ($lead > 0) {
            $shift = max($this->firstSection($sections), 0);
            array_splice($sections, $shift, 0, [['type' => 'table_head']]);
        }
        // New rows need a body after the header, even when the loaded table had none.
        $head = $this->sectionIndex($sections, NodeType::TableHead);
        $added = -1;
        if ($head >= 0 && $this->sectionIndex($sections, NodeType::TableBody, $head) < 0) {
            array_splice($sections, $head + 1, 0, [['type' => 'table_body']]);
            $added = $head + 1;
        }
        $placed = $this->place($pmRows, $sections, $lead, $lead > 0 ? $shift : -1, $added, $head);
        $rowsOf = array_fill(0, count($sections), []);
        $dataTable = $this->dataTable;
        $format = $this->formats->of($carve['$data'] ?? null);
        $this->dataTable = $format !== null;
        $spans = $this->spanRows($placed, ($carve['$bareSpans'] ?? null) === true, $rowsOf, $carve);
        $node = $this->with(['type' => 'table'], Kit::treeFields($carve));
        $node = array_replace($node, $this->delimited->tidy($node, $this->sections($sections, $rowsOf), $format));
        $this->dataTable = $dataTable;
        $node['columns'] = $spans->columns(Kit::nodes($node['columns'] ?? null));

        return $node;
    }

    /**
     * @param array<int, EditorNode> $cells
     *
     * @return array<int, EditorNode>
     */
    private function withoutPadding(array $cells): array
    {
        $kept = [];
        foreach ($cells as $index => $cell) {
            if ((Kit::carveOf($cell)['$pad'] ?? null) !== true) {
                $kept[$index] = $cell;
            } elseif ($this->filled($cell)) {
                $kept[$index] = $this->unpadded($cell);
            }
        }

        return $kept;
    }

    /**
     * The cell without the `colspan` that only filled up its row. Column commands change that count, so its size tells nothing.
     *
     * @phpstan-param EditorNode $cell
     *
     * @phpstan-return EditorNode
     *
     * @param array<string, scalar|EditorNode|null> $cell
     *
     * @return array<string, scalar|EditorNode|null>
     */
    private function unpadded(array $cell): array
    {
        if (isset(Kit::carveOf($cell)['$padColumns'])) {
            $attrs = Kit::map($cell['attrs'] ?? null);
            unset($attrs['colspan']);
            $cell['attrs'] = $attrs;
        }

        return $cell;
    }

    /**
     * Header cells loaded from a body stay there (C2-B-178).
     *
     * @param array<int, EditorNode> $sections
     * @param array<int, EditorRow> $rows
     */
    private function leadingHead(array $sections, array $rows): int
    {
        if ($this->sectionIndex($sections, NodeType::TableHead) >= 0) {
            return 0;
        }
        $lead = 0;
        foreach ($rows as $row) {
            if (($row['carve']['$th'] ?? null) === true || !$this->headerRow($row['cells'])) {
                break;
            }
            $lead++;
        }

        return $lead;
    }

    /**
     * New rows inherit the preceding section so edits preserve loaded row groups.
     *
     * @param array<int, EditorRow> $rows
     * @param array<int, EditorNode> $sections
     * @param int $lead The rows that go to the head at `$head`.
     * @param int $shift Where that head was inserted, or -1.
     * @param int $added Where a body was inserted, or -1.
     * @param int $head
     *
     * @return array<int, PlacedRow>
     */
    private function place(array $rows, array $sections, int $lead, int $shift, int $added, int $head): array
    {
        $current = $this->sectionIndex($sections, NodeType::TableBody);
        if ($current < 0) {
            $current = $this->firstSection($sections);
        }
        $placed = [];
        $pastHead = false;
        foreach ($rows as $index => $row) {
            $previous = $current;
            $from = $row['carve']['$section'] ?? null;
            if (is_int($from)) {
                $from = $shift >= 0 && $from >= $shift ? $from + 1 : $from;
                $from = $added >= 0 && $from >= $added ? $from + 1 : $from;
            }
            if ($index < $lead) {
                $current = $head;
            } elseif (is_int($from) && isset($sections[$from])) {
                $current = $from;
            } elseif (($sections[$current]['type'] ?? null) === NodeType::TableHead->value && !$this->headerRow($row['cells'])) {
                $current = $this->sectionIndex($sections, NodeType::TableBody, $current);
            }
            if ($pastHead && $current === $head && $head >= 0) {
                $current = $previous;
            }
            $pastHead = $pastHead || $current !== $head;
            $placed[] = $row + ['section' => $current];
        }

        return $placed;
    }

    /**
     * @param array<int, EditorNode> $cells
     */
    private function headerRow(array $cells): bool
    {
        return $cells !== [] && array_filter($cells, static fn (array $c): bool => ($c['type'] ?? null) !== 'tableHeader') === [];
    }

    /**
     * Spans stop at section boundaries (C2-B-172 to C2-B-174). Where a row ends in front of a span from above, the marks
     * would contradict the count, so the counts stand alone.
     *
     * @param array<int, PlacedRow> $placed
     * @param bool $imported
     * @param array<int, EditorNodes> $rowsOf
     * @param array<string, mixed> $carve
     */
    private function spanRows(array $placed, bool $imported, array &$rowsOf, array $carve): TableSpans
    {
        $cellsOf = [];
        foreach ($placed as $index => $row) {
            $cellsOf[$index] = [];
            foreach ($row['cells'] as $at => $pmCell) {
                $cellsOf[$index][$at] = $this->cell($pmCell, $row['cellPointers'][$at]);
            }
        }
        $spans = new TableSpans();
        $same = $spans->sameRows($placed, $carve);
        $marked = $this->markedRows($spans, $placed, $cellsOf, $imported, $same);
        if (!$this->agree($placed, $marked)) {
            $spans = new TableSpans(true);
            $marked = $this->markedRows($spans, $placed, $cellsOf, $imported, $same);
        }
        foreach ($placed as $index => $row) {
            foreach (Kit::nodes($row['carve']['$before'] ?? null) as $comment) {
                $rowsOf[$row['section']][] = $comment;
            }
            $tableRow = $this->with(['type' => 'table_row'], Kit::treeFields($row['carve']));
            $rowsOf[$row['section']][] = $tableRow + ['children' => $marked[$index], '$pointer' => $row['pointer']];
        }

        return $spans;
    }

    /**
     * @param \MarkupCarve\Carve\ProseMirror\TableSpans $spans
     * @param array<int, PlacedRow> $placed
     * @param array<int, EditorNodes> $cellsOf
     * @param bool $imported
     * @param bool $same Whether the editor left the rows as Carve gave them.
     *
     * @return array<int, EditorNodes> The cells of each row with the marks of its spans.
     */
    private function markedRows(TableSpans $spans, array $placed, array $cellsOf, bool $imported, bool $same): array
    {
        $same = $spans->limit($placed, $same);
        $end = 0;
        $out = [];
        foreach ($placed as $index => $row) {
            $same = $same && $spans->sameCells($row['cells'], $row['carve']);
            $pattern = $same ? ($row['carve']['$spanPattern'] ?? null) : null;
            $spans->start($index, $imported || $same, $this->headerRow($row['cells']), $index === $end);
            if ($index === $end) {
                $end = $spans->groupEnd($placed, $index);
            }
            $cells = [];
            foreach ($row['cells'] as $at => $pmCell) {
                $spans->append($cells, $cellsOf[$index][$at], Kit::map($pmCell['attrs'] ?? null), $end - $index);
            }
            $spans->covered($cells);
            $out[$index] = $spans->restore($cells, $pattern);
        }

        return $out;
    }

    /**
     * Whether the marks of the rows give the counts of their cells.
     *
     * @param array<int, PlacedRow> $placed
     * @param array<int, EditorNodes> $cellsOf
     */
    private function agree(array $placed, array $cellsOf): bool
    {
        $groups = [];
        foreach ($placed as $index => $row) {
            $groups[$row['section']][] = (object)['type' => 'table_row', 'children' => $cellsOf[$index]];
        }
        try {
            foreach ($groups as $rows) {
                (new TableSpanCheck())->check((object)['children' => $rows], '');
            }
        } catch (CarveTreeError) {
            return false;
        }

        return true;
    }

    /**
     * @param array<int, EditorNode> $sections
     * @param array<int, EditorNodes> $rowsOf
     *
     * @return array<int, EditorNode>
     */
    private function sections(array $sections, array $rowsOf): array
    {
        $children = [];
        foreach ($sections as $index => $section) {
            if (array_key_exists('$node', $section)) {
                $children[] = Kit::map($section['$node']);

                continue;
            }
            $rows = $rowsOf[$index];
            $hasRow = in_array(NodeType::TableRow->value, array_column($rows, 'type'), true);
            if (!$hasRow && ($section['$empty'] ?? null) !== true) {
                continue;
            }
            foreach (Kit::nodes($section['$after'] ?? null) as $comment) {
                $rows[] = $comment;
            }
            $sectionNode = Kit::treeFields($section);
            $sectionNode['type'] = $section['type'] ?? 'table_body';
            $sectionNode['children'] = $rows;
            $children[] = $sectionNode;
        }

        return $children;
    }

    /**
     * @param array<int, EditorNode> $sections
     */
    private function firstSection(array $sections): int
    {
        foreach ($sections as $index => $section) {
            if (!array_key_exists('$node', $section)) {
                return $index;
            }
        }

        return -1;
    }

    /**
     * @param array<int, EditorNode> $sections
     * @param \MarkupCarve\Carve\Ast\NodeType $type
     * @param int $after
     */
    private function sectionIndex(array $sections, NodeType $type, int $after = -1): int
    {
        foreach ($sections as $index => $section) {
            if ($index > $after && ($section['type'] ?? null) === $type->value) {
                return $index;
            }
        }

        return -1;
    }

    /**
     * @param array<string, mixed> $pm
     * @param string $pointer
     *
     * @return array<string, mixed>
     */
    private function cell(array $pm, string $pointer): array
    {
        $content = $this->cellContent($this->content($pm));
        $single = count(array_filter($content, fn (array $c): bool => !$this->isPlaceholder($c))) === 1;
        $children = [];
        foreach ($content as $at => $child) {
            if ($this->isPlaceholder($child)) {
                continue;
            }
            $outer = $this->cell;
            $line = $this->cellLine;
            $path = $pointer . '/content/' . $at;
            $this->cellLine = $single && ($child['type'] ?? null) === 'paragraph' ? $path : null;
            $this->cell = true;
            $run = isset($child['$run'])
                ? [$this->tag(['type' => 'paragraph', 'children' => $this->inlines($this->content($child), $pointer, $at)], $pointer)]
                : $this->blockRun($child, $path, $this->cellLine !== null);
            $this->cellLine = $line;
            $this->cell = $outer;
            foreach ($run as $node) {
                $children[] = $this->cellBlock($node, $child, $single);
            }
        }
        // An empty editor cell needs a paragraph unless it was empty when loaded.
        if ($children === [] && (Kit::carveOf($pm)['$empty'] ?? null) !== true) {
            $children[] = ['type' => 'cell_paragraph', 'children' => []];
        }
        $fields = array_diff_key(Kit::treeFields(Kit::carveOf($pm)), ['colspan' => true, 'rowspan' => true]);
        $node = $this->with(['type' => 'table_cell'], $fields);
        $node['header'] = ($pm['type'] ?? null) === 'tableHeader';
        $node['children'] = $children;
        $node['$pointer'] = $pointer;

        return $node;
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $child
     * @param bool $single
     *
     * @return array<string, mixed>
     */
    private function cellBlock(array $node, array $child, bool $single): array
    {
        if (isset($node['$host'])) {
            return $node;
        }
        $inline = in_array($child['type'] ?? null, ['paragraph', 'image'], true);
        if ($inline && !array_key_exists('$type', Kit::carveOf($child)) && $single) {
            $node['type'] = 'cell_paragraph';
            unset($node['role']);
        }
        if (($node['type'] ?? null) === 'cell_paragraph') {
            $node['children'] = $this->lines->spaced(Kit::nodes($node['children'] ?? null));
        }

        return $node;
    }

    /**
     * Legacy inline runs keep their first content index so pointers still refer to the original cell.
     *
     * @param array<int, EditorNode> $content
     *
     * @return array<int, EditorNode>
     */
    private function cellContent(array $content): array
    {
        $out = [];
        $first = null;
        $run = [];
        foreach ($content as $at => $child) {
            $type = $child['type'] ?? null;
            if (is_string($type) && isset(self::INLINE_LEAVES[$type])) {
                $first ??= $at;
                $run[] = $child;

                continue;
            }
            if ($first !== null) {
                $out[$first] = ['type' => 'paragraph', '$run' => true, 'content' => $run];
                [$first, $run] = [null, []];
            }
            $out[$at] = $child;
        }
        if ($first !== null) {
            $out[$first] = ['type' => 'paragraph', '$run' => true, 'content' => $run];
        }

        return $out;
    }
}
