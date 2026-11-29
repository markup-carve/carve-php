<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

/**
 * Counts parsed HTML nodes before import and covered table slots as the table reader builds cells.
 */
final class HtmlNodeBudget
{
    private function __construct(private int $count, private readonly int $maximum)
    {
    }

    public static function check(HtmlNode $root, ?int $maximum): ?self
    {
        if ($maximum === null) {
            return null;
        }
        $pending = $root->children;
        $count = 0;
        while ($pending !== []) {
            $node = array_pop($pending);
            if (++$count > $maximum) {
                throw new ImportLimitError();
            }
            if ($node->kind !== HtmlNode::ELEMENT) {
                continue;
            }
            foreach ($node->children as $child) {
                $pending[] = $child;
            }
            foreach ($node->content ?? [] as $child) {
                $pending[] = $child;
            }
        }

        return new self($count, $maximum);
    }

    public function chargeCell(HtmlNode $node, int $rowsLeft): void
    {
        $columns = min(TableReader::htmlInteger($node->attr('colspan')) ?? 1, 1_000);
        $rows = min(TableReader::htmlInteger($node->attr('rowspan')) ?? 1, 65_534, $rowsLeft);
        $this->count += max(1, $columns) * max(1, $rows) - 1;
        if ($this->count > $this->maximum) {
            throw new ImportLimitError();
        }
    }
}
