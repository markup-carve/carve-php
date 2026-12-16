<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\InlineContent;
use MarkupCarve\Carve\CarveOptionError;

/**
 * A cohesive part of the ProseMirror to Carve converter.
 *
 * @internal
 */
trait ProseMirrorToCarveTablesAndMarks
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
        foreach (self::content($pm) as $at => $row) {
            $kept = array_filter(
                self::content($row),
                fn (array $cell): bool => (Kit::carveOf($cell)['$pad'] ?? null) !== true || $this->filled($cell),
            );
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
            $shift = max($this->find($sections, fn (array $s, int $i): bool => !array_key_exists('$node', $s)), 0);
            array_splice($sections, $shift, 0, [['type' => 'table_head']]);
        }
        // A body row added after a head that has no body behind it needs one; loaded rows keep their sections.
        $head = $this->find($sections, fn (array $s, int $i): bool => ($s['type'] ?? null) === 'table_head');
        $added = -1;
        if ($head >= 0 && $this->bodyAfter($sections, $head) < 0) {
            array_splice($sections, $head + 1, 0, [['type' => 'table_body']]);
            $added = $head + 1;
        }
        $placed = $this->place($pmRows, $sections, $lead, $lead > 0 ? $shift : -1, $added, $head);
        $rowsOf = array_fill(0, count($sections), []);
        $same = TableSpans::sameRows($placed, $carve);
        $dataTable = $this->dataTable;
        $format = TableFormats::of($carve['$data'] ?? null);
        $this->dataTable = $format !== null;
        $width = $this->spanRows($placed, ($carve['$bareSpans'] ?? null) === true, $rowsOf, $same);
        $node = $this->with(['type' => 'table'], Kit::treeFields($carve));
        $node = array_replace($node, DelimitedCells::tidy($node, $this->sections($sections, $rowsOf), $format));
        $this->dataTable = $dataTable;
        $columns = is_array($node['columns'] ?? null) ? array_slice(array_values($node['columns']), 0, $width) : [];
        $node['columns'] = array_pad($columns, $width, ['type' => 'table_column']);

        return $node;
    }

    /**
     * C2-B-178: in a table without a head, the number of leading rows of header cells, which are the head. A row loaded
     * so from a body stays there.
     *
     * @param array<array<string, mixed>> $sections
     * @param array<array{
     *     carve: array<string, mixed>,
     *     cells: array<array<string, mixed>>,
     *     pointer: string,
     *     cellPointers: array<string>,
     * }> $rows
     */
    private function leadingHead(array $sections, array $rows): int
    {
        if ($this->find($sections, fn (array $s, int $i): bool => ($s['type'] ?? null) === 'table_head') >= 0) {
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
     * The rows with the section each goes to: a loaded row its own, a new row that of the row before it.
     *
     * @param array<array{
     *     carve: array<string, mixed>,
     *     cells: array<array<string, mixed>>,
     *     pointer: string,
     *     cellPointers: array<string>,
     * }> $rows
     * @param array<array<string, mixed>> $sections
     * @param int $lead The rows that go to the head at `$head`.
     * @param int $shift Where that head was inserted, or -1.
     * @param int $added Where a body was inserted, or -1.
     * @param int $head
     *
     * @return array<array{
     *     carve: array<string, mixed>,
     *     cells: array<array<string, mixed>>,
     *     pointer: string,
     *     cellPointers: array<string>,
     *     section: int,
     * }>
     */
    private function place(array $rows, array $sections, int $lead, int $shift, int $added, int $head): array
    {
        $current = $this->find($sections, fn (array $s, int $i): bool => ($s['type'] ?? null) === 'table_body');
        if ($current < 0) {
            $current = $this->find($sections, fn (array $s, int $i): bool => !array_key_exists('$node', $s));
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
            } elseif (($sections[$current]['type'] ?? null) === 'table_head' && !$this->headerRow($row['cells'])) {
                $current = $this->bodyAfter($sections, $current);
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
     * @param array<array<string, mixed>> $cells
     */
    private function headerRow(array $cells): bool
    {
        return $cells !== [] && array_filter($cells, static fn (array $c): bool => ($c['type'] ?? null) !== 'tableHeader') === [];
    }

    /**
     * Saves the rows into `$rowsOf`; returns the width of the widest row. A span becomes the cell's counts and the
     * mark cells it covers (C2-B-172 to C2-B-174): a row span stops at the end of its group, and a cell that spans both
     * ways keeps its columns, since a `^` below a cell of more than one column joins nothing.
     *
     * @param array<array{
     *     carve: array<string, mixed>,
     *     cells: array<array<string, mixed>>,
     *     pointer: string,
     *     cellPointers: array<string>,
     *     section: int,
     * }> $placed
     * @param bool $imported
     * @param array<int, array<array<string, mixed>>> $rowsOf
     * @param bool $same
     */
    private function spanRows(array $placed, bool $imported, array &$rowsOf, bool $same): int
    {
        $spans = new TableSpans();
        $width = 0;
        $end = 0;
        foreach ($placed as $index => $row) {
            $same = $same && TableSpans::sameCells($row['cells'], $row['carve']);
            $spans->start($index, $imported || $same, $this->headerRow($row['cells']), $index === $end);
            if ($index === $end) {
                $end = TableSpans::groupEnd($placed, $index);
            }
            $cells = [];
            foreach ($row['cells'] as $at => $pmCell) {
                $cell = $this->cell($pmCell, $row['cellPointers'][$at]);
                $spans->append($cells, $cell, Kit::map($pmCell['attrs'] ?? null), $end - $index);
            }
            $width = max($width, $spans->covered($cells));
            foreach (Kit::nodes($row['carve']['$before'] ?? null) as $comment) {
                $rowsOf[$row['section']][] = $comment;
            }
            $cells = TableSpans::restore($cells, $same ? ($row['carve']['$spanPattern'] ?? null) : null);
            $tableRow = $this->with(['type' => 'table_row'], Kit::treeFields($row['carve']));
            $rowsOf[$row['section']][] = $tableRow + ['children' => $cells, '$pointer' => $row['pointer']];
        }

        return $width;
    }

    /**
     * @param array<array<string, mixed>> $sections
     * @param array<int, array<array<string, mixed>>> $rowsOf
     *
     * @return array<array<string, mixed>>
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
            $hasRow = array_filter($rows, static fn (array $r): bool => ($r['type'] ?? null) === 'table_row') !== [];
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
     * The index of the first body section after `$index`, or -1.
     *
     * @param array<array<string, mixed>> $sections
     * @param int $index
     */
    private function bodyAfter(array $sections, int $index): int
    {
        return $this->find($sections, fn (array $s, int $i): bool => $i > $index && ($s['type'] ?? null) === 'table_body');
    }

    /**
     * The index of the first entry `$test` accepts, or -1.
     *
     * @param array<array<string, mixed>> $list
     * @param callable(array<string, mixed>, int): bool $test
     */
    private function find(array $list, callable $test): int
    {
        foreach ($list as $index => $entry) {
            if ($test($entry, $index)) {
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
        $content = $this->cellContent(self::content($pm));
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
                ? [$this->tag(['type' => 'paragraph', 'children' => $this->inlines(self::content($child), $pointer, $at)], $pointer)]
                : $this->blockRun($child, $path, $this->cellLine !== null);
            $this->cellLine = $line;
            $this->cell = $outer;
            foreach ($run as $node) {
                $children[] = $this->cellBlock($node, $child, $single);
            }
        }
        // A cell the editor created empty still needs content; an empty cell reads as one empty cell paragraph.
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
            $node['children'] = EditorLines::spaced(Kit::nodes($node['children'] ?? null));
        }

        return $node;
    }

    /**
     * The cell's children by content index. A run of inline nodes the 0.1 editor kept directly in a cell is one
     * paragraph marked `$run`, at the index of its first node.
     *
     * @param array<array<string, mixed>> $content
     *
     * @return array<int, array<string, mixed>>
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

    /**
     * A loaded node and its editor-owned attributes identify a mark instance.
     *
     * @param array<string, mixed> $mark
     */
    private function markKey(array $mark): string
    {
        $id = Kit::carveOf($mark)['$id'] ?? null;
        $type = Kit::str($mark['type'] ?? null);
        $attrs = Kit::map($mark['attrs'] ?? null);
        if ($id !== null) {
            unset($attrs['carve']);
            $host = $this->mapping['marks'][$type] ?? null;
            if ($host !== null) {
                if ($host->attributes !== null) {
                    $attrs = $this->declaredMarkAttrs($host, $attrs);
                } else {
                    foreach ($host->ignoredAttributes as $ignored) {
                        unset($attrs[$ignored]);
                    }
                    $callbackCarve = Kit::treeFields(Kit::carveOf($mark));
                    if ($callbackCarve !== []) {
                        $attrs['carve'] = $callbackCarve;
                    }
                }
            } else {
                $this->marks ??= Kit::inverse(Kit::MARKS);
                $owned = $this->marks[$type][1] ?? [];
                $attrs = array_intersect_key($attrs, array_flip($owned));
            }
            if ($host === null) {
                foreach ($attrs as $name => $value) {
                    if ($value === null) {
                        unset($attrs[$name]);
                    }
                }
            }
            ksort($attrs);

            return '#' . serialize([$id, $type, $attrs]);
        }

        return $type . ':' . Kit::encode($attrs);
    }

    /**
     * Rebuilds the nested inline containers from the marks of each leaf: a longer run opens outside a shorter one.
     *
     * @param array<array<string, mixed>> $content
     * @param string $base
     * @param int $offset The index of `$content[0]` in the content of the node at `$base`.
     * @param bool $block
     *
     * @return array<array<string, mixed>>
     */
    private function inlines(array $content, string $base, int $offset = 0, bool $block = false): array
    {
        $leaves = $this->leaves($content, $base, $offset, $block);
        $runs = array_fill(0, count($leaves), []);
        for ($index = count($leaves) - 1; $index >= 0; $index--) {
            foreach ($leaves[$index]['keys'] as $key) {
                $runs[$index][$key] = 1 + ($runs[$index + 1][$key] ?? 0);
            }
        }
        // The nodes in order of creation; a container's children are the ids under it in $kids, -1 is the root.
        $nodes = [];
        $kids = [-1 => []];
        $stack = [];
        foreach ($leaves as $index => $leaf) {
            $keep = 0;
            $open = count($stack);
            while ($keep < $open && in_array($stack[$keep]['key'], $leaf['keys'], true)) {
                $keep++;
            }
            $stack = array_slice($stack, 0, $keep);
            foreach ($this->fresh($leaf, array_column($stack, 'key'), $runs[$index], count($stack)) as $entry) {
                $id = count($nodes);
                $nodes[] = $this->tag($this->markNode($entry['mark']), $leaf['markPointers'][$entry['order']]);
                $kids[$stack === [] ? -1 : $stack[count($stack) - 1]['id']][] = $id;
                $kids[$id] = [];
                $stack[] = ['key' => $entry['key'], 'id' => $id];
            }
            $id = count($nodes);
            $host = $this->mapping['nodes'][Kit::str($leaf['pm']['type'] ?? null)] ?? null;
            $node = $host !== null ? $this->saveMapped($leaf['pm'], $host, 'inline', $leaf['pointer']) : $this->leaf($leaf['pm']);
            if (!array_key_exists('$pointer', $node)) {
                $node['$pointer'] = $leaf['pointer'];
            }
            if (isset($leaf['pm']['$feed'])) {
                $node['$feed'] = true;
            }
            $nodes[] = $node;
            $kids[$stack === [] ? -1 : $stack[count($stack) - 1]['id']][] = $id;
        }

        return $this->assemble($nodes, $kids, -1);
    }

    /**
     * Each inline node with its pointer and the marks that wrap it.
     *
     * @param array<array<string, mixed>> $content
     * @param string $base
     * @param int $offset
     * @param bool $block
     *
     * @return array<array{
     *     pm: array<string, mixed>,
     *     pointer: string,
     *     marks: array<array<string, mixed>>,
     *     markPointers: array<string>,
     *     keys: array<string>,
     * }>
     */
    private function leaves(array $content, string $base, int $offset, bool $block): array
    {
        $leaves = [];
        foreach (EditorLines::entries($content, $this->cell, $block) as [$at, $pm]) {
            $pointer = $base . '/content/' . ($at + $offset);
            $type = $pm['type'] ?? null;
            if (is_string($type) && isset(self::NAMED[$type]) && $this->isNameless($pm)) {
                continue;
            }
            $marks = [];
            $markPointers = [];
            $keys = [];
            foreach (Kit::nodes($pm['marks'] ?? null) as $index => $mark) {
                if (!in_array($mark['type'] ?? null, ['code', 'carveTextData'], true)) {
                    $marks[] = $mark;
                    $markPointers[] = $pointer . '/marks/' . $index;
                    $keys[] = $this->markKey($mark);
                }
            }
            $leaves[] = ['pm' => $pm, 'pointer' => $pointer, 'marks' => $marks, 'markPointers' => $markPointers, 'keys' => $keys];
        }

        return $leaves;
    }

    /**
     * The marks of `$leaf` not open yet, in the order they open: the longest run first, then the loaded depth.
     *
     * @param array{
     *     pm: array<string, mixed>,
     *     pointer: string,
     *     marks: array<array<string, mixed>>,
     *     markPointers: array<string>,
     *     keys: array<string>,
     * } $leaf
     * @param array<string> $opened
     * @param array<string, int> $run
     * @param int $openCount
     *
     * @return array<array{mark: array<string, mixed>, order: int, key: string}>
     */
    private function fresh(array $leaf, array $opened, array $run, int $openCount): array
    {
        $fresh = [];
        foreach ($leaf['marks'] as $order => $mark) {
            $key = $leaf['keys'][$order];
            if (!in_array($key, $opened, true)) {
                $fresh[] = ['mark' => $mark, 'order' => $order, 'key' => $key];
            }
        }
        if (count($fresh) < 2) {
            return $fresh;
        }
        $used = [];
        foreach ($fresh as $entry) {
            $depth = Kit::carveOf($entry['mark'])['$depth'] ?? null;
            if (is_int($depth)) {
                $used[$depth] = true;
            }
        }
        $next = $openCount;
        foreach ($fresh as &$entry) {
            $depth = Kit::carveOf($entry['mark'])['$depth'] ?? null;
            if (is_int($depth)) {
                $entry['depth'] = $depth;
            } elseif (isset($this->mapping['marks'][Kit::str($entry['mark']['type'] ?? null)])) {
                while (isset($used[$next])) {
                    $next++;
                }
                $entry['depth'] = $next;
                $used[$next++] = true;
            } else {
                $entry['depth'] = INF;
            }
        }
        unset($entry);
        usort($fresh, static fn (array $a, array $b): int => [$run[$b['key']], $a['depth'], $a['order']]
            <=> [$run[$a['key']], $b['depth'], $b['order']]);

        return $fresh;
    }

    /**
     * @param array<int, array<string, mixed>> $nodes
     * @param array<int, array<int>> $kids
     * @param int $parent
     *
     * @return array<array<string, mixed>>
     */
    private function assemble(array $nodes, array $kids, int $parent): array
    {
        $out = [];
        foreach ($kids[$parent] as $id) {
            $node = $nodes[$id];
            if (isset($kids[$id])) {
                $node['children'] = $this->assemble($nodes, $kids, $id);
            }
            $out[] = $node;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $mark
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array<string, mixed>
     */
    private function markNode(array $mark): array
    {
        $this->marks ??= Kit::inverse(Kit::MARKS);
        $type = Kit::str($mark['type'] ?? null);
        $host = $this->mapping['marks'][$type] ?? null;
        if ($host !== null) {
            return $this->saveMappedMark($mark, $host);
        }
        $spec = $this->marks[$type] ?? null;
        if ($spec === null) {
            throw new CarveOptionError('doc', sprintf('ProseMirrorToCarve: no Carve node for the ProseMirror mark "%s"', $type));
        }
        [$tree, $owned] = $spec;
        $node = $this->with(['type' => $tree], Kit::treeFields(Kit::carveOf($mark)));
        $attrs = Kit::map($mark['attrs'] ?? null);
        foreach ($owned as $key) {
            if (isset($attrs[$key])) {
                $node[$key] = $attrs[$key];
            }
        }
        if ((Kit::carveOf($mark)['$defined'] ?? false) === true) {
            $node['$defined'] = true;
        }
        $node['children'] = [];

        return $node;
    }

    /**
     * @param array<string, mixed> $mark
     * @param \MarkupCarve\Carve\ProseMirror\MappingEntry $entry
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array<string, mixed>
     */
    private function saveMappedMark(array $mark, MappingEntry $entry): array
    {
        if ($entry->as !== null) {
            return ['type' => 'span', 'attrs' => Kit::mappedAttrs($entry, Kit::map($mark['attrs'] ?? null)), 'children' => []];
        }
        $toTree = $entry->toTree;
        if ($toTree === null) {
            throw new CarveOptionError('mapping', sprintf(
                'ProseMirrorToCarve: the mapping of the ProseMirror mark "%s" has no toTree',
                Kit::str($mark['type'] ?? null),
            ));
        }

        $node = $toTree($mark);
        if (!$node instanceof InlineContent || !is_array(get_object_vars($node)['children'] ?? null)) {
            throw new CarveOptionError(
                'mapping',
                sprintf(
                    'toTree for mark "%s" must return a typed inline container node, not an array or leaf',
                    Kit::str($mark['type'] ?? null),
                ),
            );
        }

        return array_merge($this->json->node($node), ['children' => [], '$wrapper' => true]);
    }

    /**
     * @param array<string, mixed> $pm
     *
     * @throws \MarkupCarve\Carve\CarveOptionError
     *
     * @return array<string, mixed>
     */
    private function leaf(array $pm): array
    {
        $carve = Kit::carveOf($pm);
        $attrs = Kit::map($pm['attrs'] ?? null);
        $type = Kit::str($pm['type'] ?? null);

        return match ($type) {
            'text' => $this->text($pm),
            'hardBreak' => $this->with(['type' => 'hard_break'], Kit::treeFields($carve)),
            'carveSoftBreak' => $this->with(['type' => 'soft_break'], Kit::treeFields($carve)),
            'image' => $this->image($pm),
            'carveMath' => $this->with(['type' => 'math'], Kit::treeFields($carve))
                + ['display' => ($attrs['display'] ?? null) === true, 'value' => Kit::str($attrs['value'] ?? null)],
            'carveFootnoteRef' => $this->with(['type' => 'footnote_ref'], Kit::treeFields($carve))
                + ['key' => Kit::str($attrs['key'] ?? null), 'namespace' => 'footnote'],
            'carveInline' => $this->atom($pm, $carve),
            default => $this->legacyLeaf($pm, $type, $attrs) ?? throw new CarveOptionError(
                'doc',
                sprintf('ProseMirrorToCarve: no Carve node for the ProseMirror inline "%s"', $type),
            ),
        };
    }

    /**
     * @param array<string, mixed> $pm
     * @param array<string, mixed> $carve
     *
     * @return array<string, mixed>
     */
    private function atom(array $pm, array $carve): array
    {
        if (
            ($carve['type'] ?? null) === 'smart_punctuation' && is_string($carve['source'] ?? null)
            && in_array('code', array_column(Kit::nodes($pm['marks'] ?? null), 'type'), true)
        ) {
            return ['type' => 'code', 'value' => $carve['source']];
        }

        return Kit::map(Kit::clean($carve));
    }

    /**
     * The inline nodes the 0.1 bridge read that the 0.2 kit does not write; null for any other name.
     *
     * @param array<string, mixed> $pm
     * @param string $type
     * @param array<string, mixed> $attrs
     *
     * @return array<string, mixed>|null
     */
    private function legacyLeaf(array $pm, string $type, array $attrs): ?array
    {
        if (isset(self::NAMED[$type])) {
            return $this->named->named($attrs, ...self::NAMED[$type]);
        }

        return match ($type) {
            'carveLiteral' => ['type' => 'literal_inline', 'value' => $this->legacyText($pm, $attrs)],
            'carveCommentInline' => [
                'type' => 'comment',
                'form' => ($attrs['delimited'] ?? null) === true ? 'braced' : 'line',
                'value' => $this->legacyText($pm, $attrs),
            ],
            default => null,
        };
    }

    /**
     * A named atom with neither an id nor a label has nothing to write (0.1 left it out too).
     *
     * @param array<string, mixed> $pm
     */
    private function isNameless(array $pm): bool
    {
        $type = Kit::str($pm['type'] ?? null);
        if (isset($this->mapping['nodes'][$type])) {
            return false;
        }
        $attrs = Kit::map($pm['attrs'] ?? null);
        $sigil = self::NAMED[$type][0];

        return $this->named->nameOf($attrs['id'] ?? null, $sigil) === '' && $this->named->nameOf($attrs['label'] ?? null, $sigil) === '';
    }

    /**
     * The text of a 0.1 literal or inline comment: its child text, or the legacy `content` attribute.
     *
     * @param array<string, mixed> $pm
     * @param array<string, mixed> $attrs
     */
    private function legacyText(array $pm, array $attrs): string
    {
        return self::content($pm) !== [] ? $this->textOf($pm) : Kit::str($attrs['content'] ?? null);
    }

    /**
     * @param array<string, mixed> $pm
     *
     * @return array<string, mixed>
     */
    private function text(array $pm): array
    {
        $metadata = [];
        foreach (Kit::nodes($pm['marks'] ?? null) as $mark) {
            if (($mark['type'] ?? null) === 'carveTextData') {
                $metadata = Kit::treeFields(Kit::carveOf($mark));
            }
            if (($mark['type'] ?? null) === 'code') {
                return $this->with(['type' => 'code'], Kit::treeFields(Kit::carveOf($mark))) + ['value' => Kit::str($pm['text'] ?? null)];
            }
        }

        return ['type' => 'text', 'value' => Kit::str($pm['text'] ?? null)] + $metadata;
    }

    /**
     * @param array<string, mixed> $pm
     *
     * @return array<string, mixed>
     */
    private function image(array $pm): array
    {
        $attrs = Kit::map($pm['attrs'] ?? null);
        $node = $this->with(['type' => 'image'], Kit::treeFields(Kit::carveOf($pm)));
        if ((Kit::carveOf($pm)['$defined'] ?? false) === true) {
            $node['$defined'] = true;
        }
        foreach (['src' => 'src', 'alt' => 'alt', 'title' => 'tooltip'] as $attr => $key) {
            if (is_string($attrs[$attr] ?? null)) {
                $node[$key] = $attrs[$attr];
            }
        }
        // An editor image with no alt text is what `![](src)` parses to; the schema wants `alt` unless decorative.
        if (!isset($node['alt']) && ($node['decorative'] ?? null) !== true) {
            $node['alt'] = '';
        }

        return $node;
    }
}
