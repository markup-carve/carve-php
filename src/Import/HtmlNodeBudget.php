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
            $count += self::extraCells($node, $remainingRows);
            if ($count > $maximum) {
                throw new ImportLimitError();
            }
            foreach ($node->children as $child) {
                $pending[] = $child;
            }
            foreach ($node->content ?? [] as $child) {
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
     */
    private static function extraCells(HtmlNode $node, array $remainingRows): int
    {
        if ($node->name !== 'td' && $node->name !== 'th') {
            return 0;
        }
        $columns = min(TableReader::htmlInteger($node->attr('colspan')) ?? 1, 1_000);
        $rows = $node->parent === null ? 1 : ($remainingRows[spl_object_id($node->parent)] ?? 1);
        $down = min(TableReader::htmlInteger($node->attr('rowspan')) ?? 1, 65_534, $rows);

        return max(0, $columns - 1) + max(0, $down - 1);
    }
}
