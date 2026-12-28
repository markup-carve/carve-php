<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;

/**
 * The fields below a node that have a loss report of their own, so a compare of the rest shows what no report names.
 *
 * @internal
 */
final class ReportedFields
{
    /**
     * @var array<string, self>
     */
    private array $below = [];

    /**
     * @param list<string> $steps The path of a field, from this place on.
     */
    public function add(array $steps): void
    {
        $at = $this;
        foreach ($steps as $step) {
            $at = $at->below[$step] ??= new self();
        }
        $at->below = [];
    }

    /**
     * `$node` without these fields.
     *
     * @template T of \MarkupCarve\Carve\Ast\Node
     *
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param T $node
     *
     * @return T
     */
    public function removedFrom(NodeRead $read, Node $node): Node
    {
        $lost = [];
        $changes = [];
        foreach ($this->below as $field => $reported) {
            $value = $read->step($node, (string)$field);
            if ($reported->below === []) {
                $lost[$field] = true;
                // A table cannot do without the list.
                if ($field === 'columns' && $value !== null) {
                    $changes[$field] = [];
                }
            } elseif ($value instanceof Node) {
                $changes[$field] = $reported->removedFrom($read, $value);
            } elseif ($value !== null) {
                foreach ($reported->below as $at => $fields) {
                    // The table of the source can have fewer nodes here than the supplied one.
                    $child = $read->step($value, (string)$at);
                    if ($child instanceof Node) {
                        $value[$at] = $fields->removedFrom($read, $child);
                    }
                }
                $changes[$field] = $value;
            }
        }

        return $read->with($read->emptied($node, $lost), $changes);
    }
}
