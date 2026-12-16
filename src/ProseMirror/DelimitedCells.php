<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\ProseMirror;

use MarkupCarve\Carve\Layout\SourceFormat;

/**
 * C2-W-066 on the editor's saved arrays, before conversion to typed nodes.
 *
 * @internal
 */
final class DelimitedCells
{
    /**
     * @param array<string, mixed> $table
     * @param array<array<string, mixed>> $groups
     * @param \MarkupCarve\Carve\Layout\SourceFormat|null $format
     *
     * @return array<string, mixed> The children of the table, with `$format` where they can be written as data.
     */
    public static function tidy(array $table, array $groups, ?SourceFormat $format): array
    {
        if ($format === null) {
            return ['children' => $groups];
        }
        if (self::allowed($table, $groups)) {
            return ['children' => $groups, '$format' => $format->value];
        }

        foreach ($groups as $g => $group) {
            $rows = Kit::nodes($group['children'] ?? null);
            foreach ($rows as $r => $row) {
                if (($row['type'] ?? null) === 'table_row') {
                    $row['children'] = array_map(self::trimCell(...), Kit::nodes($row['children'] ?? null));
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
     * @param array<array<string, mixed>> $groups
     */
    public static function allowed(array $table, array $groups): bool
    {
        return !self::countsConflict(Kit::declaredAttrs($table), $groups) && self::isDelimited($groups);
    }

    /**
     * A count key the parse left in the attributes cannot stand beside a count the data form has to write.
     *
     * @param array<string, mixed> $attrs
     * @param array<array<string, mixed>> $groups
     */
    private static function countsConflict(array $attrs, array $groups): bool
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
                static fn (array $row): bool => ($row['type'] ?? null) === 'table_row',
            ));
            if ($group['type'] === 'table_head') {
                $heads += count($rows);
            } elseif ($group['type'] === 'table_body' && $rows !== []) {
                $headers = array_column(Kit::nodes($rows[0]['children'] ?? null), 'header');
                $leads = $leads || !in_array(false, $headers, true);
            }
        }

        return (isset($attrs['header-rows']) && $heads !== 1) || ($body && $leads);
    }

    /**
     * @param array<array<string, mixed>> $groups
     */
    private static function isDelimited(array $groups): bool
    {
        foreach ($groups as $group) {
            if (isset($group['attrs']) || $group['type'] === 'comment') {
                return false;
            }
            $leading = $group['type'] !== 'table_foot';
            foreach (Kit::nodes($group['children'] ?? null) as $row) {
                if (($row['type'] ?? null) !== 'table_row') {
                    return false;
                }
                $cells = Kit::nodes($row['children'] ?? null);
                $leading = $leading && !array_filter($cells, static fn (array $cell): bool => ($cell['header'] ?? null) !== true);
                if (isset($row['attrs']) || (!$leading && $group['type'] === 'table_head')) {
                    return false;
                }
                foreach ($cells as $cell) {
                    if (($cell['header'] ?? null) !== $leading || !self::plain($cell)) {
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
    private static function plain(array $cell): bool
    {
        if (isset($cell['attrs']) || isset($cell['align']) || isset($cell['valign']) || isset($cell['span'])) {
            return false;
        }
        if (($cell['colspan'] ?? 1) !== 1 || ($cell['rowspan'] ?? 1) !== 1) {
            return false;
        }
        $lines = Kit::nodes($cell['children'] ?? null);
        $inlines = Kit::nodes($lines[0]['children'] ?? null);

        return count($lines) < 2 && ($lines[0]['type'] ?? 'cell_paragraph') === 'cell_paragraph'
            && count($inlines) < 2 && ($inlines[0]['type'] ?? 'text') === 'text' && !isset($inlines[0]['attrs']);
    }

    /**
     * An edit made the table one that only pipes can spell, so loaded spaces go too.
     *
     * @param array<string, mixed> $cell
     *
     * @return array<string, mixed>
     */
    private static function trimCell(array $cell): array
    {
        $lines = Kit::nodes($cell['children'] ?? null);
        $line = $lines[0] ?? [];
        if (count($lines) === 1 && ($line['type'] ?? null) === 'cell_paragraph') {
            $line['children'] = InlineEdits::tidy(Kit::nodes($line['children'] ?? null), 'cell_paragraph');
            $cell['children'] = [$line];
        }

        return $cell;
    }
}
