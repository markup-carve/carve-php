<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Generated\Option\ImportFormat;

/**
 * Counts parsed HTML nodes and their depth before import and covered table slots as the table reader builds cells.
 *
 * @internal
 */
final class HtmlNodeBudget
{
    /**
     * The frame of a full document, which a fragment of the same body does not have.
     *
     * @var array<string, true>
     */
    private const DOCUMENT_FRAME = ['html' => true, 'head' => true, 'body' => true];

    private function __construct(private int $count, private readonly int $maximum)
    {
    }

    /**
     * Refuses the caller's node and depth budgets before any table cell is read. An element of the body's top level
     * stands at depth 1; text and comments are leaves and count toward the nodes only, as in 0.1 (carve-js#5846).
     *
     * @throws \MarkupCarve\Carve\Import\ImportLimitError
     */
    public static function check(HtmlNode $root, ?int $maximum, ?int $maxDepth = null): ?self
    {
        if ($maximum === null && $maxDepth === null) {
            return null;
        }
        $pending = [];
        foreach ($root->children as $child) {
            $pending[] = [$child, 0];
        }
        $count = 0;
        while ($pending !== []) {
            [$node, $parent] = array_pop($pending);
            if ($maximum !== null && ++$count > $maximum) {
                throw new ImportLimitError(ImportFormat::Html, ImportLimitOption::MaxNodes, $maximum);
            }
            if ($node->kind !== HtmlNode::ELEMENT) {
                continue;
            }
            $depth = isset(self::DOCUMENT_FRAME[$node->name]) ? $parent : $parent + 1;
            if ($maxDepth !== null && $depth > $maxDepth) {
                throw new ImportLimitError(ImportFormat::Html, ImportLimitOption::MaxDepth, $maxDepth);
            }
            foreach ($node->children as $child) {
                $pending[] = [$child, $depth];
            }
            foreach ($node->content ?? [] as $child) {
                $pending[] = [$child, $depth];
            }
        }

        return $maximum === null ? null : new self($count, $maximum);
    }

    public function chargeCell(HtmlNode $node, int $rowsLeft): void
    {
        $columns = min(TableReader::htmlInteger($node->attr('colspan')) ?? 1, 1_000);
        $rowspan = TableReader::htmlInteger($node->attr('rowspan')) ?? 1;
        $rows = $rowspan === 0 ? $rowsLeft : min($rowspan, 65_534, $rowsLeft);
        $this->count += max(1, $columns) * max(1, $rows) - 1;
        if ($this->count > $this->maximum) {
            throw new ImportLimitError(ImportFormat::Html, ImportLimitOption::MaxNodes, $this->maximum);
        }
    }

    public function chargeCopy(): void
    {
        if (++$this->count > $this->maximum) {
            throw new ImportLimitError(ImportFormat::Html, ImportLimitOption::MaxNodes, $this->maximum);
        }
    }
}
