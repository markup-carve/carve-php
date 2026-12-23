<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;
use MarkupCarve\Carve\Writer\SignRuns;

/**
 * C2-W-090: the texts of a group that join the sign of smart punctuation beside them (`SignRuns`).
 *
 * @internal
 */
final class JoinedSigns
{
    /**
     * The characters of each text below `$nodes` that join a sign.
     *
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $nodes
     *
     * @return list<\MarkupCarve\Carve\Writer\Check\Escape>
     */
    public function repairs(array $nodes): array
    {
        $runs = new SignRuns();
        $repairs = [];
        foreach ($nodes as $node) {
            foreach ($node->slotLists() as $children) {
                $texts = [];
                $signs = [];
                foreach ($children as $at => $child) {
                    match ($child->kind) {
                        NodeType::Text => $texts[$at] = $child->value ?? '',
                        NodeType::SmartPunctuation => $signs[$at] = (string)$child->string('source'),
                        default => null,
                    };
                }
                foreach ($runs->offsets($texts, $signs) as $at => $offsets) {
                    foreach ($offsets as $offset) {
                        $repairs[] = new Escape($children[$at], $offset);
                    }
                }
            }
        }

        return $repairs;
    }
}
