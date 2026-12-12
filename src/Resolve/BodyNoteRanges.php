<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Resolve;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * Body intervals for the render passes that visit definitions later through their numbered notes.
 *
 * @internal
 */
final readonly class BodyNoteRanges
{
    /**
     * @param array<int, \MarkupCarve\Carve\Node> $nodes
     * @param array<int, int> $end
     */
    public function __construct(private array $nodes, private array $end)
    {
    }

    /**
     * The body's intervals with every included file's footnote definitions removed.
     *
     * @param array<array{0: int, 1: int}> $body
     *
     * @return array<array{0: int, 1: int}>
     */
    public function withoutDefinitions(array $body): array
    {
        $definitions = [];
        foreach ($this->nodes as $at => $node) {
            if ($node->kind === NodeType::Footnote) {
                $definitions[] = [$at, $this->end[$at]];
            }
        }
        $out = [];
        $next = 0;
        foreach ($body as [$from, $to]) {
            while (isset($definitions[$next]) && $definitions[$next][1] <= $from) {
                $next++;
            }
            for ($i = $next; isset($definitions[$i]) && $definitions[$i][0] < $to; $i++) {
                [$at, $last] = $definitions[$i];
                if ($from < $at) {
                    $out[] = [$from, $at];
                }
                $from = max($from, $last);
            }
            if ($from < $to) {
                $out[] = [$from, $to];
            }
        }

        return $out;
    }
}
