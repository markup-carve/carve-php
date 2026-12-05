<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Import;

use MarkupCarve\Carve\Generated\Tables;
use MarkupCarve\Carve\Snippet\Expander;

/**
 * C2-M-119: what the copies of inline elements at the line ends of stanzas may still cost in one import.
 *
 * @internal
 */
final class CopyBudget
{
    /**
     * Null until the first draw, so an import without copies does not load the expander.
     */
    private ?int $left = null;

    private bool $reported = false;

    private function __construct(private readonly int $sourceBytes)
    {
    }

    /**
     * The budget of an import of `$html`, or of the `$source` the hub made it from.
     */
    public static function for(string $html, ?string $source): self
    {
        return new self(strlen($source ?? $html));
    }

    /**
     * Draws one copy; the first copy that does not fit is reported.
     */
    public function draw(int $cost, HtmlNode $node, ImportContext $context): bool
    {
        $this->left ??= Expander::budgetFor($this->sourceBytes);
        if ($cost <= $this->left) {
            $this->left -= $cost;
            $context->nodeBudget?->chargeCopy();

            return true;
        }
        if (!$this->reported) {
            $this->reported = true;
            $context->report($node, 'import-structure-repaired', 'A line of a stanza keeps its content without <' . $node->name
                . '>: the copies of elements for the lines reached their budget');
        }

        return false;
    }

    /**
     * C2-N-094: what a copy of `$item` without its children costs.
     *
     * @param array<string, mixed> $item
     *
     * @return int
     */
    public static function cost(array $item): int
    {
        $results = Tables::AST_RESULTS[J::str($item, 'type')] ?? [];
        $cost = Expander::NODE_COST;
        foreach ($item as $field => $value) {
            if ($field === 'attrs') {
                $attrs = J::attrs($item);
                unset($attrs['id']);
                $cost += self::bytes($attrs);
            } elseif ($field !== 'children' && (!isset($results[$field]) || !isset($item['key']))) {
                $cost += self::bytes($value);
            }
        }

        return $cost;
    }

    private static function bytes(mixed $value): int
    {
        if (is_array($value)) {
            return array_sum(array_map(self::bytes(...), $value));
        }

        return is_string($value) ? strlen($value) : 0;
    }
}
