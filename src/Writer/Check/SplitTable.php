<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * C2-W-088: a comment in front of the first row of a table reads back in front of the table. The comparison takes the two
 * apart as well, so the difference does not keep the rows and the caption from being compared.
 *
 * @internal
 */
final readonly class SplitTable
{
    /**
     * The comments in front of the first row and the table without them, or null for a table that stays whole.
     */
    public function of(Node $table): ?ReadForm
    {
        $groups = $table->children();
        $comments = [];
        foreach ($groups as $at => $group) {
            if ($group->kind === NodeType::Comment) {
                $comments[] = $group;

                continue;
            }
            $rows = $group->children();
            $lead = $this->lead($rows);
            array_push($comments, ...array_slice($rows, 0, $lead));
            if ($lead === count($rows)) {
                continue;
            }
            if ($comments === []) {
                return null;
            }
            $held = $lead === 0 ? $group : $group->withChildren(array_slice($rows, $lead));
            $split = $table->withChildren([$held, ...array_slice($groups, $at + 1)]);
            $blocks = [...$comments, $split];

            // The supplied table has the report for the comments and for its own fields.
            return new ReadForm($blocks, [], array_fill_keys(array_map(spl_object_id(...), $blocks), true));
        }

        return null;
    }

    /**
     * The number of comments in front of the first row in `$rows`.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $rows
     */
    private function lead(array $rows): int
    {
        $lead = 0;
        while (($rows[$lead] ?? null)?->kind === NodeType::Comment) {
            $lead++;
        }

        return $lead;
    }
}
