<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Writer\Check;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * C2-W-080: the hard breaks of the group that are written as a bare line ending (carve-js `CaretPairMemo`).
 *
 * @internal
 */
final readonly class BareBreaks
{
    public function __construct(private WriterState $w)
    {
    }

    public function holds(Node $break): bool
    {
        $known = $this->w->bareBreaks;
        if ($known === null || $known[0] !== $this->w->group) {
            $known = [$this->w->group, $this->found($this->w->group)];
            $this->w->bareBreaks = $known;
        }

        return isset($known[1][spl_object_id($break)]);
    }

    /**
     * @param list<\MarkupCarve\Carve\Writer\Check\Node> $group
     *
     * @return array<int, true>
     */
    private function found(array $group): array
    {
        $breaks = [];
        $pending = [];
        foreach ($group as $node) {
            $pending[] = [$node, false];
        }
        while (($item = array_pop($pending)) !== null) {
            [$node, $inside] = $item;
            if ($inside && $node->kind === NodeType::HardBreak) {
                $breaks[spl_object_id($node)] = true;
            }
            $bare = $inside || $node->kind === NodeType::LineBlock
                || ($node->kind === NodeType::Div && $this->w->spell->usesHardBreakOpener($this->w, $node));
            foreach ($node->children() as $child) {
                $pending[] = [$child, $bare];
            }
        }

        return $breaks;
    }
}
