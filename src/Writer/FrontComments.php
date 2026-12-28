<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer;

use MarkupCarve\Carve\Ast\Node;
use MarkupCarve\Carve\Ast\Node\Comment;
use MarkupCarve\Carve\Ast\Node\Table;

/**
 * The comments of a table that its source holds at another place: one in front of the first row reads back before the table,
 * one in front of the first row of a later group at the end of the group above.
 *
 * @internal
 */
final readonly class FrontComments
{
    /**
     * The comments in front of the first row, by path.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Node\Comment>
     */
    public array $front;

    /**
     * The later ones in front of the first row of a group, by path.
     *
     * @var array<string, \MarkupCarve\Carve\Ast\Node\Comment>
     */
    public array $moved;

    /**
     * The table as its source holds it.
     */
    public Table $table;

    public function __construct(private NodeRead $read, Table $table, string $path)
    {
        $front = [];
        $moved = [];
        $behind = [];
        $groups = [];
        foreach ($table->children as $at => $group) {
            $here = $path . '/children/' . $at;
            if ($group instanceof Comment) {
                $behind[$here] = $group;

                continue;
            }
            $children = $read->childList($group);
            $lead = $this->lead($children);
            foreach ($lead as $index => $comment) {
                $behind[$here . '/children/' . $index] = $comment;
            }
            if (count($lead) === count($children)) {
                continue;
            }
            $above = array_key_last($groups);
            if ($above === null) {
                $front = $behind;
            } else {
                $groups[$above] = [$groups[$above][0], [...$groups[$above][1], ...array_values($behind)]];
                $moved += $behind;
            }
            $behind = [];
            $groups[] = [$group, array_slice($children, count($lead))];
        }
        $this->front = $front;
        $this->moved = $moved;
        $held = [];
        foreach ($front === [] ? [] : $groups as [$group, $children]) {
            $held[] = $read->withChildren($group, $this->trimmed($children));
        }
        $this->table = $front === [] ? $table
            : $read->withChildren($table, [...$held, ...$this->trimmed(array_values($behind))]);
    }

    /**
     * The comments of a group in front of its first row.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $children
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node\Comment>
     */
    private function lead(array $children): array
    {
        $lead = [];
        foreach ($children as $at => $child) {
            if (!$child instanceof Comment) {
                break;
            }
            $lead[$at] = $child;
        }

        return $lead;
    }

    /**
     * `$nodes` without the blanks at the end of a comment, which have a report of their own.
     *
     * @param array<int, \MarkupCarve\Carve\Ast\Node> $nodes
     *
     * @return array<int, \MarkupCarve\Carve\Ast\Node>
     */
    private function trimmed(array $nodes): array
    {
        return array_map(fn (Node $node): Node => $node instanceof Comment
            ? $this->read->withValue($node, rtrim($node->value, " \t")) : $node, $nodes);
    }
}
