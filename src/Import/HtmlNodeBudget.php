<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * Checks the caller's HTML node budget before table spans can expand into tree cells.
 */
final class HtmlNodeBudget
{
    public static function check(HtmlNode $root, ?int $maximum): void
    {
        if ($maximum === null) {
            return;
        }
        $pending = $root->children;
        $remainingRows = [];
        $templateRoots = [];
        $count = 0;
        while ($pending !== []) {
            $node = array_pop($pending);
            if (++$count > $maximum) {
                throw new ImportLimitError();
            }
            if ($node->kind !== HtmlNode::ELEMENT) {
                continue;
            }
            self::indexRows($node, $remainingRows);
            $count += self::extraCells($node, $remainingRows, $templateRoots);
            if ($count > $maximum) {
                throw new ImportLimitError();
            }
            foreach ($node->children as $child) {
                $pending[] = $child;
            }
            foreach ($node->content ?? [] as $child) {
                $templateRoots[spl_object_id($child)] = true;
                $pending[] = $child;
            }
        }
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param array<int, int> $remainingRows
     */
    private static function indexRows(HtmlNode $node, array &$remainingRows): void
    {
        if (!in_array($node->name, ['thead', 'tbody', 'tfoot'], true)) {
            return;
        }
        $rows = array_values(array_filter(
            $node->children,
            static fn (HtmlNode $child): bool => $child->isElement('tr'),
        ));
        $count = count($rows);
        foreach ($rows as $index => $row) {
            $remainingRows[spl_object_id($row)] = $count - $index;
        }
    }

    /**
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param array<int, int> $remainingRows
     * @param array<int, true> $templateRoots
     */
    private static function extraCells(HtmlNode $node, array $remainingRows, array $templateRoots): int
    {
        if (!self::importedCell($node, $templateRoots)) {
            return 0;
        }
        $columns = min(TableReader::htmlInteger($node->attr('colspan')) ?? 1, 1_000);
        $rows = $node->parent === null ? 1 : ($remainingRows[spl_object_id($node->parent)] ?? 1);
        $down = min(TableReader::htmlInteger($node->attr('rowspan')) ?? 1, 65_534, $rows);

        return max(1, $columns) * max(1, $down) - 1;
    }

    /**
     * A cell is charged only when the table reader will reach it through a table and row.
     *
     * @param \MarkupCarve\Carve\Import\HtmlNode $node
     * @param array<int, true> $templateRoots
     */
    private static function importedCell(HtmlNode $node, array $templateRoots): bool
    {
        if ($node->foreign || ($node->name !== 'td' && $node->name !== 'th')) {
            return false;
        }
        $row = $node->parent;
        if ($row === null || !$row->isElement('tr') || $row->foreign) {
            return false;
        }
        $group = $row->parent;
        $table = $group !== null && !$group->foreign && in_array($group->name, ['thead', 'tbody', 'tfoot'], true)
            ? $group->parent : $group;
        if ($table === null || !$table->isElement('table') || $table->foreign || isset($templateRoots[spl_object_id($table)])) {
            return false;
        }
        for (
            $child = $table, $parent = $table->parent; $parent !== null && $parent->isElement();
            $child = $parent, $parent = $parent->parent
        ) {
            if (self::unreadChild($child, $parent) || isset($templateRoots[spl_object_id($parent)])) {
                return false;
            }
            if (self::opaqueAncestor($parent)) {
                return false;
            }
        }

        return true;
    }

    private static function unreadChild(HtmlNode $child, HtmlNode $parent): bool
    {
        if (self::unreadFootnoteChild($child, $parent)) {
            return true;
        }
        if (in_array($parent->name, ['ul', 'ol', 'menu'], true)) {
            return $child->name !== 'li';
        }
        if ($parent->name === 'dl') {
            return !in_array($child->name, ['dt', 'dd', 'div'], true);
        }

        return $parent->name === 'div' && $parent->parent?->name === 'dl'
            && !in_array($child->name, ['dt', 'dd'], true);
    }

    private static function unreadFootnoteChild(HtmlNode $child, HtmlNode $parent): bool
    {
        if (Notes::isSection($parent)) {
            return $child !== $parent->firstElement('ol');
        }
        if ($parent->name !== 'ol' || $parent->parent === null || !Notes::isSection($parent->parent)) {
            return false;
        }
        $id = $child->attr('id');

        return $child->name !== 'li' || $id === null || $id === '';
    }

    private static function opaqueAncestor(HtmlNode $node): bool
    {
        $kind = Elements::treatment($node);
        if ($kind === 'drop' || $kind === 'raw' || Elements::isRawSpan($node)) {
            return true;
        }
        if (in_array($node->name, ['pre', 'code', 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6'], true)) {
            return true;
        }
        if (in_array($node->name, ['dt', 'summary', 'legend'], true) && !Elements::isOrphan($node)) {
            return true;
        }
        if (
            $node->name === 'div' && $node->attr('role') === 'heading'
            && (TableReader::htmlInteger($node->attr('aria-level')) ?? 0) > 6
        ) {
            return true;
        }
        $structural = in_array($node->name, ['td', 'th', 'tr', 'thead', 'tbody', 'tfoot'], true);
        $figurePicture = $node->name === 'picture' && $node->parent?->name === 'figure'
            && ($node->parent->classes()[0] ?? null) === 'carve-figure-group';

        return !Elements::isBlock($node) && !$structural && !$figurePicture;
    }
}
