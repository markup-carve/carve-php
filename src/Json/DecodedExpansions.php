<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Json;

use stdClass;
use function is_array;
use function is_int;
use function is_string;
use function strlen;

/**
 * The derived-text budget of a decoded tree: abbreviation expansions past eight times `srcByteLength` (at least
 * `MIN_BUDGET` bytes) are dropped, in the order `TreeEncoder` spends the budget on a parsed tree.
 *
 * @internal
 */
final class DecodedExpansions
{
    /**
     * @var int
     */
    public const MIN_BUDGET = 1000000;

    /**
     * @var string
     */
    private const TYPE_ABBREVIATION = 'abbreviation';

    /**
     * @var string
     */
    private const FIELD_EXPANSION = 'expansion';

    /**
     * @var string
     */
    private const FIELD_TITLE = 'title';

    /**
     * @var string
     */
    private const FIELD_CHILDREN = 'children';

    /**
     * Drops the expansions past the budget from the checked document object.
     */
    public function limit(stdClass $root): void
    {
        $length = $root->srcByteLength ?? 0;
        $length = is_int($length) && $length > 0 ? $length : 0;
        $remaining = max(self::MIN_BUDGET, min($length, intdiv(PHP_INT_MAX, 8)) * 8);
        $stack = [$root];
        while ($stack !== []) {
            $node = array_pop($stack);
            $expansion = $node->{self::FIELD_EXPANSION} ?? null;
            if (($node->type ?? null) === self::TYPE_ABBREVIATION && is_string($expansion)) {
                // The cost is the text the tree holds, where a NUL reads as U+FFFD.
                $cost = strlen(str_replace("\0", "\u{FFFD}", $expansion));
                if ($cost > $remaining) {
                    unset($node->{self::FIELD_EXPANSION});
                } else {
                    $remaining -= $cost;
                }
            }
            array_push($stack, ...array_reverse($this->nodesUnder($node)));
        }
    }

    /**
     * The node objects under a node, in document order: the title, the children, then the other fields that are not
     * opaque. An object with a string `type` is a node; any other object or list is searched.
     *
     * @return array<\stdClass>
     */
    private function nodesUnder(stdClass $node): array
    {
        $fields = get_object_vars($node);
        $values = [$fields[self::FIELD_TITLE] ?? null, $fields[self::FIELD_CHILDREN] ?? null];
        foreach ($fields as $key => $value) {
            if ($key !== self::FIELD_TITLE && $key !== self::FIELD_CHILDREN && !isset(TreeDepth::OPAQUE_FIELDS[$key])) {
                $values[] = $value;
            }
        }
        $found = [];
        $pending = array_reverse($values);
        while ($pending !== []) {
            $value = array_pop($pending);
            if ($value instanceof stdClass && is_string($value->type ?? null)) {
                $found[] = $value;
            } elseif ($value instanceof stdClass || is_array($value)) {
                array_push($pending, ...array_reverse(array_values((array)$value)));
            }
        }

        return $found;
    }
}
