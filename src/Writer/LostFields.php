<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;

/**
 * The fields that a report of the write names in one table cell, by the type of their nodes. The cell is compared without
 * them: a lost field is no reason to write its row again.
 *
 * @internal
 */
final readonly class LostFields
{
    /**
     * @param \MarkupCarve\Carve\Writer\NodeRead $read
     * @param array<string, array<string, true>> $fields By node type and field.
     */
    public function __construct(private NodeRead $read, private array $fields)
    {
    }

    /**
     * `$node` without the fields, in it and below it.
     */
    public function without(Node $node): Node
    {
        $below = $this->read->withEachNode($node, function (Node $child): ?Node {
            $bare = $this->without($child);

            return $bare === $child ? null : $bare;
        }) ?? $node;

        return $this->read->emptied($below, $this->fields[$below->type()->value] ?? []);
    }
}
