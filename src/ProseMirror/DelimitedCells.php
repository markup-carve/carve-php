<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Layout\SourceFormat;

/**
 * C2-W-066 on the editor's saved arrays, before conversion to typed nodes.
 *
 * @phpstan-import-type EditorNode from \MarkupCarve\Carve\ProseMirror\Kit
 * @phpstan-import-type EditorNodes from \MarkupCarve\Carve\ProseMirror\Kit
 *
 * @internal
 */
final class DelimitedCells
{
    public function __construct(private InlineEdits $edits)
    {
    }

    /**
     * @param array<string, mixed> $table
     * @param array<int, EditorNode> $groups
     * @param \MarkupCarve\Carve\Layout\SourceFormat|null $format
     *
     * @return array{children: EditorNodes, '$format'?: string} The children of the table, with `$format` where they can be written as data.
     */
    public function tidy(array $table, array $groups, ?SourceFormat $format): array
    {
        if ($format === null) {
            return ['children' => $groups];
        }
        if ($this->allowed($table, $groups)) {
            return ['children' => $groups, '$format' => $format->value];
        }

        foreach ($groups as $g => $group) {
            $rows = Kit::nodes($group['children'] ?? null);
            foreach ($rows as $r => $row) {
                if (($row['type'] ?? null) === NodeType::TableRow->value) {
                    $row['children'] = array_map($this->trimCell(...), Kit::nodes($row['children'] ?? null));
                    $rows[$r] = $row;
                }
            }
            if ($rows !== []) {
                $groups[$g]['children'] = $rows;
            }
        }

        return ['children' => $groups];
    }

    /**
     * @param array<string, mixed> $table
     * @param array<int, EditorNode> $groups
     */
    public function allowed(array $table, array $groups): bool
    {
        return !$this->countsConflict(Kit::declaredAttrs($table), $groups) && $this->isDelimited($groups);
    }

    /**
     * A count key the parse left in the attributes cannot stand beside a count the data form has to write.
     *
     * @param array<string, string> $attrs
     * @param array<int, EditorNode> $groups
     */
    private function countsConflict(array $attrs, array $groups): bool
    {
        $body = isset($attrs['body-rows']) || isset($attrs['body-header-rows']) || isset($attrs['body-header-cols']);
        if (!isset($attrs['header-rows']) && !$body) {
            return false;
        }
        $heads = 0;
        $leads = false;
        foreach ($groups as $group) {
            $rows = array_values(array_filter(
                Kit::nodes($group['children'] ?? null),
                static fn (array $row): bool => ($row['type'] ?? null) === NodeType::TableRow->value,
            ));
            if ($group['type'] === NodeType::TableHead->value) {
                $heads += count($rows);
            } elseif ($group['type'] === NodeType::TableBody->value && $rows !== []) {
                $headers = array_column(Kit::nodes($rows[0]['children'] ?? null), 'header');
                $leads = $leads || !in_array(false, $headers, true);
            }
        }

        return (isset($attrs['header-rows']) && $heads !== 1) || ($body && $leads);
    }

    /**
     * @param array<int, EditorNode> $groups
     */
    private function isDelimited(array $groups): bool
    {
        foreach ($groups as $group) {
            if (isset($group['attrs']) || $group['type'] === NodeType::Comment->value) {
                return false;
            }
            $leading = $group['type'] !== NodeType::TableFoot->value;
            foreach (Kit::nodes($group['children'] ?? null) as $row) {
                if (($row['type'] ?? null) !== NodeType::TableRow->value) {
                    return false;
                }
                $cells = Kit::nodes($row['children'] ?? null);
                $leading = $leading && !array_filter($cells, static fn (array $cell): bool => ($cell['header'] ?? null) !== true);
                if (isset($row['attrs']) || (!$leading && $group['type'] === NodeType::TableHead->value)) {
                    return false;
                }
                foreach ($cells as $cell) {
                    if (($cell['header'] ?? null) !== $leading || !$this->plain($cell)) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $cell
     */
    private function plain(array $cell): bool
    {
        if (isset($cell['attrs']) || isset($cell['align']) || isset($cell['valign']) || isset($cell['span'])) {
            return false;
        }
        if (($cell['colspan'] ?? 1) !== 1 || ($cell['rowspan'] ?? 1) !== 1) {
            return false;
        }
        $lines = Kit::nodes($cell['children'] ?? null);
        $inlines = Kit::nodes($lines[0]['children'] ?? null);

        return count($lines) < 2 && ($lines[0]['type'] ?? NodeType::CellParagraph->value) === NodeType::CellParagraph->value
            && count($inlines) < 2 && ($inlines[0]['type'] ?? NodeType::Text->value) === NodeType::Text->value
            && !isset($inlines[0]['attrs']);
    }

    /**
     * An edit made the table one that only pipes can spell, so loaded spaces go too.
     *
     * @param array<string, mixed> $cell
     *
     * @return array<string, mixed>
     */
    private function trimCell(array $cell): array
    {
        $lines = Kit::nodes($cell['children'] ?? null);
        $line = $lines[0] ?? [];
        if (count($lines) === 1 && ($line['type'] ?? null) === NodeType::CellParagraph->value) {
            $line['children'] = $this->edits->tidy(Kit::nodes($line['children'] ?? null), 'cell_paragraph');
            $cell['children'] = [$line];
        }

        return $cell;
    }
}
