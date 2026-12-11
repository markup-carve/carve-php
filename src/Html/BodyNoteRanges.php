<?php

declare(strict_types=1);

namespace MarkupCarve\Carve\Html;

use MarkupCarve\Carve\Ast\NodeType;

/**
 * Body intervals for the render passes that visit definitions later through their numbered notes.
 *
 * @internal
 */
final class BodyNoteRanges
{
    /**
     * The body's intervals with every included file's footnote definitions removed.
     *
     * @param array<array{0: int, 1: int}> $body
     * @param array<int, \MarkupCarve\Carve\Node> $nodes
     * @param array<int, int> $end
     *
     * @return array<array{0: int, 1: int}>
     */
    public static function withoutDefinitions(array $body, array $nodes, array $end): array
    {
        $definitions = [];
        foreach ($nodes as $at => $node) {
            if ($node->kind === NodeType::Footnote) {
                $definitions[] = [$at, $end[$at]];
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
